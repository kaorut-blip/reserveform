<?php
/**
 * Transients of the plugin, with a list of their names for uninstalling.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saves transients and records their names, so that uninstall.php can delete them.
 *
 * With an external object cache (such as Redis), transients are stored only in that cache, and
 * there is no way to list them by prefix. So each name is recorded as its own row in the options
 * table, written directly to the database: the list does not depend on the cache, and two names
 * recorded at the same time never overwrite each other. The row holds the time the transient expires,
 * and the hourly task removes rows that have expired.
 */
final class SEB_Transients {

	/**
	 * Option name prefix of the recorded names: the prefix followed by the transient name.
	 * Defined in SEB_Data_Registry.
	 */
	const INDEX_PREFIX = SEB_Data_Registry::TRANSIENT_INDEX;

	/**
	 * Records the name, then saves the transient.
	 *
	 * @param string $key        Transient name, starting with "seb_".
	 * @param mixed  $value      Value.
	 * @param int    $expiration Seconds until it expires (more than 0).
	 * @return bool Whether the transient was saved.
	 */
	public static function set( string $key, $value, int $expiration ): bool {
		global $wpdb;

		$expires = time() + max( 1, $expiration );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One atomic statement; the options API would read and write through the object cache.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = GREATEST(CAST(option_value AS UNSIGNED), %d)",
				$wpdb->options,
				self::INDEX_PREFIX . $key,
				(string) $expires,
				$expires
			)
		);

		return set_transient( $key, $value, $expiration );
	}

	/**
	 * Deletes the transient and its recorded name.
	 *
	 * @param string $key Transient name.
	 * @return void
	 */
	public static function delete( string $key ) {
		global $wpdb;

		delete_transient( $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Written directly in set().
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::INDEX_PREFIX . $key ) );
	}

	/**
	 * Names of the recorded transients of the current site.
	 *
	 * @return string[]
	 */
	public static function recorded(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Written directly in set().
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( self::INDEX_PREFIX ) . '%' ) );

		return array_map( static fn( $name ) => substr( (string) $name, strlen( self::INDEX_PREFIX ) ), $names );
	}

	/**
	 * Removes the recorded names whose transients have expired. Run by the hourly task.
	 *
	 * @param int|null $now Unix time (for tests).
	 * @return void
	 */
	public static function forget_expired( ?int $now = null ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Written directly in set().
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d',
				$wpdb->options,
				$wpdb->esc_like( self::INDEX_PREFIX ) . '%',
				$now ?? time()
			)
		);
	}
}
