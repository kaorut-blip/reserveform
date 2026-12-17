<?php
/**
 * Installation: custom tables, roles and capabilities.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin's database tables, roles and capabilities.
 */
final class SEB_Install {

	/**
	 * Option that stores the installed database schema version.
	 */
	const DB_VERSION_OPTION = SEB_Data_Registry::OPTIONS['db_version'];

	/**
	 * Capability required for booking operations (approve, decline, cancel, closures).
	 */
	const CAP_MANAGE_BOOKINGS = 'seb_manage_bookings';

	/**
	 * Role slug for booking staff.
	 */
	const STAFF_ROLE = 'seb_staff';

	/**
	 * Display name stored for the staff role. It is saved in English and translated when shown.
	 */
	const STAFF_ROLE_NAME = 'Booking Staff';

	/**
	 * Table keys (without the `{$wpdb->prefix}seb_` part).
	 */
	const TABLES = array( 'rules', 'overrides', 'closures', 'bookings', 'mail_log', 'holidays' );

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'gettext_with_context_default', array( __CLASS__, 'translate_role_name' ), 10, 3 );
	}

	/**
	 * Translates the staff role name where WordPress shows role names (translate_user_role()).
	 *
	 * The name is stored in English, so this also covers a role created before the
	 * translation was installed or while the site used another language.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @param string $context     Context.
	 * @return string
	 */
	public static function translate_role_name( $translation, $text, $context ) {
		if ( 'User role' === $context && self::STAFF_ROLE_NAME === $text ) {
			return _x( 'Booking Staff', 'User role', 'simple-event-booking' );
		}
		return $translation;
	}

	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::install();
	}

	/**
	 * Re-runs the installer when the stored schema version is outdated.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== SEB_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates/updates tables and roles, then records the schema version.
	 *
	 * Safe to run repeatedly.
	 *
	 * @return void
	 */
	public static function install() {
		self::create_tables();
		self::add_roles();
		update_option( self::DB_VERSION_OPTION, SEB_DB_VERSION, false );
	}

	/**
	 * Returns the full table name for a table key.
	 *
	 * @param string $key One of self::TABLES.
	 * @return string
	 * @throws InvalidArgumentException When the key is unknown.
	 */
	public static function table_name( string $key ): string {
		global $wpdb;

		if ( ! in_array( $key, self::TABLES, true ) ) {
			throw new InvalidArgumentException( esc_html( 'Unknown table: ' . $key ) );
		}

		return $wpdb->prefix . 'seb_' . $key;
	}

	/**
	 * Creates or updates all custom tables with dbDelta().
	 *
	 * @return void
	 */
	public static function create_tables() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( self::get_schema() );
	}

	/**
	 * Returns the CREATE TABLE statements in dbDelta() format.
	 *
	 * Column details are documented in docs/design.md (section 5).
	 *
	 * @return string[]
	 */
	public static function get_schema(): array {
		global $wpdb;

		$collate   = $wpdb->get_charset_collate();
		$rules     = self::table_name( 'rules' );
		$overrides = self::table_name( 'overrides' );
		$closures  = self::table_name( 'closures' );
		$bookings  = self::table_name( 'bookings' );
		$mail_log  = self::table_name( 'mail_log' );
		$holidays  = self::table_name( 'holidays' );

		return array(
			"CREATE TABLE {$rules} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id bigint(20) unsigned NOT NULL,
				start_date date DEFAULT NULL,
				end_date date DEFAULT NULL,
				weekdays varchar(20) NOT NULL DEFAULT '',
				start_times text NOT NULL,
				capacity smallint(5) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY event_id (event_id)
			) {$collate};",

			"CREATE TABLE {$overrides} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id bigint(20) unsigned NOT NULL,
				event_date date NOT NULL,
				start_time time NOT NULL,
				capacity smallint(5) unsigned DEFAULT NULL,
				status varchar(10) NOT NULL DEFAULT 'add',
				PRIMARY KEY  (id),
				KEY event_date (event_id,event_date)
			) {$collate};",

			"CREATE TABLE {$closures} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				closure_date date NOT NULL,
				event_id bigint(20) unsigned DEFAULT NULL,
				reason varchar(255) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY closure_date (closure_date)
			) {$collate};",

			"CREATE TABLE {$bookings} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				booking_number varchar(32) NOT NULL,
				event_id bigint(20) unsigned NOT NULL,
				event_date date NOT NULL,
				start_time time NOT NULL,
				quantities text NOT NULL,
				total_people smallint(5) unsigned NOT NULL DEFAULT 0,
				counted_people smallint(5) unsigned NOT NULL DEFAULT 0,
				name varchar(100) NOT NULL DEFAULT '',
				name_kana varchar(100) NOT NULL DEFAULT '',
				email varchar(100) NOT NULL DEFAULT '',
				phone varchar(30) NOT NULL DEFAULT '',
				note text NOT NULL,
				extra_fields text NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				token varchar(64) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				approved_by bigint(20) unsigned DEFAULT NULL,
				approved_at datetime DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				updated_at datetime DEFAULT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				changed_by bigint(20) unsigned DEFAULT NULL,
				changed_at datetime DEFAULT NULL,
				rescheduled_at datetime DEFAULT NULL,
				anonymized_at datetime DEFAULT NULL,
				source_key varchar(100) DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY booking_number (booking_number),
				UNIQUE KEY source_key (source_key),
				KEY slot (event_id,event_date,start_time),
				KEY status (status)
			) {$collate};",

			"CREATE TABLE {$mail_log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				booking_id bigint(20) unsigned NOT NULL,
				mail_type varchar(30) NOT NULL,
				recipient varchar(255) NOT NULL DEFAULT '',
				result varchar(10) NOT NULL,
				error_message text DEFAULT NULL,
				message text DEFAULT NULL,
				sent_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY booking_id (booking_id)
			) {$collate};",

			"CREATE TABLE {$holidays} (
				holiday_date date NOT NULL,
				name varchar(100) NOT NULL DEFAULT '',
				PRIMARY KEY  (holiday_date)
			) {$collate};",
		);
	}

	/**
	 * Adds the booking staff role and grants the booking capability to administrators.
	 *
	 * @return void
	 */
	public static function add_roles() {
		if ( ! get_role( self::STAFF_ROLE ) ) {
			add_role(
				self::STAFF_ROLE,
				self::STAFF_ROLE_NAME,
				array(
					'read'                    => true,
					self::CAP_MANAGE_BOOKINGS => true,
				)
			);
		}

		foreach ( array( self::STAFF_ROLE, 'administrator' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->add_cap( self::CAP_MANAGE_BOOKINGS );
			}
		}
	}
}
