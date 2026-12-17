<?php
/**
 * Tests for the exporter and the eraser as the WordPress personal data tools call them.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Privacy with the Ajax requests of Tools > Export Personal Data and Erase Personal Data.
 */
class SEB_Privacy_Tools_Test extends WP_Ajax_UnitTestCase {

	/**
	 * Address of the requests.
	 */
	const EMAIL = 'guest@example.com';

	/**
	 * Event ID.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Loads the privacy tools of WordPress.
	 */
	public static function set_up_before_class() {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
		parent::set_up_before_class();
	}

	/**
	 * Creates an event, signs in an administrator, and adds what WordPress hooks in its admin screens.
	 */
	public function set_up() {
		parent::set_up();
		$this->event_id = self::factory()->post->create( array( 'post_type' => SEB_Event_Type::POST_TYPE ) );
		$this->_setRole( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		add_action( 'wp_ajax_wp-privacy-erase-personal-data', 'wp_ajax_wp_privacy_erase_personal_data', 1 );
		add_action( 'wp_ajax_wp-privacy-export-personal-data', 'wp_ajax_wp_privacy_export_personal_data', 1 );
		add_filter( 'wp_privacy_personal_data_erasure_page', 'wp_privacy_process_personal_data_erasure_page', 10, 5 );
		add_filter( 'wp_privacy_personal_data_export_page', 'wp_privacy_process_personal_data_export_page', 10, 7 );
		// Only the number of files is checked; making them needs the zip extension.
		remove_action( 'wp_privacy_personal_data_export_file', 'wp_privacy_generate_personal_data_export_file', 10 );
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Adds a booking with fictitious personal data and an email sent to it.
	 *
	 * @return int Booking ID.
	 */
	private function add_booking(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => 'T' . wp_generate_password( 10, false ),
				'event_id'       => $this->event_id,
				'event_date'     => '2026-12-01',
				'start_time'     => '11:00:00',
				'quantities'     => '{"adult":2}',
				'total_people'   => 2,
				'counted_people' => 2,
				'name'           => 'Test Guest',
				'email'          => self::EMAIL,
				'phone'          => '090-0000-3333',
				'extra_fields'   => '[]',
				'status'         => 'approved',
				'created_at'     => '2026-11-01 09:00:00',
			)
		);
		$id = (int) $wpdb->insert_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->insert(
			SEB_Install::table_name( 'mail_log' ),
			array(
				'booking_id' => $id,
				'mail_type'  => 'approved',
				'recipient'  => self::EMAIL,
				'result'     => 'sent',
				'message'    => 'See you, Test Guest.',
				'sent_at'    => '2026-11-02 09:00:00',
			)
		);

		return $id;
	}

	/**
	 * Recipients in the mail log of a booking.
	 *
	 * @param int $id Booking ID.
	 * @return string[]
	 */
	private function recipients( int $id ): array {
		return array_column( SEB_Mailer::get_log( $id ), 'recipient' );
	}

	/**
	 * A request whose email address is confirmed.
	 *
	 * @param string $type export_personal_data or remove_personal_data.
	 * @return int Request ID.
	 */
	private function request( string $type ): int {
		$id = wp_create_user_request( self::EMAIL, $type, array(), 'confirmed' );
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Sends the Ajax request for a page of this plugin, which is the last exporter and eraser.
	 *
	 * @param string $tool       export or erase.
	 * @param int    $request_id Request ID.
	 * @param int    $page       Page.
	 * @param bool   $by_email   Whether the export is sent by email.
	 * @return array<string, mixed> Response.
	 */
	private function send( string $tool, int $request_id, int $page = 1, bool $by_email = false ): array {
		$callbacks = apply_filters( 'export' === $tool ? 'wp_privacy_personal_data_exporters' : 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress hooks.
		$this->assertSame( 'simple-event-booking', array_key_last( $callbacks ) );

		$this->_last_response = '';

		$_POST = array(
			'id'                                       => $request_id,
			'export' === $tool ? 'exporter' : 'eraser' => count( $callbacks ),
			'page'                                     => $page,
			'sendAsEmail'                              => $by_email ? 'true' : 'false',
			'security'                                 => wp_create_nonce( "wp-privacy-{$tool}-personal-data-{$request_id}" ),
		);
		try {
			$this->_handleAjax( "wp-privacy-{$tool}-personal-data" );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e ); // Every response ends like this.
		}

		return json_decode( $this->_last_response, true );
	}

	/**
	 * Sends a request while the search of the bookings fails in MySQL (the table is missing).
	 *
	 * @param callable $send Sends the request.
	 * @return array<string, mixed> Response.
	 */
	private function while_the_search_fails( callable $send ): array {
		return $this->while_a_query_fails( 'SELECT * FROM', 'bookings', $send );
	}

	/**
	 * Sends a request while the queries of a kind fail in MySQL (the table is missing).
	 *
	 * @param string   $verb  Start of the queries, up to the table.
	 * @param string   $table Name of the table, such as bookings.
	 * @param callable $send  Sends the request.
	 * @return array<string, mixed> Response.
	 */
	private function while_a_query_fails( string $verb, string $table, callable $send ): array {
		global $wpdb;

		$table = SEB_Install::table_name( $table );
		$break = static fn( $query ) => str_starts_with( $query, "{$verb} `{$table}`" ) ? str_replace( $table, 'seb_no_such_table', $query ) : $query;

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			return $send();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Checks that a request is still open, so it can be run again.
	 *
	 * @param int $request_id Request ID.
	 * @return void
	 */
	private function assert_open( int $request_id ) {
		$request = wp_get_user_request( $request_id );
		$this->assertSame( 'request-confirmed', $request->status );
		$this->assertEmpty( $request->completed_timestamp );
	}

	/**
	 * Checks that a request is completed.
	 *
	 * @param int $request_id Request ID.
	 * @return void
	 */
	private function assert_completed( int $request_id ) {
		$request = wp_get_user_request( $request_id );
		$this->assertSame( 'request-completed', $request->status );
		$this->assertNotEmpty( $request->completed_timestamp );
	}

	/**
	 * A request whose bookings could not be searched is not completed, though this is the last eraser.
	 * The same request erases them once the search works.
	 */
	public function test_failed_erasure_is_not_completed() {
		$id         = $this->add_booking();
		$before     = SEB_Booking::get( $id );
		$request_id = $this->request( 'remove_personal_data' );

		$response = $this->while_the_search_fails( fn() => $this->send( 'erase', $request_id ) );
		$this->assertFalse( $response['success'] );
		$this->assertSame( 'seb_erase_failed', $response['data'][0]['code'] );
		$this->assertStringNotContainsString( self::EMAIL, $this->_last_response );
		$this->assertStringNotContainsString( 'SELECT', $this->_last_response );
		$this->assert_open( $request_id );
		$this->assertSame( $before, SEB_Booking::get( $id ) );
		$this->assertSame( array( self::EMAIL ), $this->recipients( $id ) );

		$response = $this->send( 'erase', $request_id );
		$this->assertTrue( $response['success'] );
		$this->assertTrue( $response['data']['items_removed'] );
		$this->assert_completed( $request_id );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
		$this->assertSame( array( '' ), $this->recipients( $id ) );
	}

	/**
	 * If the second page fails, running the request again from the first page erases the rest.
	 */
	public function test_erasure_that_failed_halfway() {
		$ids = array();
		for ( $i = 0; $i <= SEB_Privacy::PAGE_SIZE; $i++ ) {
			$ids[] = $this->add_booking();
		}
		$last       = end( $ids );
		$request_id = $this->request( 'remove_personal_data' );

		$this->assertFalse( $this->send( 'erase', $request_id )['data']['done'] );
		$this->assertFalse( $this->while_the_search_fails( fn() => $this->send( 'erase', $request_id, 2 ) )['success'] );
		$this->assert_open( $request_id );
		$this->assertSame( 'Test Guest', SEB_Booking::get( $last )['name'] );

		$this->assertTrue( $this->send( 'erase', $request_id )['data']['done'] );
		$this->assert_completed( $request_id );
		foreach ( $ids as $id ) {
			$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
			$this->assertSame( array( '' ), $this->recipients( $id ) );
		}
	}

	/**
	 * A request is not completed either if a write fails. The same request erases the rest.
	 *
	 * @dataProvider data_writes
	 * @param string $table      Table of the update that fails.
	 * @param bool   $anonymized Whether the booking is anonymized by then.
	 */
	public function test_erasure_whose_write_fails( string $table, bool $anonymized ) {
		$id = $this->add_booking();
		// An email to this address about a booking that now has another address.
		$moved = $this->add_booking();
		$this->assertSame( 1, $GLOBALS['wpdb']->update( SEB_Install::table_name( 'bookings' ), array( 'email' => 'new@example.com' ), array( 'id' => $moved ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$request_id = $this->request( 'remove_personal_data' );

		$response = $this->while_a_query_fails( 'UPDATE', $table, fn() => $this->send( 'erase', $request_id ) );
		$this->assertFalse( $response['success'] );
		$this->assertSame( array( 'seb_erase_failed' ), array_column( $response['data'], 'code' ) );
		$this->assertStringNotContainsString( self::EMAIL, $this->_last_response );
		$this->assertStringNotContainsString( 'UPDATE', $this->_last_response );
		$this->assert_open( $request_id );
		$this->assertSame( $anonymized, SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );

		$this->assertTrue( $this->send( 'erase', $request_id )['success'] );
		$this->assert_completed( $request_id );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
		$this->assertSame( array( '' ), $this->recipients( $id ) );
		$this->assertSame( array( '' ), $this->recipients( $moved ) );
		$this->assertSame( 'new@example.com', SEB_Booking::get( $moved )['email'] );
	}

	/**
	 * The updates of the eraser.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function data_writes(): array {
		return array(
			'booking'                    => array( 'bookings', false ),
			'emails sent to the address' => array( 'mail_log', true ),
		);
	}

	/**
	 * No bookings is not a failure: the request is completed.
	 */
	public function test_erasure_without_bookings() {
		$request_id = $this->request( 'remove_personal_data' );
		$response   = $this->send( 'erase', $request_id );

		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['items_removed'] );
		$this->assertFalse( $response['data']['items_retained'] );
		$this->assert_completed( $request_id );
	}

	/**
	 * A failed export makes no file, sends no email and is not completed. The same request works once
	 * the search does, as a download and by email.
	 */
	public function test_failed_export() {
		$this->add_booking();
		$request_id = $this->request( 'export_personal_data' );
		$files      = did_action( 'wp_privacy_personal_data_export_file' );

		foreach ( array( false, true ) as $by_email ) {
			$response = $this->while_the_search_fails( fn() => $this->send( 'export', $request_id, 1, $by_email ) );
			$this->assertFalse( $response['success'] );
			$this->assertSame( 'seb_export_failed', $response['data'][0]['code'] );
			$this->assertStringNotContainsString( self::EMAIL, $this->_last_response );
			$this->assertStringNotContainsString( 'SELECT', $this->_last_response );
		}
		$this->assertSame( $files, did_action( 'wp_privacy_personal_data_export_file' ) );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assert_open( $request_id );

		$response = $this->send( 'export', $request_id );
		$this->assertTrue( $response['success'] );
		$this->assertArrayHasKey( 'url', $response['data'] );
		$this->assertSame( $files + 1, did_action( 'wp_privacy_personal_data_export_file' ) );

		$this->assertTrue( $this->send( 'export', $request_id, 1, true )['success'] );
		$this->assertSame( $files + 2, did_action( 'wp_privacy_personal_data_export_file' ) );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assert_completed( $request_id );
	}

	/**
	 * The script that shows the reason is loaded only on the export screen, with a fixed text.
	 */
	public function test_script_of_the_export_screen() {
		foreach ( array( 'erase-personal-data.php', 'tools.php' ) as $screen ) {
			SEB_Privacy::enqueue_export_error( $screen );
			$this->assertFalse( wp_script_is( 'seb-privacy-tools' ), $screen );
		}

		$this->assertIsInt( has_action( 'admin_enqueue_scripts', array( SEB_Privacy::class, 'enqueue_export_error' ) ) );
		SEB_Privacy::enqueue_export_error( 'export-personal-data.php' );
		$this->assertTrue( wp_script_is( 'seb-privacy-tools' ) );
		$this->assertSame( array( 'privacy-tools' ), wp_scripts()->registered['seb-privacy-tools']->deps );
		$this->assertStringContainsString(
			'{"code":"seb_export_failed","message":"Some bookings or emails could not be read, so the personal data was not exported. Please try again."}',
			implode( '', wp_scripts()->get_data( 'seb-privacy-tools', 'before' ) )
		);
		wp_dequeue_script( 'seb-privacy-tools' );
		wp_deregister_script( 'seb-privacy-tools' );
	}
}
