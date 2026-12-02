<?php
/**
 * Tests for SEB_Install.
 *
 * @package Simple_Event_Booking
 */

/**
 * Table creation, roles and capabilities.
 */
class SEB_Install_Test extends WP_UnitTestCase {

	/**
	 * Every custom table exists after installation.
	 */
	public function test_all_tables_are_created() {
		global $wpdb;

		foreach ( SEB_Install::TABLES as $key ) {
			$table = SEB_Install::table_name( $key );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			$this->assertSame( $table, $found, "Table {$table} should exist." );
		}
	}

	/**
	 * The bookings table has the columns the booking logic depends on.
	 */
	public function test_bookings_table_columns() {
		global $wpdb;

		$table   = SEB_Install::table_name( 'bookings' );
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is not user input.

		foreach ( array( 'booking_number', 'event_id', 'event_date', 'start_time', 'quantities', 'total_people', 'counted_people', 'status', 'token', 'approved_by', 'approved_at' ) as $column ) {
			$this->assertContains( $column, $columns );
		}
	}

	/**
	 * New bookings default to the "pending" state.
	 */
	public function test_booking_status_defaults_to_pending() {
		global $wpdb;

		$table  = SEB_Install::table_name( 'bookings' );
		$column = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'status' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is not user input.

		$this->assertSame( 'pending', $column->Default );
	}

	/**
	 * The schema version option is stored.
	 */
	public function test_db_version_is_saved() {
		$this->assertSame( SEB_DB_VERSION, get_option( SEB_Install::DB_VERSION_OPTION ) );
	}

	/**
	 * Running the installer again does not fail or duplicate anything.
	 */
	public function test_install_is_idempotent() {
		global $wpdb;

		SEB_Install::install();
		SEB_Install::install();

		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( SEB_DB_VERSION, get_option( SEB_Install::DB_VERSION_OPTION ) );
	}

	/**
	 * Administrators can manage bookings.
	 */
	public function test_administrator_has_manage_bookings_cap() {
		$this->assertTrue( get_role( 'administrator' )->has_cap( SEB_Install::CAP_MANAGE_BOOKINGS ) );
	}

	/**
	 * Booking staff can manage bookings but not site settings.
	 */
	public function test_staff_role_capabilities() {
		$user_id = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );

		$this->assertTrue( user_can( $user_id, SEB_Install::CAP_MANAGE_BOOKINGS ) );
		$this->assertTrue( user_can( $user_id, 'read' ) );
		$this->assertFalse( user_can( $user_id, 'manage_options' ) );
		$this->assertFalse( user_can( $user_id, 'edit_posts' ) );
	}

	/**
	 * Subscribers cannot manage bookings.
	 */
	public function test_subscriber_cannot_manage_bookings() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertFalse( user_can( $user_id, SEB_Install::CAP_MANAGE_BOOKINGS ) );
	}

	/**
	 * Unknown table keys are rejected.
	 */
	public function test_table_name_rejects_unknown_key() {
		$this->expectException( InvalidArgumentException::class );

		SEB_Install::table_name( 'posts' );
	}
}
