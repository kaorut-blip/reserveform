<?php
/**
 * Tests for booking processing, its REST endpoint and the booking form.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Booking, SEB_Rest::create_booking() and [seb_booking_form].
 */
class SEB_Booking_Test extends WP_UnitTestCase {

	/**
	 * Session date used by the tests. The deadline is 3 days before.
	 */
	const DATE = '2027-01-10';

	/**
	 * Event with a daily 11:00 session and capacity 8.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Creates the event.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Test tour',
			)
		);
		SEB_Event_Type::save_settings(
			$this->event_id,
			array(
				'capacity'        => 8,
				'deadline_days'   => 3,
				'max_per_booking' => 8,
				'inquiry_url'     => 'https://example.com/contact',
				'categories'      => array(
					array(
						'key'    => 'adult',
						'label'  => 'Adult',
						'price'  => 2000,
						'counts' => true,
					),
					array(
						'key'    => 'child',
						'label'  => 'Child',
						'price'  => 0,
						'counts' => false,
					),
				),
			)
		);
		$wpdb->insert(
			SEB_Install::table_name( 'rules' ),
			array(
				'event_id'    => $this->event_id,
				'weekdays'    => '1,2,3,4,5,6,7,8',
				'start_times' => '["11:00"]',
			)
		);
	}

	/**
	 * Clears the request globals.
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * A valid booking.
	 *
	 * @param int                   $adults   Adults.
	 * @param int                   $children Children.
	 * @param array<string, string> $fields   Answers to override.
	 * @return array<string, mixed>
	 */
	private function get_input( int $adults, int $children = 0, array $fields = array() ): array {
		return array(
			'event'      => $this->event_id,
			'date'       => self::DATE,
			'time'       => '11:00',
			'quantities' => array(
				'adult' => $adults,
				'child' => $children,
			),
			'fields'     => array_merge(
				array(
					'name'      => 'Test User',
					'name_kana' => 'Test',
					'email'     => 'test@example.com',
					'phone'     => '000-0000-0000',
					'note'      => "Line 1\nLine 2",
					'agree'     => '1',
				),
				$fields
			),
		);
	}

	/**
	 * Creates a booking.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $now   Current time.
	 * @return string|WP_Error
	 */
	private function create( array $input, string $now = '2027-01-05 10:00' ) {
		return SEB_Booking::create( $input, new DateTimeImmutable( $now, wp_timezone() ) );
	}

	/**
	 * Asserts that a result is an error with a code.
	 *
	 * @param string $code   Code.
	 * @param mixed  $result Result.
	 */
	private function assert_error( string $code, $result ) {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * A booking is saved as pending with all its details.
	 */
	public function test_create() {
		global $wpdb;

		$number = $this->create( $this->get_input( 2, 1 ) );
		$this->assertMatchesRegularExpression( '/^270105-[A-Z2-9]{5}$/', $number );

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE booking_number = %s', SEB_Install::table_name( 'bookings' ), $number ), ARRAY_A );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '3', $row['total_people'] );
		$this->assertSame( '2', $row['counted_people'] );
		$this->assertSame( '{"adult":2,"child":1}', $row['quantities'] );
		$this->assertSame( 'Test User', $row['name'] );
		$this->assertSame( "Line 1\nLine 2", $row['note'] );
		$this->assertSame( '2027-01-05 10:00:00', $row['created_at'] );
		$this->assertSame( 'agree', json_decode( $row['extra_fields'], true )[0]['key'] );
		$this->assertSame( 2, SEB_Schedule::count_booked( $this->event_id, self::DATE, '11:00' ) );
	}

	/**
	 * With one seat left, the first of two bookings gets it and the second is refused.
	 */
	public function test_last_seat() {
		$this->create( $this->get_input( 7 ) );

		$this->assertIsString( $this->create( $this->get_input( 1 ) ) );
		$this->assert_error( 'seb_unavailable', $this->create( $this->get_input( 1 ) ) );
		$this->assertSame( 8, SEB_Schedule::count_booked( $this->event_id, self::DATE, '11:00' ) );
	}

	/**
	 * While another connection is saving a booking for the session, a booking must wait and is not saved without the lock.
	 */
	public function test_session_is_locked() {
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = SEB_Booking::lock_name( $this->event_id, self::DATE, '11:00' );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		$this->assert_error( 'seb_busy', $this->create( $this->get_input( 1 ) ) );
		$this->assertSame( 0, SEB_Schedule::count_booked( $this->event_id, self::DATE, '11:00' ) );

		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		$this->assertIsString( $this->create( $this->get_input( 1 ) ) );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ), 'The lock is released after saving.' );
		$other->close();
	}

	/**
	 * More people than seats left are refused, also when checking before the confirmation step.
	 */
	public function test_not_enough_seats() {
		$this->create( $this->get_input( 6 ) );

		$this->assert_error( 'seb_not_enough_seats', $this->create( $this->get_input( 3 ) ) );
		$this->assert_error( 'seb_not_enough_seats', SEB_Booking::check( $this->get_input( 3 ), new DateTimeImmutable( '2027-01-05', wp_timezone() ) ) );
		$this->assertIsString( $this->create( $this->get_input( 2, 4 ) ), 'Children do not use seats.' );
	}

	/**
	 * Eight adults with four children are accepted; nine adults are sent to the inquiry page.
	 */
	public function test_limit_per_booking() {
		$result = $this->create( $this->get_input( 9 ) );
		$this->assert_error( 'seb_invalid', $result );
		$this->assertArrayHasKey( 'quantities', $result->get_error_data()['fields'] );
		$this->assertSame( 'https://example.com/contact', $result->get_error_data()['inquiry'] );

		$this->assertIsString( $this->create( $this->get_input( 8, 4 ) ) );
	}

	/**
	 * Bookings need at least one person who uses a seat, and valid numbers.
	 */
	public function test_invalid_people() {
		foreach ( array( $this->get_input( 0 ), $this->get_input( 0, 2 ), $this->get_input( -1 ), $this->get_input( 1, 100 ) ) as $input ) {
			$result = $this->create( $input );
			$this->assert_error( 'seb_invalid', $result );
			$this->assertSame( array( 'quantities' ), array_keys( $result->get_error_data()['fields'] ) );
		}
	}

	/**
	 * Bookings are accepted until the end of the day, 3 days before.
	 */
	public function test_deadline() {
		$this->assert_error( 'seb_unavailable', $this->create( $this->get_input( 1 ), '2027-01-08 00:00:00' ) );
		$this->assertIsString( $this->create( $this->get_input( 1 ), '2027-01-07 23:59:59' ) );
	}

	/**
	 * Closed days, unknown times and invalid dates cannot be booked.
	 */
	public function test_unavailable_sessions() {
		$this->assert_error( 'seb_unavailable', $this->create( array( 'time' => '12:00' ) + $this->get_input( 1 ) ) );
		$this->assert_error( 'seb_unavailable', $this->create( array( 'date' => 'x' ) + $this->get_input( 1 ) ) );
		$this->assert_error( 'seb_unavailable', $this->create( array( 'event' => 0 ) + $this->get_input( 1 ) ) );

		SEB_Closures::add( self::DATE, null );
		$this->assert_error( 'seb_unavailable', $this->create( $this->get_input( 1 ) ) );
	}

	/**
	 * Every answer is checked; full-width phone numbers are accepted.
	 */
	public function test_invalid_answers() {
		$result = $this->create(
			$this->get_input(
				1,
				0,
				array(
					'name'      => ' ',
					'name_kana' => str_repeat( 'a', 101 ),
					'email'     => 'test@',
					'phone'     => 'abc',
					'note'      => '',
					'agree'     => '',
				)
			)
		);
		$this->assertSame( array( 'name', 'name_kana', 'email', 'phone', 'agree' ), array_keys( $result->get_error_data()['fields'] ) );

		$answers = SEB_Form_Fields::validate( array( 'phone' => '０００ー００００−００００' ) );
		$this->assertSame( '000-0000-0000', $answers['values']['phone'] );
		$this->assertArrayNotHasKey( 'phone', $answers['errors'] );
	}

	/**
	 * The summary lists the price and every answer.
	 */
	public function test_summary() {
		$booking = SEB_Booking::check( $this->get_input( 2, 1 ), new DateTimeImmutable( '2027-01-05', wp_timezone() ) );
		$summary = array_column( SEB_Booking::summary( $booking ), 'value', 'label' );

		$this->assertSame( 'Test tour', $summary['Event'] );
		$this->assertSame( 'Adult: 2 / Child: 1', $summary['Number of people'] );
		$this->assertSame( '4,000 yen', $summary['Price'] );
		$this->assertSame( 'Test User', $summary['Full name'] );
		$this->assertSame( 'Yes', $summary['I agree to the notes and the privacy policy.'] );
	}

	/**
	 * Sends a booking for a session 30 days from now through the REST API as a visitor.
	 *
	 * @param array<string, mixed> $params Parameters to override.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return WP_REST_Response
	 */
	private function post( array $params = array(), bool $nonce = true ): WP_REST_Response {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'POST', '/seb/v1/bookings' );
		$request->set_header( 'Content-Type', 'application/json' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$input = array( 'date' => wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) ) + $this->get_input( 1 );
		$request->set_body( wp_json_encode( $params + $input ) );

		return rest_do_request( $request );
	}

	/**
	 * Visitors can check and send a booking. Checking does not save anything.
	 */
	public function test_rest_booking() {
		global $wpdb;

		$count = fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %d', SEB_Install::table_name( 'bookings' ), $this->event_id ) );

		$response = $this->post( array( 'check' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotEmpty( $response->get_data()['summary'] );
		$this->assertSame( 0, $count() );

		$response = $this->post();
		$this->assertSame( 201, $response->get_status() );
		$this->assertNotEmpty( $response->get_data()['number'] );
		$this->assertSame( 1, $count() );
	}

	/**
	 * Requests without a nonce, with the hidden field filled in, or too many in a row are refused.
	 */
	public function test_rest_protection() {
		$this->assertContains( $this->post( array(), false )->get_status(), array( 401, 403 ) );
		$this->assertSame( 400, $this->post( array( 'website' => 'x' ) )->get_status(), 'Counted too.' );

		for ( $i = 1; $i < SEB_Rest::RATE_LIMIT; $i++ ) {
			$date = wp_date( 'Y-m-d', time() + ( 30 + $i ) * DAY_IN_SECONDS );
			$this->assertSame( 201, $this->post( array( 'date' => $date ) )->get_status() );
		}
		$response = $this->post();
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'seb_rate_limit', $response->get_data()['code'] );
	}

	/**
	 * Checking has a limit of its own: checking again and again stops, refused input counts, and the
	 * booking can still be sent.
	 */
	public function test_rate_limit_of_checking() {
		$this->assertSame(
			400,
			$this->post(
				array(
					'check'  => true,
					'fields' => array(),
				)
			)->get_status()
		);
		for ( $i = 1; $i < SEB_Rest::RATE_LIMIT; $i++ ) {
			$this->assertSame( 200, $this->post( array( 'check' => true ) )->get_status() );
		}
		$response = $this->post( array( 'check' => true ) );
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'seb_rate_limit', $response->get_data()['code'] );
		$this->assertSame(
			429,
			$this->post(
				array(
					'check'   => true,
					'website' => 'x',
				)
			)->get_status()
		);

		$this->assertSame( 201, $this->post()->get_status(), 'Checking does not use the limit of sending.' );
	}

	/**
	 * Refused bookings count toward the limit of sending.
	 */
	public function test_rate_limit_counts_refused_bookings() {
		for ( $i = 0; $i < SEB_Rest::RATE_LIMIT; $i++ ) {
			$this->assertSame( 400, $this->post( array( 'fields' => array() ) )->get_status() );
		}
		$this->assertSame( 429, $this->post()->get_status() );
		$this->assertSame( 200, $this->post( array( 'check' => true ) )->get_status() );
	}

	/**
	 * Over the limit, the request stops before Cloudflare, saving and email.
	 */
	public function test_rate_limit_stops_before_everything() {
		global $wpdb;

		$answer = array( 'success' => true );
		$sent   = array();
		$filter = $this->mock_turnstile( $answer, $sent );
		for ( $i = 0; $i < SEB_Rest::RATE_LIMIT; $i++ ) {
			$this->post( array( 'website' => 'x' ) );
		}
		reset_phpmailer_instance();

		$this->assertSame( 429, $this->post( array( 'turnstile' => 'good-token' ) )->get_status() );
		remove_filter( 'pre_http_request', $filter, 10 );

		$this->assertSame( array(), $sent, 'Cloudflare is not asked.' );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %d', SEB_Install::table_name( 'bookings' ), $this->event_id ) ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ), 'No email is sent.' );
	}

	/**
	 * The count is kept per kind and per visitor, with a hashed IP address, and ends with its period.
	 */
	public function test_rate_limit_record() {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$key                    = SEB_Rest::rate_key( SEB_Rest::RATE_SUBMIT );
		$this->assertStringNotContainsString( '192.0.2.10', $key );
		$this->assertNotSame( $key, SEB_Rest::rate_key( SEB_Rest::RATE_CHECK ) );

		$this->assertTrue( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );
		$record = get_transient( $key );
		$this->assertSame( 1, $record['count'] );
		$this->assertEqualsWithDelta( time() + SEB_Rest::RATE_PERIOD, $record['until'], 5 );
		$this->assertContains( $key, SEB_Transients::recorded(), 'Its name is recorded, so the hourly task and uninstalling can remove it.' );

		// The period does not start again with each request.
		SEB_Transients::set(
			$key,
			array(
				'count' => SEB_Rest::RATE_LIMIT - 1,
				'until' => time() + 30,
			),
			30
		);
		$this->assertTrue( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );
		$this->assertEqualsWithDelta( time() + 30, get_transient( $key )['until'], 2 );
		$this->assertWPError( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );

		// Another visitor is not affected.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.11';
		$this->assertTrue( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );

		// After the period, sending works again.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		SEB_Transients::set(
			$key,
			array(
				'count' => SEB_Rest::RATE_LIMIT,
				'until' => time() - 1,
			),
			30
		);
		$this->assertSame( 201, $this->post()->get_status() );
		$this->assertSame( 1, get_transient( $key )['count'] );

		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * While another request holds the count of the same visitor, the request waits and does not
	 * count on its own.
	 */
	public function test_rate_limit_waits_for_the_lock() {
		global $wpdb;

		$key  = SEB_Rest::rate_key( SEB_Rest::RATE_SUBMIT );
		$lock = 'seb_' . md5( DB_NAME . $wpdb->options . '|' . $key );

		// A second connection holds the lock, like a request at the same time.
		$other = $this->other_connection();
		$this->assertSame( '1', $other->query( "SELECT GET_LOCK('" . $other->real_escape_string( $lock ) . "', 0)" )->fetch_row()[0] );

		$started = microtime( true );
		$result  = SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT );
		$this->assertWPError( $result );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertGreaterThanOrEqual( SEB_Booking::LOCK_TIMEOUT - 1, microtime( true ) - $started, 'It waited for the other request.' );
		$this->assertFalse( get_transient( $key ), 'Nothing was counted without the lock.' );

		$other->query( "SELECT RELEASE_LOCK('" . $other->real_escape_string( $lock ) . "')" );
		$other->close();
		$this->assertTrue( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );
	}

	/**
	 * A second database connection, like the one of another request.
	 *
	 * @return mysqli
	 */
	private function other_connection(): mysqli {
		global $wpdb;

		list( $host, $port, $socket ) = $wpdb->parse_db_host( DB_HOST );
		$link                         = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- A second connection, which $wpdb cannot give.
		$this->assertTrue( $link->real_connect( (string) $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port, $socket ) );

		return $link;
	}

	/**
	 * On a network each site counts on its own.
	 */
	public function test_rate_limit_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		for ( $i = 0; $i < SEB_Rest::RATE_LIMIT; $i++ ) {
			SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT );
		}
		$this->assertWPError( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );

		switch_to_blog( self::factory()->blog->create() );
		$this->assertTrue( SEB_Rest::count_request( SEB_Rest::RATE_SUBMIT ) );
		restore_current_blog();
	}

	/**
	 * Turns Cloudflare Turnstile on and answers its checks with $answer (null: Cloudflare cannot be reached).
	 *
	 * @param array<string, bool>|null $answer Answer from Cloudflare.
	 * @param array<int, array>        $sent   Receives the data sent to Cloudflare.
	 * @return callable The filter, to remove it later.
	 */
	private function mock_turnstile( ?array &$answer, array &$sent ): callable {
		SEB_Settings::save(
			array(
				'turnstile_site_key'   => '1x00000000000000000000AA',
				'turnstile_secret_key' => 'test-secret-key',
			)
		);
		$filter = static function ( $pre, $args, $url ) use ( &$answer, &$sent ) {
			if ( SEB_Rest::TURNSTILE_VERIFY_URL !== $url ) {
				return $pre;
			}
			$sent[] = $args['body'];
			if ( null === $answer ) {
				return new WP_Error( 'http_request_failed', 'Timeout.' );
			}

			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( $answer ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $filter, 10, 3 );

		return $filter;
	}

	/**
	 * With Turnstile on, sending needs a token that Cloudflare accepts. Checking needs none.
	 */
	public function test_turnstile() {
		$answer = array( 'success' => true );
		$sent   = array();
		$filter = $this->mock_turnstile( $answer, $sent );

		$this->assertSame( 200, $this->post( array( 'check' => true ) )->get_status() );
		$this->assertSame( array(), $sent, 'Checking does not ask Cloudflare.' );

		$response = $this->post();
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'seb_turnstile', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'turnstile', $response->get_data()['data']['fields'] );
		$this->assertSame( array(), $sent, 'An empty token is not sent.' );

		$answer = array( 'success' => false );
		$this->assertSame( 400, $this->post( array( 'turnstile' => 'bad-token' ) )->get_status() );

		$answer = null;
		$this->assertSame( 503, $this->post( array( 'turnstile' => 'any-token' ) )->get_status() );

		$answer = array( 'success' => true );
		$this->assertSame( 201, $this->post( array( 'turnstile' => 'good-token' ) )->get_status() );
		$this->assertSame(
			array(
				'secret'   => 'test-secret-key',
				'response' => 'good-token',
			),
			end( $sent ),
			'Only the secret and the token are sent, not the IP address.'
		);

		remove_filter( 'pre_http_request', $filter, 10 );
	}

	/**
	 * With Turnstile on, the form shows the check and loads Cloudflare's script.
	 */
	public function test_form_shows_turnstile() {
		$_GET = array(
			'seb_event' => (string) $this->event_id,
			'seb_date'  => wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
			'seb_time'  => '11:00',
		);
		$this->assertStringNotContainsString( 'cf-turnstile', do_shortcode( '[seb_booking_form]' ) );
		$this->assertFalse( wp_script_is( 'seb-turnstile', 'enqueued' ) );

		SEB_Settings::save( array( 'turnstile_site_key' => '1x00000000000000000000AA' ) );
		$this->assertStringNotContainsString( 'cf-turnstile', do_shortcode( '[seb_booking_form]' ), 'Both keys are needed.' );

		SEB_Settings::save( array( 'turnstile_secret_key' => 'test-secret-key' ) );
		$html = do_shortcode( '[seb_booking_form]' );
		$this->assertStringContainsString( 'class="cf-turnstile" data-sitekey="1x00000000000000000000AA"', $html );
		$this->assertStringNotContainsString( 'test-secret-key', $html );
		$this->assertTrue( wp_script_is( 'seb-turnstile', 'enqueued' ) );
	}

	/**
	 * The secret key is kept when left empty, and both keys can be deleted.
	 */
	public function test_turnstile_settings() {
		$keys = array(
			'turnstile_site_key'   => '1x00000000000000000000AA',
			'turnstile_secret_key' => 'test-secret-key',
		);

		$turnstile_errors = static fn( array $result ) => array_values( array_intersect( $result['errors'], array_keys( $keys ) ) );

		$result = SEB_Settings::sanitize( $keys );
		$this->assertSame( array(), $turnstile_errors( $result ) );
		$this->assertSame( $keys, array_intersect_key( $result['values'], $keys ) );
		SEB_Settings::save( $result['values'] );
		$this->assertTrue( SEB_Settings::turnstile_enabled() );

		$result = SEB_Settings::sanitize(
			array(
				'turnstile_site_key'   => 'new-site-key',
				'turnstile_secret_key' => '',
			)
		);
		SEB_Settings::save( $result['values'] );
		$this->assertSame( 'test-secret-key', SEB_Settings::get()['turnstile_secret_key'], 'An empty secret key keeps the saved one.' );
		$this->assertSame( 'new-site-key', SEB_Settings::get()['turnstile_site_key'] );

		$result = SEB_Settings::sanitize(
			array(
				'turnstile_site_key'   => 'a b',
				'turnstile_secret_key' => 'key"with"quotes',
			)
		);
		$this->assertSame( array_keys( $keys ), $turnstile_errors( $result ) );

		$result = SEB_Settings::sanitize(
			array(
				'turnstile_clear'    => '1',
				'turnstile_site_key' => 'x',
			)
		);
		SEB_Settings::save( $result['values'] );
		$this->assertFalse( SEB_Settings::turnstile_enabled() );
		$this->assertSame( '', SEB_Settings::get()['turnstile_secret_key'] );
	}

	/**
	 * The form is shown for an open session, and a message otherwise.
	 */
	public function test_form_shortcode() {
		$this->assertStringContainsString( 'Please choose a date and time', do_shortcode( '[seb_booking_form]' ) );

		$_GET = array(
			'seb_event' => (string) $this->event_id,
			'seb_date'  => wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
			'seb_time'  => '11:00',
		);
		$html = do_shortcode( '[seb_booking_form]' );
		$this->assertStringContainsString( 'data-seb-quantity="child"', $html );
		$this->assertStringContainsString( 'data-seb-field="email"', $html );
		$this->assertStringContainsString( '(8 seats left)', $html );
		$this->assertTrue( wp_script_is( 'seb-booking', 'enqueued' ) );

		$_GET['seb_date'] = wp_date( 'Y-m-d' );
		$this->assertStringContainsString( 'has closed', do_shortcode( '[seb_booking_form]' ) );
	}
}
