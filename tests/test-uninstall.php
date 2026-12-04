<?php
/**
 * Tests for deleting the plugin.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Uninstall.
 */
class SEB_Uninstall_Test extends WP_UnitTestCase {

	/**
	 * DROP TABLE queries that were stopped.
	 *
	 * @var string[]
	 */
	private $dropped = array();

	/**
	 * Loads the class that uninstall.php uses; the plugin does not load it.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/includes/class-seb-uninstall.php';
	}

	/**
	 * Stops DROP TABLE queries: the tests share the tables, and the transaction cannot undo them.
	 */
	public function set_up() {
		parent::set_up();
		$this->dropped = array();
		add_filter( 'query', array( $this, 'stop_drop' ), 1 );
	}

	/**
	 * Gives the role and capabilities back to the other tests.
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'stop_drop' ), 1 );
		parent::tear_down();
		SEB_Install::add_roles();
	}

	/**
	 * Records and stops a DROP TABLE query.
	 *
	 * @param string $query Query.
	 * @return string Empty for a DROP TABLE query, which wpdb then does not run.
	 */
	public function stop_drop( $query ) {
		if ( 0 === stripos( ltrim( $query ), 'DROP TABLE' ) ) {
			$this->dropped[] = $query;
			return '';
		}
		return $query;
	}

	/**
	 * The names repeated in SEB_Uninstall match the plugin.
	 */
	public function test_names_match_the_plugin() {
		$this->assertSame( SEB_Install::TABLES, SEB_Uninstall::TABLES );
		$this->assertSame( SEB_Settings::OPTION, SEB_Uninstall::SETTINGS_OPTION );
		$this->assertSame( SEB_Event_Type::POST_TYPE, SEB_Uninstall::POST_TYPE );
		$this->assertSame( SEB_Install::STAFF_ROLE, SEB_Uninstall::STAFF_ROLE );
		$this->assertSame( SEB_Install::CAP_MANAGE_BOOKINGS, SEB_Uninstall::CAPABILITY );
		$this->assertSame( SEB_Cron::HOOK, SEB_Uninstall::CRON_HOOK );
		$this->assertEqualsCanonicalizing(
			array( SEB_Settings::OPTION, SEB_Mailer::OPTION, SEB_Form_Fields::OPTION, SEB_Rest::FEW_SEATS_OPTION, SEB_Install::DB_VERSION_OPTION ),
			SEB_Uninstall::OPTIONS
		);
	}

	/**
	 * Creates data of every kind and returns the IDs of an event, a staff user and an event in the trash.
	 *
	 * @return array{0: int, 1: int, 2: int}
	 */
	private function make_data(): array {
		$event = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Test tour',
			)
		);
		update_post_meta( $event, '_seb_capacity', 20 );
		$draft = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'trash',
			)
		);
		$staff = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );

		update_option( SEB_Mailer::OPTION, array( 'received' => null ) );
		update_option( SEB_Rest::FEW_SEATS_OPTION, 5 );
		set_transient( 'seb_settings_draft_1', array( 'settings' => array() ), MINUTE_IN_SECONDS );
		set_transient( 'seb_rate_test', 3, HOUR_IN_SECONDS );
		set_transient( 'other_plugin', 'yes' );
		SEB_Cron::schedule();

		return array( $event, $staff, $draft );
	}

	/**
	 * By default only the schedule and the temporary data are removed.
	 */
	public function test_keeps_data_by_default() {
		list( $event, $staff ) = $this->make_data();
		SEB_Settings::save( array( 'shop_name' => 'Test Shop' ) );
		$this->assertFalse( SEB_Settings::get()['delete_on_uninstall'] );
		$this->assertFalse( SEB_Uninstall::deletes_data() );

		SEB_Uninstall::run();

		$this->assertFalse( wp_next_scheduled( SEB_Cron::HOOK ) );
		wp_cache_flush();
		$this->assertFalse( get_transient( 'seb_settings_draft_1' ) );
		$this->assertFalse( get_transient( 'seb_rate_test' ) );
		$this->assertSame( 'yes', get_transient( 'other_plugin' ), 'Other transients stay.' );

		$this->assertSame( array(), $this->dropped );
		$this->assertInstanceOf( WP_Post::class, get_post( $event ) );
		$this->assertSame( 'Test Shop', SEB_Settings::get()['shop_name'] );
		$this->assertNotNull( get_role( SEB_Install::STAFF_ROLE ) );
		$this->assertTrue( user_can( $staff, SEB_Install::CAP_MANAGE_BOOKINGS ) );
	}

	/**
	 * With the setting on, everything of the plugin is deleted, and staff become subscribers.
	 */
	public function test_deletes_everything_when_asked() {
		global $wpdb;

		list( $event, $staff, $draft ) = $this->make_data();

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$both   = new WP_User( $editor );
		$both->add_role( SEB_Install::STAFF_ROLE );
		$other_post = self::factory()->post->create();

		SEB_Settings::save( SEB_Settings::sanitize( array( 'delete_on_uninstall' => '1' ) )['values'] );
		$this->assertTrue( SEB_Settings::get()['delete_on_uninstall'] );
		$this->assertTrue( SEB_Uninstall::deletes_data() );

		SEB_Uninstall::run();

		$expected = array_map( static fn( $key ) => 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'seb_' . $key . '`', SEB_Install::TABLES );
		$this->assertSame( $expected, $this->dropped );

		$this->assertNull( get_post( $event ) );
		$this->assertNull( get_post( $draft ), 'Events in the trash too.' );
		$this->assertSame( array(), get_post_meta( $event ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $other_post ), 'Other posts stay.' );

		foreach ( SEB_Uninstall::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}

		$this->assertNull( get_role( SEB_Install::STAFF_ROLE ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( SEB_Install::CAP_MANAGE_BOOKINGS ) );
		$this->assertSame( array( 'subscriber' ), ( new WP_User( $staff ) )->roles );
		$this->assertSame( array( 'editor' ), array_values( ( new WP_User( $editor ) )->roles ), 'Staff with another role keep only that role.' );
		$this->assertFalse( user_can( $staff, SEB_Install::CAP_MANAGE_BOOKINGS ) );
	}

	/**
	 * The setting can be turned off again, and a missing value keeps the saved one.
	 */
	public function test_setting() {
		SEB_Settings::save( SEB_Settings::sanitize( array( 'delete_on_uninstall' => '1' ) )['values'] );
		$this->assertArrayNotHasKey( 'delete_on_uninstall', SEB_Settings::sanitize( array() )['values'] );
		SEB_Settings::save( SEB_Settings::sanitize( array( 'delete_on_uninstall' => '0' ) )['values'] );
		$this->assertFalse( SEB_Uninstall::deletes_data() );
	}
}
