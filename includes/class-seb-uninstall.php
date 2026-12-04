<?php
/**
 * Removing the plugin's data when the plugin is deleted.
 *
 * Used by uninstall.php. The plugin itself is not loaded then, so this file uses no other class of
 * the plugin except SEB_Data_Registry, which uninstall.php loads first. Options and temporary data
 * come from SEB_Data_Registry; the other names are repeated here (the tests check that they match).
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Always removes the temporary data: the schedule and the transients with the list of their names.
 * Removes everything else (SEB_Data_Registry::OPTIONS, tables, events, the staff role) only if the
 * site's setting "Delete all data of this plugin when the plugin is deleted" is on.
 */
final class SEB_Uninstall {

	/**
	 * Table keys, as SEB_Install::TABLES.
	 */
	const TABLES = array( 'rules', 'overrides', 'closures', 'bookings', 'mail_log', 'holidays' );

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
	 * Role given to booking staff who have no other role left.
	 */
	const FALLBACK_ROLE = 'subscriber';

	/**
	 * User settings of the event screens only (closed and hidden boxes, box order, columns, events
	 * per page). Deleted by exact name; settings of other screens are kept.
	 */
	const USER_META = array(
		'closedpostboxes_seb_event',
		'metaboxhidden_seb_event',
		'meta-box-order_seb_event',
		'screen_layout_seb_event',
		'manageedit-seb_eventcolumnshidden',
		'edit_seb_event_per_page',
	);

	/**
	 * Runs for this site, or for every site of a multisite network.
	 *
	 * User settings are shared by all sites of a network, so the event screens' user settings are
	 * deleted only if every site deletes its data.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! is_multisite() ) {
			$delete_user_meta = self::deletes_data();
			self::run_site();
			if ( $delete_user_meta ) {
				self::delete_user_meta();
			}
			return;
		}

		$delete_user_meta = true;

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$delete_user_meta = self::deletes_data() && $delete_user_meta;
			self::run_site();
			restore_current_blog();
		}
		if ( $delete_user_meta ) {
			self::delete_user_meta();
		}
	}

	/**
	 * Runs for the current site.
	 *
	 * @return void
	 */
	public static function run_site() {
		wp_clear_scheduled_hook( SEB_Data_Registry::CRON_HOOK );
		self::delete_transients();

		if ( ! self::deletes_data() ) {
			return;
		}

		// Events first: deleting them may still use the tables.
		self::delete_events();
		self::drop_tables();
		foreach ( SEB_Data_Registry::OPTIONS as $option ) {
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
		$settings = get_option( SEB_Data_Registry::OPTIONS['settings'] );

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
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( SEB_Data_Registry::TRANSIENT_INDEX ) . '%' ) );
		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( SEB_Data_Registry::TRANSIENT_INDEX ) ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API deletes transients by prefix.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_' . SEB_Data_Registry::TRANSIENT_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . SEB_Data_Registry::TRANSIENT_PREFIX ) . '%',
				$wpdb->esc_like( SEB_Data_Registry::TRANSIENT_INDEX ) . '%'
			)
		);
	}

	/**
	 * Deletes the event screens' user settings of every user. The users are kept.
	 *
	 * @return void
	 */
	private static function delete_user_meta() {
		foreach ( self::USER_META as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
	}

	/**
	 * Deletes the events in every status, with their settings and revisions. Images used by the
	 * events (such as featured images) stay in the media library.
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
