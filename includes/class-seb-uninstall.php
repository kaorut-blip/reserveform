<?php
/**
 * Removing the plugin's data when the plugin is deleted.
 *
 * Used by uninstall.php. The plugin itself is not loaded then, so this file uses no other class of
 * the plugin: the names it needs are repeated here (the tests check that they still match).
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Always removes the schedule and temporary data. Removes everything else only if the site's
 * setting "Delete all data of this plugin when the plugin is deleted" is on.
 */
final class SEB_Uninstall {

	/**
	 * Table keys, as SEB_Install::TABLES.
	 */
	const TABLES = array( 'rules', 'overrides', 'closures', 'bookings', 'mail_log', 'holidays' );

	/**
	 * Options of the plugin.
	 */
	const OPTIONS = array( 'seb_settings', 'seb_mail_templates', 'seb_form_fields', 'seb_few_seats', 'seb_db_version' );

	/**
	 * Option with the settings, as SEB_Settings::OPTION.
	 */
	const SETTINGS_OPTION = 'seb_settings';

	/**
	 * Post type of the events, as SEB_Event_Type::POST_TYPE.
	 */
	const POST_TYPE = 'seb_event';

	/**
	 * Role of the booking staff, as SEB_Install::STAFF_ROLE.
	 */
	const STAFF_ROLE = 'seb_staff';

	/**
	 * Capability for bookings, as SEB_Install::CAP_MANAGE_BOOKINGS.
	 */
	const CAPABILITY = 'seb_manage_bookings';

	/**
	 * Hourly task, as SEB_Cron::HOOK.
	 */
	const CRON_HOOK = 'seb_hourly';

	/**
	 * Option name prefix of the recorded transient names, as SEB_Transients::INDEX_PREFIX.
	 */
	const TRANSIENT_INDEX = 'seb_transient_key_';

	/**
	 * Role given to booking staff who have no other role left.
	 */
	const FALLBACK_ROLE = 'subscriber';

	/**
	 * Runs for this site, or for every site of a multisite network.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! is_multisite() ) {
			self::run_site();
			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::run_site();
			restore_current_blog();
		}
	}

	/**
	 * Runs for the current site.
	 *
	 * @return void
	 */
	public static function run_site() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		self::delete_transients();

		if ( ! self::deletes_data() ) {
			return;
		}

		// Events first: deleting them may still use the tables.
		self::delete_events();
		self::drop_tables();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		self::remove_role();
	}

	/**
	 * Whether the site's setting asks to delete the data.
	 *
	 * @return bool
	 */
	public static function deletes_data(): bool {
		$settings = get_option( self::SETTINGS_OPTION );

		return is_array( $settings ) && true === ( $settings['delete_on_uninstall'] ?? false );
	}

	/**
	 * Deletes the plugin's transients (saved form input, rate limits, error messages) and the list of
	 * their names.
	 *
	 * The names recorded by SEB_Transients are deleted one by one with delete_transient(), which also
	 * removes them from an external object cache; nothing else of the cache is touched. Then the rows
	 * left in the options table are deleted by prefix, in case the site used no object cache before.
	 *
	 * @return void
	 */
	private static function delete_transients() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The list is written directly to the database.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::TRANSIENT_INDEX ) . '%' ) );
		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( self::TRANSIENT_INDEX ) ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API deletes transients by prefix.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_seb_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_seb_' ) . '%',
				$wpdb->esc_like( self::TRANSIENT_INDEX ) . '%'
			)
		);
	}

	/**
	 * Deletes the events in every status, with their settings and revisions.
	 *
	 * @return void
	 */
	private static function delete_events() {
		global $wpdb;

		// The post type is not registered while uninstalling, so get_posts() is not used.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Runs once.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, self::POST_TYPE ) );
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}

	/**
	 * Deletes the plugin's tables.
	 *
	 * @return void
	 */
	private static function drop_tables() {
		global $wpdb;

		foreach ( self::TABLES as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removing the plugin's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'seb_' . $key ) );
		}
	}

	/**
	 * Removes the booking staff role and the capability. Booking staff without another role become
	 * subscribers, so their accounts still work.
	 *
	 * @return void
	 */
	private static function remove_role() {
		foreach ( get_users( array( 'role' => self::STAFF_ROLE ) ) as $user ) {
			$user->remove_role( self::STAFF_ROLE );
			if ( empty( $user->roles ) ) {
				$user->add_role( self::FALLBACK_ROLE );
			}
		}
		remove_role( self::STAFF_ROLE );

		foreach ( wp_roles()->role_objects as $role ) {
			if ( $role->has_cap( self::CAPABILITY ) ) {
				$role->remove_cap( self::CAPABILITY );
			}
		}
	}
}
