<?php
/**
 * Tests for the booking window (bookings only up to N months ahead).
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Booking_Window, the "outside" session status, the booking calendar and the closures screen form.
 */
class SEB_Booking_Window_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Creates the event.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = $this->create_event( 'Test tour' );
	}

	/**
	 * Clears request state.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Creates a bookable event with a daily 11:00 session.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function create_event( string $title ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		SEB_Event_Type::save_settings(
			$post_id,
			array(
				'capacity'        => 8,
				'deadline_days'   => 0,
				'max_per_booking' => 8,
				'categories'      => array(
					array(
						'key'    => 'adult',
						'label'  => 'Adult',
						'price'  => 2000,
						'counts' => true,
					),
				),
			)
		);
		SEB_Rules::save_rules(
			$post_id,
			array(
				array(
					'weekdays'    => array( '1', '2', '3', '4', '5', '6', '7', '8' ),
					'start_times' => '11:00',
				),
			)
		);

		return $post_id;
	}

	/**
	 * A time in the site time zone.
	 *
	 * @param string $time Date and time.
	 * @return DateTimeImmutable
	 */
	private function site_time( string $time ): DateTimeImmutable {
		return new DateTimeImmutable( $time, wp_timezone() );
	}

	/**
	 * Booking input for the event under test.
	 *
	 * @param string $date Session date.
	 * @return array<string, mixed>
	 */
	private function input( string $date ): array {
		return array(
			'event'      => $this->event_id,
			'date'       => $date,
			'time'       => '11:00',
			'quantities' => array( 'adult' => 2 ),
			'fields'     => array(
				'name'      => 'Test User',
				'name_kana' => 'Test Kana',
				'email'     => 'customer@example.com',
				'phone'     => '090-0000-1111',
				'note'      => '',
				'agree'     => '1',
			),
		);
	}

	/**
	 * Statuses of the sessions by date.
	 *
	 * @param string            $from First date.
	 * @param string            $to   Last date.
	 * @param DateTimeImmutable $now  Current time.
	 * @return array<string, string>
	 */
	private function statuses( string $from, string $to, DateTimeImmutable $now ): array {
		$statuses = array();
		foreach ( SEB_Schedule::get_sessions( $this->event_id, $from, $to, $now ) as $date => $sessions ) {
			$statuses[ $date ] = $sessions[0]['status'];
		}

		return $statuses;
	}

	/**
	 * The last date is the same day N months later, or the end of a shorter month.
	 */
	public function test_last_date() {
		$this->assertNull( SEB_Booking_Window::last_date( 0, $this->site_time( '2026-12-11 09:00' ) ) );
		$this->assertSame( '2027-03-11', SEB_Booking_Window::last_date( 3, $this->site_time( '2026-12-11 09:00' ) ) );
		$this->assertSame( '2027-02-28', SEB_Booking_Window::last_date( 3, $this->site_time( '2026-11-30 09:00' ) ) );
		$this->assertSame( '2028-02-29', SEB_Booking_Window::last_date( 3, $this->site_time( '2027-11-30 09:00' ) ) );
		$this->assertSame( '2027-01-31', SEB_Booking_Window::last_date( 1, $this->site_time( '2026-12-31 00:00' ) ) );
		$this->assertSame( '2027-12-11', SEB_Booking_Window::last_date( 12, $this->site_time( '2026-12-11 23:59' ) ) );
		$this->assertSame( '2027-12-11', SEB_Booking_Window::last_date( 20, $this->site_time( '2026-12-11 09:00' ) ), 'At most 12 months.' );
		// The date of the site time zone counts, not UTC.
		$this->assertSame( '2027-03-11', SEB_Booking_Window::last_date( 3, new DateTimeImmutable( '2026-12-10 16:00', new DateTimeZone( 'UTC' ) ) ) );
	}

	/**
	 * An event uses the window of all events unless it has its own, which may be "no limit".
	 */
	public function test_settings() {
		$this->assertSame( 0, SEB_Booking_Window::get_global() );
		$this->assertNull( SEB_Booking_Window::get_event( $this->event_id ) );
		$this->assertSame( 0, SEB_Booking_Window::months_for( $this->event_id ) );

		SEB_Booking_Window::save( null, 3 );
		$this->assertSame( 3, SEB_Booking_Window::get_global() );
		$this->assertSame( 3, SEB_Booking_Window::months_for( $this->event_id ) );

		SEB_Booking_Window::save( $this->event_id, 0 );
		$this->assertSame( 0, SEB_Booking_Window::get_event( $this->event_id ) );
		$this->assertSame( 0, SEB_Booking_Window::months_for( $this->event_id ) );

		SEB_Booking_Window::save( $this->event_id, 1 );
		$this->assertSame( 1, SEB_Booking_Window::months_for( $this->event_id ) );

		SEB_Booking_Window::save( $this->event_id, null );
		$this->assertNull( SEB_Booking_Window::get_event( $this->event_id ) );
		$this->assertSame( 3, SEB_Booking_Window::months_for( $this->event_id ) );

		$this->assertSame( 3, SEB_Booking_Window::parse_months( '3' ) );
		$this->assertSame( 12, SEB_Booking_Window::parse_months( '12' ) );
		$this->assertSame( 2, SEB_Booking_Window::parse_months( ' 2 ' ) );
		$this->assertNull( SEB_Booking_Window::parse_months( '0' ) );
		$this->assertNull( SEB_Booking_Window::parse_months( '13' ) );
		$this->assertNull( SEB_Booking_Window::parse_months( '1.5' ) );
		$this->assertNull( SEB_Booking_Window::parse_months( array( '3' ) ) );
	}

	/**
	 * Sessions after the last date are "outside"; a closed day stays "closed".
	 */
	public function test_sessions_after_the_period() {
		$now = $this->site_time( '2027-01-05 10:00' );
		SEB_Booking_Window::save( null, 1 );
		SEB_Closures::add( '2027-02-07', null );

		$this->assertSame(
			array(
				'2027-02-04' => SEB_Schedule::STATUS_AVAILABLE,
				'2027-02-05' => SEB_Schedule::STATUS_AVAILABLE,
				'2027-02-06' => SEB_Schedule::STATUS_OUTSIDE,
				'2027-02-07' => SEB_Schedule::STATUS_CLOSED,
			),
			$this->statuses( '2027-02-04', '2027-02-07', $now )
		);

		// The next day, one more day opens.
		$this->assertSame( SEB_Schedule::STATUS_AVAILABLE, $this->statuses( '2027-02-06', '2027-02-06', $this->site_time( '2027-01-06 00:00' ) )['2027-02-06'] );

		// The event's own "no limit" wins over the window of all events.
		SEB_Booking_Window::save( $this->event_id, 0 );
		$this->assertSame( SEB_Schedule::STATUS_AVAILABLE, $this->statuses( '2027-02-06', '2027-02-06', $now )['2027-02-06'] );
	}

	/**
	 * Customers cannot book after the period; staff get a warning.
	 */
	public function test_booking_after_the_period() {
		$now = $this->site_time( '2027-01-05 10:00' );
		SEB_Booking_Window::save( null, 1 );

		$this->assertIsArray( SEB_Booking::check( $this->input( '2027-02-05' ), $now ) );

		$result = SEB_Booking::check( $this->input( '2027-02-06' ), $now );
		$this->assertWPError( $result );
		$this->assertSame( 'This session is not open for booking yet. Please choose another date or time.', $result->get_error_message() );

		$session = SEB_Schedule::get_session( $this->event_id, '2027-02-06', '11:00', $now );
		$this->assertStringContainsString( 'after the booking period', SEB_Booking::manual_warning( $session, 2 ) );
		$this->assertSame( '', SEB_Booking::manual_warning( SEB_Schedule::get_session( $this->event_id, '2027-02-05', '11:00', $now ), 2 ) );
		$this->assertArrayHasKey( SEB_Schedule::STATUS_OUTSIDE, SEB_Calendar_Page::status_labels() );
	}

	/**
	 * The booking calendar leaves out sessions after the period and stops at its month.
	 */
	public function test_booking_calendar() {
		$now = $this->site_time( '2027-01-05 10:00' );
		SEB_Booking_Window::save( null, 1 );

		$february = SEB_Rest::build_month( array( $this->event_id ), SEB_Schedule::parse_date( '2027-02-01' ), $now );
		$sessions = array_column( $february['days'], 'sessions', 'date' );
		$this->assertCount( 1, $sessions['2027-02-05'] );
		$this->assertSame( array(), $sessions['2027-02-06'] );
		$this->assertNull( $february['next'] );

		// A closed day after the period is not shown either; the last day of the period is, even closed.
		SEB_Closures::add( '2027-02-07', null );
		SEB_Closures::add( '2027-02-05', null );
		$sessions = array_column( SEB_Rest::build_month( array( $this->event_id ), SEB_Schedule::parse_date( '2027-02-01' ), $now )['days'], 'sessions', 'date' );
		$this->assertSame( array(), $sessions['2027-02-07'] );
		$this->assertSame( array( 'closed' ), array_column( $sessions['2027-02-05'], 'status' ) );
		$this->assertSame( array( 'available' ), array_column( $sessions['2027-02-04'], 'status' ) );

		// Each event keeps its own period.
		$longer = $this->create_event( 'Longer tour' );
		SEB_Booking_Window::save( $longer, 2 );
		$sessions = array_column( SEB_Rest::build_month( array( $this->event_id, $longer ), SEB_Schedule::parse_date( '2027-02-01' ), $now )['days'], 'sessions', 'date' );
		$this->assertSame( array( $longer ), array_column( $sessions['2027-02-07'], 'event' ) );
		$this->assertSame( array( $longer ), array_column( $sessions['2027-02-06'], 'event' ) );

		$january = SEB_Rest::build_month( array( $this->event_id ), SEB_Schedule::parse_date( '2027-01-01' ), $now );
		$this->assertSame( '2027-02', $january['next'] );
		$this->assertSame( '2027-02-01', SEB_Rest::last_month( array( $this->event_id ), $now )->format( 'Y-m-d' ) );

		// The latest last date of the events counts; an event without a limit allows 12 months.
		$other = $this->create_event( 'Other tour' );
		SEB_Booking_Window::save( $other, 3 );
		$this->assertSame( '2027-04-01', SEB_Rest::last_month( array( $this->event_id, $other ), $now )->format( 'Y-m-d' ) );
		SEB_Booking_Window::save( $other, 0 );
		$this->assertSame( '2028-01-01', SEB_Rest::last_month( array( $this->event_id, $other ), $now )->format( 'Y-m-d' ) );
		$this->assertSame( '2028-01-01', SEB_Rest::last_month( array(), $now )->format( 'Y-m-d' ) );
	}

	/**
	 * The REST endpoint refuses months after the period.
	 */
	public function test_availability_endpoint() {
		SEB_Booking_Window::save( null, 1 );
		$now = new DateTimeImmutable( 'now', wp_timezone() );

		$request = new WP_REST_Request( 'GET', '/' . SEB_Rest::API_NAMESPACE . '/availability' );
		$request->set_query_params(
			array(
				'events' => (string) $this->event_id,
				'month'  => $now->modify( 'first day of this month' )->modify( '+3 months' )->format( 'Y-m' ),
			)
		);
		$this->assertSame( 400, rest_do_request( $request )->get_status() );

		$request->set_query_params(
			array(
				'events' => (string) $this->event_id,
				'month'  => $now->format( 'Y-m' ),
			)
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * The form on the closures screen saves the window of the target.
	 */
	public function test_process_window() {
		$args = SEB_Closures_Page::process_window(
			array(
				'target'        => 'all',
				'window_mode'   => 'months',
				'window_months' => '4',
				'month'         => '2027-01',
			)
		);
		$this->assertSame( 'window_saved', $args['seb_message'] );
		$this->assertSame( 'all', $args['target'] );
		$this->assertSame( '2027-01', $args['month'] );
		$this->assertSame( 4, SEB_Booking_Window::get_global() );

		$errors = array(
			array(
				'target'        => 'all',
				'window_mode'   => 'months',
				'window_months' => '13',
			),
			array(
				'target'      => 'all',
				'window_mode' => 'inherit',
			),
			array(
				'target'      => 'all',
				'window_mode' => 'other',
			),
		);
		foreach ( $errors as $request ) {
			$this->assertSame( 'error_months', SEB_Closures_Page::process_window( $request )['seb_message'] );
		}
		$this->assertSame( 4, SEB_Booking_Window::get_global() );

		$target = (string) $this->event_id;
		SEB_Closures_Page::process_window(
			array(
				'target'      => $target,
				'window_mode' => 'none',
			)
		);
		$this->assertSame( 0, SEB_Booking_Window::get_event( $this->event_id ) );

		SEB_Closures_Page::process_window(
			array(
				'target'        => $target,
				'window_mode'   => 'months',
				'window_months' => '2',
			)
		);
		$this->assertSame( 2, SEB_Booking_Window::get_event( $this->event_id ) );

		SEB_Closures_Page::process_window(
			array(
				'target'      => $target,
				'window_mode' => 'inherit',
			)
		);
		$this->assertNull( SEB_Booking_Window::get_event( $this->event_id ) );

		$this->assertSame(
			'error_target',
			SEB_Closures_Page::process_window(
				array(
					'target'      => '999999',
					'window_mode' => 'none',
				)
			)['seb_message']
		);
	}

	/**
	 * Booking staff and requests without the right nonce cannot save the window.
	 */
	public function test_handle_window_requires_permission_and_nonce() {
		$form = array(
			'action'        => SEB_Closures_Page::WINDOW_ACTION,
			'target'        => 'all',
			'window_mode'   => 'months',
			'window_months' => '2',
		);

		$_POST    = $form;
		$_REQUEST = $form;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::BULK_ACTION );
		try {
			SEB_Closures_Page::handle_window();
			$this->fail( 'A nonce for another action must stop the request.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 0, SEB_Booking_Window::get_global() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::WINDOW_ACTION );
		try {
			SEB_Closures_Page::handle_window();
			$this->fail( 'Booking staff must not change the booking period.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 0, SEB_Booking_Window::get_global() );
		}
	}

	/**
	 * The form shows the current setting and the last date that can be booked.
	 */
	public function test_render_window_form() {
		SEB_Booking_Window::save( null, 3 );
		$month     = SEB_Schedule::parse_date( '2027-01-01' );
		$last_date = SEB_Booking_Window::last_date( 3, new DateTimeImmutable( 'now', wp_timezone() ) );
		$label     = wp_date( get_option( 'date_format' ), SEB_Schedule::parse_date( $last_date )->getTimestamp() );

		ob_start();
		SEB_Closures_Page::render_window_form( null, $month );
		$all_view = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'value="inherit"', $all_view );
		$this->assertMatchesRegularExpression( "/value=\"months\"\\s+checked='checked'/", $all_view );
		$this->assertStringContainsString( 'name="window_months" min="1" max="12"', $all_view );
		$this->assertStringContainsString( 'value="3"', $all_view );
		$this->assertStringContainsString( 'Last date that can be booked now: ' . $label, $all_view );
		$this->assertStringContainsString( 'name="action" value="seb_save_booking_window"', $all_view );
		$this->assertStringContainsString( 'name="_wpnonce"', $all_view );

		ob_start();
		SEB_Closures_Page::render_window_form( $this->event_id, $month );
		$event_view = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( "/value=\"inherit\"\\s+checked='checked'/", $event_view );
		$this->assertStringContainsString( 'now: up to 3 months from today', $event_view );
		$this->assertStringContainsString( 'Last date that can be booked now: ' . $label, $event_view );

		SEB_Booking_Window::save( $this->event_id, 0 );
		ob_start();
		SEB_Closures_Page::render_window_form( $this->event_id, $month );
		$no_limit = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( "/value=\"none\"\\s+checked='checked'/", $no_limit );
		$this->assertStringContainsString( 'Last date that can be booked now: no limit', $no_limit );
	}
}
