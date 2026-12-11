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
		require_once dirname( __DIR__ ) . '/includes/class-seb-data-registry.php';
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
		$this->assertSame( SEB_Event_Type::POST_TYPE, SEB_Uninstall::POST_TYPE );
		$this->assertSame( SEB_Install::STAFF_ROLE, SEB_Uninstall::STAFF_ROLE );
		$this->assertSame( SEB_Install::CAP_MANAGE_BOOKINGS, SEB_Uninstall::CAPABILITY );
	}

	/**
	 * The registry has the six current options, and the plugin's constants refer to it.
	 */
	public function test_option_registry() {
		$this->assertSame(
			array( 'seb_settings', 'seb_mail_templates', 'seb_form_fields', 'seb_few_seats', 'seb_db_version', 'seb_booking_window' ),
			array_values( SEB_Data_Registry::OPTIONS )
		);
		$this->assertSame( SEB_Data_Registry::OPTIONS['settings'], SEB_Settings::OPTION );
		$this->assertSame( SEB_Data_Registry::OPTIONS['mail_templates'], SEB_Mailer::OPTION );
		$this->assertSame( SEB_Data_Registry::OPTIONS['form_fields'], SEB_Form_Fields::OPTION );
		$this->assertSame( SEB_Data_Registry::OPTIONS['few_seats'], SEB_Rest::FEW_SEATS_OPTION );
		$this->assertSame( SEB_Data_Registry::OPTIONS['db_version'], SEB_Install::DB_VERSION_OPTION );
		$this->assertSame( SEB_Data_Registry::OPTIONS['booking_window'], SEB_Booking_Window::OPTION );
		$this->assertSame( SEB_Data_Registry::CRON_HOOK, SEB_Cron::HOOK );
		$this->assertSame( SEB_Data_Registry::TRANSIENT_INDEX, SEB_Transients::INDEX_PREFIX );
		$this->assertStringStartsWith( SEB_Data_Registry::TRANSIENT_PREFIX, SEB_Data_Registry::TRANSIENT_INDEX );
	}

	/**
	 * An option of the plugin that is missing from the registry makes this test fail: option
	 * constants of the classes, option names written in the source, and options created in the
	 * database while the plugin is used.
	 */
	public function test_no_forgotten_options() {
		global $wpdb;

		$known = array_values( SEB_Data_Registry::OPTIONS );

		foreach ( get_declared_classes() as $class ) {
			if ( 0 !== strpos( $class, 'SEB_' ) ) {
				continue;
			}
			foreach ( ( new ReflectionClass( $class ) )->getConstants() as $name => $value ) {
				if ( preg_match( '/(^|_)OPTION$/', $name ) ) {
					$this->assertContains( $value, $known, "{$class}::{$name}" );
				}
			}
		}

		$root  = dirname( __DIR__ );
		$files = array_merge( array( $root . '/simple-event-booking.php', $root . '/uninstall.php' ), glob( $root . '/includes/*.php' ), glob( $root . '/admin/*.php' ), glob( $root . '/public/*.php' ) );
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source file.
			preg_match_all( "/_option\(\s*'(seb_[a-z0-9_]*)'/", (string) file_get_contents( $file ), $matches );
			foreach ( $matches[1] as $option ) {
				$this->assertContains( $option, $known, basename( $file ) );
			}
		}

		update_option( SEB_Install::DB_VERSION_OPTION, SEB_DB_VERSION, false );
		SEB_Settings::save( SEB_Settings::sanitize( array( 'shop_name' => 'Test Shop' ) )['values'] );
		update_option( SEB_Rest::FEW_SEATS_OPTION, 3 );
		SEB_Mailer::save_templates( array( 'received' => null ) );
		SEB_Form_Fields::save( array() );
		SEB_Transients::set( 'seb_rate_test', 1, MINUTE_IN_SECONDS );

		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'seb_' ) . '%' ) );
		$this->assertContains( SEB_Data_Registry::OPTIONS['settings'], $names );
		foreach ( $names as $name ) {
			if ( 0 !== strpos( $name, SEB_Data_Registry::TRANSIENT_INDEX ) ) {
				$this->assertContains( $name, $known, 'Not in SEB_Data_Registry::OPTIONS.' );
			}
		}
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
		SEB_Transients::set( 'seb_settings_draft_1', array( 'settings' => array() ), MINUTE_IN_SECONDS );
		SEB_Transients::set( 'seb_rate_test', 3, HOUR_IN_SECONDS );
		// Saved before the names were recorded: still deleted from the database.
		set_transient( 'seb_old_unrecorded', 1, MINUTE_IN_SECONDS );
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
		$this->assertFalse( get_transient( 'seb_old_unrecorded' ) );
		$this->assertSame( 'yes', get_transient( 'other_plugin' ), 'Other transients stay.' );
		$this->assertSame( array(), SEB_Transients::recorded() );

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

		foreach ( SEB_Data_Registry::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}

		$this->assertNull( get_role( SEB_Install::STAFF_ROLE ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( SEB_Install::CAP_MANAGE_BOOKINGS ) );
		$this->assertSame( array( 'subscriber' ), ( new WP_User( $staff ) )->roles );
		$this->assertSame( array( 'editor' ), array_values( ( new WP_User( $editor ) )->roles ), 'Staff with another role keep only that role.' );
		$this->assertFalse( user_can( $staff, SEB_Install::CAP_MANAGE_BOOKINGS ) );
	}

	/**
	 * With and without an external object cache, and with the setting on and off.
	 *
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public function transient_cases(): array {
		return array(
			'database, keep data'     => array( false, false ),
			'database, delete data'   => array( false, true ),
			'object cache, keep data' => array( true, false ),
			'object cache, delete'    => array( true, true ),
		);
	}

	/**
	 * The recorded transients are deleted from the cache or the database, with the list of their
	 * names; transients of other plugins stay.
	 *
	 * @dataProvider transient_cases
	 *
	 * @param bool $object_cache Whether an external object cache is used.
	 * @param bool $delete_data  Whether the setting to delete the data is on.
	 */
	public function test_transients( bool $object_cache, bool $delete_data ) {
		global $wpdb;

		if ( $delete_data ) {
			SEB_Settings::save( SEB_Settings::sanitize( array( 'delete_on_uninstall' => '1' ) )['values'] );
		}
		$was_using_cache = wp_using_ext_object_cache( $object_cache );

		try {
			$this->assertTrue( SEB_Transients::set( 'seb_rate_test', 3, 600 ) );
			$this->assertTrue( SEB_Transients::set( 'seb_settings_draft_7', array( 'shop_name' => 'Draft' ), 600 ) );
			$this->assertTrue( SEB_Transients::set( 'seb_rate_test', 4, 600 ), 'Saving again keeps one record.' );
			set_transient( 'other_plugin', 'yes', 600 );

			$this->assertSame( array( 'seb_rate_test', 'seb_settings_draft_7' ), SEB_Transients::recorded() );
			$this->assertSame( 4, get_transient( 'seb_rate_test' ) );
			$in_database = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, '_transient_seb_rate_test' ) );
			$this->assertSame( $object_cache ? 0 : 1, $in_database, 'With an object cache, transients are only in the cache.' );

			SEB_Uninstall::run();

			$this->assertFalse( get_transient( 'seb_rate_test' ) );
			$this->assertFalse( get_transient( 'seb_settings_draft_7' ) );
			$this->assertSame( 'yes', get_transient( 'other_plugin' ), 'Other transients stay.' );
			$this->assertSame( array(), SEB_Transients::recorded() );
		} finally {
			wp_using_ext_object_cache( $was_using_cache );
		}
	}

	/**
	 * Expired records are removed by the hourly task; deleting a transient removes its record.
	 */
	public function test_records_expire() {
		$now = time();
		SEB_Transients::set( 'seb_rate_short', 1, 60 );
		SEB_Transients::set( 'seb_rate_long', 1, 600 );
		SEB_Transients::set( 'seb_settings_draft_8', array(), 600 );

		SEB_Transients::forget_expired( $now + 59 );
		$this->assertSame( array( 'seb_rate_long', 'seb_rate_short', 'seb_settings_draft_8' ), SEB_Transients::recorded() );
		SEB_Transients::forget_expired( $now + 300 );
		$this->assertSame( array( 'seb_rate_long', 'seb_settings_draft_8' ), SEB_Transients::recorded() );

		SEB_Transients::delete( 'seb_settings_draft_8' );
		$this->assertSame( array( 'seb_rate_long' ), SEB_Transients::recorded() );
		$this->assertFalse( get_transient( 'seb_settings_draft_8' ) );

		SEB_Cron::run();
		$this->assertSame( array( 'seb_rate_long' ), SEB_Transients::recorded(), 'Not expired yet.' );
	}

	/**
	 * On a multisite network every site has its own list, and every site's transients are deleted.
	 */
	public function test_transients_on_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs with WP_MULTISITE=1.' );
		}

		$site = self::factory()->blog->create();
		foreach ( array( false, true ) as $object_cache ) {
			$was_using_cache = wp_using_ext_object_cache( $object_cache );
			try {
				SEB_Transients::set( 'seb_rate_main', 1, 600 );
				set_transient( 'other_plugin', 'main', 600 );
				switch_to_blog( $site );
				SEB_Transients::set( 'seb_rate_sub', 2, 600 );
				set_transient( 'other_plugin', 'sub', 600 );
				$this->assertSame( array( 'seb_rate_sub' ), SEB_Transients::recorded() );
				restore_current_blog();
				$this->assertSame( array( 'seb_rate_main' ), SEB_Transients::recorded() );

				SEB_Uninstall::run();

				$this->assertFalse( get_transient( 'seb_rate_main' ) );
				$this->assertSame( 'main', get_transient( 'other_plugin' ) );
				$this->assertSame( array(), SEB_Transients::recorded() );
				switch_to_blog( $site );
				$this->assertFalse( get_transient( 'seb_rate_sub' ) );
				$this->assertSame( 'sub', get_transient( 'other_plugin' ) );
				$this->assertSame( array(), SEB_Transients::recorded() );
				restore_current_blog();
			} finally {
				wp_using_ext_object_cache( $was_using_cache );
			}
		}
	}

	/**
	 * Gives a user settings of the event screens and of other screens.
	 *
	 * @return int User ID.
	 */
	private function user_with_screen_settings(): int {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( SEB_Uninstall::USER_META as $key ) {
			update_user_meta( $user, $key, array( 'test' ) );
		}
		update_user_meta( $user, 'closedpostboxes_post', array( 'postexcerpt' ) );
		update_user_meta( $user, 'manageedit-postcolumnshidden', array( 'tags' ) );
		update_user_meta( $user, 'edit_post_per_page', 50 );

		return $user;
	}

	/**
	 * Checks which screen settings a user still has.
	 *
	 * @param int  $user       User ID.
	 * @param bool $event_meta Whether the event screens' settings should still be there.
	 * @return void
	 */
	private function assert_screen_settings( int $user, bool $event_meta ) {
		$this->assertInstanceOf( WP_User::class, get_userdata( $user ), 'The user is kept.' );
		foreach ( SEB_Uninstall::USER_META as $key ) {
			$this->assertSame( $event_meta, metadata_exists( 'user', $user, $key ), $key );
		}
		$this->assertSame( array( 'postexcerpt' ), get_user_meta( $user, 'closedpostboxes_post', true ), 'Other screens keep their settings.' );
		$this->assertSame( array( 'tags' ), get_user_meta( $user, 'manageedit-postcolumnshidden', true ) );
		$this->assertSame( '50', get_user_meta( $user, 'edit_post_per_page', true ) );
	}

	/**
	 * The event screens' user settings are deleted only with the setting on; the featured image of
	 * an event always stays.
	 */
	public function test_event_screen_settings() {
		foreach ( array( false, true ) as $delete_data ) {
			$user  = $this->user_with_screen_settings();
			$event = self::factory()->post->create( array( 'post_type' => SEB_Event_Type::POST_TYPE ) );
			$image = self::factory()->attachment->create_object(
				'tour.jpg',
				$event,
				array(
					'post_mime_type' => 'image/jpeg',
					'post_type'      => 'attachment',
				)
			);
			update_post_meta( $event, '_thumbnail_id', $image );
			SEB_Settings::save( SEB_Settings::sanitize( array( 'delete_on_uninstall' => $delete_data ? '1' : '0' ) )['values'] );

			SEB_Uninstall::run();

			$this->assert_screen_settings( $user, ! $delete_data );
			$this->assertSame( ! $delete_data, get_post( $event ) instanceof WP_Post );
			$this->assertInstanceOf( WP_Post::class, get_post( $image ), 'The featured image stays in the media library.' );
		}
	}

	/**
	 * On a multisite network the shared user settings are kept while any site keeps its data.
	 */
	public function test_event_screen_settings_on_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs with WP_MULTISITE=1.' );
		}

		$user  = $this->user_with_screen_settings();
		$site  = self::factory()->blog->create();
		$on    = SEB_Settings::sanitize( array( 'delete_on_uninstall' => '1' ) )['values'];
		$off   = SEB_Settings::sanitize( array( 'delete_on_uninstall' => '0' ) )['values'];
		$cases = array(
			array( $on, $off, true ),
			array( $off, $on, true ),
			array( $on, $on, false ),
		);
		foreach ( $cases as list( $main, $sub, $kept ) ) {
			SEB_Settings::save( $main );
			switch_to_blog( $site );
			SEB_Settings::save( $sub );
			restore_current_blog();

			SEB_Uninstall::run();

			$this->assert_screen_settings( $user, $kept );
		}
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
