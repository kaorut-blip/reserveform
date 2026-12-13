<?php
/**
 * Tests for closing selected sessions of a date on the Closures screen.
 *
 * Calendar used below: 2027-01-09 is a Saturday, 2027-01-11 a Monday (made a public holiday in some tests)
 * and 2027-01-12 a Tuesday.
 *
 * @package Simple_Event_Booking
 */

/**
 * Session closures: listing, saving, the form handler and the screen.
 */
class SEB_Session_Closures_Test extends WP_UnitTestCase {

	/**
	 * Event under test.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Booking number sequence.
	 *
	 * @var int
	 */
	private static $booking_seq = 0;

	/**
	 * Creates an event with sessions at 11:00 and 14:00 on weekends and public holidays.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = $this->create_event( 'Test tour' );
		$this->add_rule( $this->event_id, '6,7,8', array( '11:00', '14:00' ) );
	}

	/**
	 * Clears request state.
	 */
	public function tear_down() {
		global $wpdb;

		$wpdb->suppress_errors( false );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Creates a bookable event.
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

		return $post_id;
	}

	/**
	 * Adds a schedule rule.
	 *
	 * @param int      $event_id Event.
	 * @param string   $weekdays Day codes.
	 * @param string[] $times    Start times.
	 */
	private function add_rule( int $event_id, string $weekdays, array $times ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'rules' ),
			array(
				'event_id'    => $event_id,
				'weekdays'    => $weekdays,
				'start_times' => wp_json_encode( $times ),
			)
		);
	}

	/**
	 * Adds a per-date override of the event under test.
	 *
	 * @param string $date   Date.
	 * @param string $time   Start time.
	 * @param string $status `add` or `stop`.
	 */
	private function add_override( string $date, string $time, string $status ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'overrides' ),
			array(
				'event_id'   => $this->event_id,
				'event_date' => $date,
				'start_time' => $time,
				'status'     => $status,
			)
		);
	}

	/**
	 * Adds a public holiday.
	 *
	 * @param string $date Date.
	 */
	private function add_holiday( string $date ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'holidays' ),
			array(
				'holiday_date' => $date,
				'name'         => 'Test holiday',
			)
		);
	}

	/**
	 * Adds a booking of the event under test with a fictitious customer.
	 *
	 * @param string $date   Date.
	 * @param string $time   Start time.
	 * @param string $status Booking status.
	 */
	private function add_booking( string $date, string $time, string $status = 'pending' ) {
		global $wpdb;

		++self::$booking_seq;
		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => 'TEST-SC-' . self::$booking_seq,
				'event_id'       => $this->event_id,
				'event_date'     => $date,
				'start_time'     => $time,
				'quantities'     => wp_json_encode( array( 'adult' => 2 ) ),
				'total_people'   => 2,
				'counted_people' => 2,
				'name'           => 'Test User',
				'email'          => 'test@example.com',
				'note'           => '',
				'status'         => $status,
				'created_at'     => '2026-12-01 10:00:00',
			)
		);
	}

	/**
	 * Number of "stop" overrides of the event under test on a date.
	 *
	 * @param string $date Date.
	 * @return int
	 */
	private function count_stops( string $date ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE event_id = %d AND event_date = %s AND status = %s',
				SEB_Install::table_name( 'overrides' ),
				$this->event_id,
				$date,
				'stop'
			)
		);
	}

	/**
	 * Start times that customers can see on a date (2026-12-13 is "now", so January 2027 is open).
	 *
	 * @param string $date Date.
	 * @return string[]
	 */
	private function session_times( string $date ): array {
		$now = new DateTimeImmutable( '2026-12-13 10:00:00', wp_timezone() );

		return array_column( SEB_Schedule::get_sessions( $this->event_id, $date, $date, $now )[ $date ] ?? array(), 'time' );
	}

	/**
	 * Lists the day's sessions with their stopped state; later overrides win; unknown times are ignored.
	 */
	public function test_get_session_times() {
		$this->add_holiday( '2027-01-11' );
		$this->add_override( '2027-01-09', '11:00', 'stop' );
		$this->add_override( '2027-01-09', '09:00', 'stop' );
		$this->add_override( '2027-01-10', '16:00', 'add' );
		$this->add_override( '2027-01-10', '16:00', 'stop' );
		$this->add_override( '2027-01-10', '14:00', 'stop' );
		$this->add_override( '2027-01-10', '14:00', 'add' );

		$times = SEB_Schedule::get_session_times( $this->event_id, '2027-01-09', '2027-01-12' );

		$this->assertSame(
			array(
				'11:00' => true,
				'14:00' => false,
			),
			$times['2027-01-09'],
			'A stop for a time with no session is not listed.'
		);
		$this->assertSame(
			array(
				'11:00' => false,
				'14:00' => false,
				'16:00' => true,
			),
			$times['2027-01-10'],
			'An added session can be stopped, and a later "add" reopens a stopped one.'
		);
		$this->assertSame(
			array(
				'11:00' => false,
				'14:00' => false,
			),
			$times['2027-01-11'],
			'The holiday rule applies on a public holiday.'
		);
		$this->assertArrayNotHasKey( '2027-01-12', $times, 'Dates without sessions are left out.' );
		$this->assertSame( array(), SEB_Schedule::get_session_times( $this->event_id, '2027-01-12', '2027-01-09' ) );
	}

	/**
	 * Stopping and reopening a session changes what customers can book; only shown times change.
	 */
	public function test_save_session_stops() {
		$this->assertSame( 1, SEB_Rules::save_session_stops( $this->event_id, '2027-01-09', array( '11:00', '14:00' ), array( '11:00' ) )['changed'] );
		$this->assertSame( array( '14:00' ), $this->session_times( '2027-01-09' ) );
		$this->assertSame( array( '11:00', '14:00' ), $this->session_times( '2027-01-10' ), 'Other dates are not changed.' );

		$this->assertSame( 0, SEB_Rules::save_session_stops( $this->event_id, '2027-01-09', array( '11:00', '14:00' ), array( '11:00' ) )['changed'] );
		$this->assertSame( 1, $this->count_stops( '2027-01-09' ), 'Saving again adds no duplicate.' );

		$this->assertSame( 0, SEB_Rules::save_session_stops( $this->event_id, '2027-01-09', array( '14:00' ), array() )['changed'], 'A time not on the form is kept.' );
		$this->assertSame( array( '14:00' ), $this->session_times( '2027-01-09' ) );

		$this->add_override( '2027-01-09', '11:00', 'stop' );
		$this->assertSame( 1, SEB_Rules::save_session_stops( $this->event_id, '2027-01-09', array( '11:00', '14:00' ), array() )['changed'] );
		$this->assertSame( array( '11:00', '14:00' ), $this->session_times( '2027-01-09' ) );
		$this->assertSame( 0, $this->count_stops( '2027-01-09' ), 'Reopening removes every stop of that time.' );

		$this->assertSame( 0, SEB_Rules::save_session_stops( $this->event_id, '2027-01-09', array( '09:00', '25:00', 'x' ), array( '09:00', '25:00', 'x' ) )['changed'] );
		$this->assertSame( 0, SEB_Rules::save_session_stops( $this->event_id, '2027-02-30', array( '11:00' ), array( '11:00' ) )['changed'] );
		$this->assertSame( 0, $this->count_stops( '2027-01-09' ) );
	}

	/**
	 * Makes writes to the overrides table fail for the given start times.
	 *
	 * @param string[] $times Start times, H:i.
	 */
	private function fail_override_writes( array $times ) {
		global $wpdb;

		$wpdb->suppress_errors( true );
		$table = SEB_Install::table_name( 'overrides' );
		add_filter(
			'query',
			static function ( $query ) use ( $table, $times ) {
				if ( ! preg_match( '/^\s*(INSERT INTO|DELETE FROM)\s+`?' . preg_quote( $table, '/' ) . '`?/i', $query ) ) {
					return $query;
				}
				foreach ( $times as $time ) {
					if ( str_contains( $query, "'" . $time . "'" ) || str_contains( $query, "'" . $time . ":00'" ) ) {
						return 'SELECT seb_no_such_function()';
					}
				}

				return $query;
			}
		);
	}

	/**
	 * A failed database write is reported, not counted, and the session keeps its saved state.
	 */
	public function test_save_session_stops_reports_failed_writes() {
		$this->add_override( '2027-01-09', '14:00', 'stop' );
		$this->fail_override_writes( array( '11:00', '14:00' ) );

		$result = SEB_Rules::save_session_stops( $this->event_id, '2027-01-09', array( '11:00', '14:00' ), array( '11:00' ) );

		$this->assertSame( 0, $result['changed'] );
		$this->assertSame( array( '11:00', '14:00' ), $result['failed'] );
		$this->assertSame(
			array(
				'11:00' => false,
				'14:00' => true,
			),
			SEB_Schedule::get_session_times( $this->event_id, '2027-01-09', '2027-01-09' )['2027-01-09'],
			'Sessions that could not be written are not shown as changed.'
		);
	}

	/**
	 * The form result tells apart saved, unchanged, partly saved and failed.
	 */
	public function test_process_sessions_results() {
		$request = array(
			'target' => (string) $this->event_id,
			'date'   => '2027-01-09',
			'shown'  => array( $this->event_id => array( '11:00', '14:00' ) ),
			'stops'  => array( $this->event_id => array( '11:00' ) ),
		);

		$args = SEB_Closures_Page::process_sessions( $request );
		$this->assertSame( 'sessions_saved', $args['seb_message'] );
		$this->assertSame( 1, $args['seb_count'] );
		$this->assertArrayNotHasKey( 'seb_failed', $args );

		$args = SEB_Closures_Page::process_sessions( $request );
		$this->assertSame( 'sessions_unchanged', $args['seb_message'] );
		$this->assertSame( 0, $args['seb_count'] );

		$this->fail_override_writes( array( '14:00' ) );
		$request['stops'] = array( $this->event_id => array( '14:00' ) );
		$args             = SEB_Closures_Page::process_sessions( $request );
		$this->assertSame( 'sessions_partial', $args['seb_message'], '11:00 was reopened, 14:00 failed.' );
		$this->assertSame( 1, $args['seb_count'] );
		$this->assertSame( $this->event_id . '@14:00', $args['seb_failed'] );

		$request['stops'] = array( $this->event_id => array( '11:00', '14:00' ) );
		$args             = SEB_Closures_Page::process_sessions( $request );
		$this->assertSame( 'sessions_partial', $args['seb_message'] );

		$request['stops'] = array( $this->event_id => array( '11:00', '14:00' ) );
		$args             = SEB_Closures_Page::process_sessions( $request );
		$this->assertSame( 'sessions_failed', $args['seb_message'] );
		$this->assertSame( 0, $args['seb_count'] );
	}

	/**
	 * The failure message names the sessions; for all events it adds the event title.
	 */
	public function test_failed_message() {
		$this->assertSame( array( '11:00', '14:00' ), SEB_Closures_Page::failed_labels( $this->event_id . '@11:00,' . $this->event_id . '@14:00,x,9@25:00', $this->event_id ) );
		$this->assertSame( array( 'Test tour 11:00' ), SEB_Closures_Page::failed_labels( $this->event_id . '@11:00', null ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'month'       => '2027-01',
			'target'      => (string) $this->event_id,
			'day'         => '2027-01-09',
			'seb_message' => 'sessions_failed',
			'seb_date'    => '2027-01-09',
			'seb_failed'  => $this->event_id . '@11:00',
		);

		ob_start();
		SEB_Closures_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'could not be saved: 11:00.', $html );
	}

	/**
	 * A session added by an override can be closed and reopened; the "add" stays.
	 */
	public function test_save_session_stops_on_added_session() {
		$this->add_override( '2027-01-12', '16:00', 'add' );
		$this->assertSame( array( '16:00' ), $this->session_times( '2027-01-12' ) );

		SEB_Rules::save_session_stops( $this->event_id, '2027-01-12', array( '16:00' ), array( '16:00' ) );
		$this->assertSame( array(), $this->session_times( '2027-01-12' ) );

		SEB_Rules::save_session_stops( $this->event_id, '2027-01-12', array( '16:00' ), array() );
		$this->assertSame( array( '16:00' ), $this->session_times( '2027-01-12' ) );
	}

	/**
	 * The form handler saves the target event, or every listed event for "All events".
	 */
	public function test_process_sessions() {
		$args = SEB_Closures_Page::process_sessions(
			array(
				'target' => (string) $this->event_id,
				'date'   => '2027-01-09',
				'shown'  => array( $this->event_id => array( '11:00', '14:00' ) ),
				'stops'  => array( $this->event_id => array( '14:00' ) ),
			)
		);

		$this->assertSame( 'sessions_saved', $args['seb_message'] );
		$this->assertSame( '2027-01-09', $args['day'] );
		$this->assertSame( '2027-01', $args['month'] );
		$this->assertSame( $this->event_id, $args['target'] );
		$this->assertSame( array( '11:00' ), $this->session_times( '2027-01-09' ) );

		$other = $this->create_event( 'Other tour' );
		$this->add_rule( $other, '6,7,8', array( '10:00' ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		SEB_Closures_Page::process_sessions(
			array(
				'target' => 'all',
				'date'   => '2027-01-09',
				'events' => array( (string) $this->event_id, (string) $other, (string) $page, array( 'x' ) ),
				'shown'  => array(
					$this->event_id => array( '11:00', '14:00' ),
					$other          => array( '10:00' ),
					$page           => array( '10:00' ),
				),
				'stops'  => array( $other => array( '10:00' ) ),
			)
		);

		$this->assertSame( array( '11:00', '14:00' ), $this->session_times( '2027-01-09' ) );
		$this->assertSame( array( '10:00' => true ), SEB_Schedule::get_session_times( $other, '2027-01-09', '2027-01-09' )['2027-01-09'] );
	}

	/**
	 * Bad targets and dates are reported and change nothing.
	 */
	public function test_process_sessions_errors() {
		$request = array(
			'target' => '999999',
			'date'   => '2027-01-09',
			'shown'  => array( $this->event_id => array( '11:00' ) ),
			'stops'  => array( $this->event_id => array( '11:00' ) ),
		);
		$this->assertSame( 'error_target', SEB_Closures_Page::process_sessions( $request )['seb_message'] );

		$request['target'] = (string) $this->event_id;
		$request['date']   = '2027-13-01';
		$this->assertSame( 'error_dates', SEB_Closures_Page::process_sessions( $request )['seb_message'] );

		$this->assertSame( 0, $this->count_stops( '2027-01-09' ) );
	}

	/**
	 * The panel lists the sessions with their state and bookings, and both forms.
	 */
	public function test_render_day_panel_for_event() {
		$this->add_override( '2027-01-09', '14:00', 'stop' );
		$this->add_booking( '2027-01-09', '11:00' );
		$this->add_booking( '2027-01-09', '11:00', 'approved' );
		$this->add_booking( '2027-01-09', '11:00', 'cancelled' );

		ob_start();
		SEB_Closures_Page::render_day_panel( SEB_Schedule::parse_date( '2027-01-09' ), $this->event_id, array() );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'id="seb-day-panel"', $html );
		$this->assertStringContainsString( 'name="action" value="seb_toggle_closure"', $html );
		$this->assertStringContainsString( 'Close the whole day', $html );
		$this->assertStringContainsString( 'name="action" value="seb_save_session_closures"', $html );
		$this->assertMatchesRegularExpression( '/value="11:00"\s*>/', $html, '11:00 is open.' );
		$this->assertMatchesRegularExpression( "/value=\"14:00\"\\s+checked='checked'/", $html, '14:00 is closed.' );
		$this->assertStringContainsString( '2 bookings', $html, 'Cancelled bookings are not counted.' );
		$this->assertStringNotContainsString( 'closed all day, so no session', $html );
	}

	/**
	 * On a date closed for all events, an event's panel cannot change the whole day but can change sessions.
	 */
	public function test_render_day_panel_on_all_events_closure() {
		SEB_Closures::add( '2027-01-09', null );

		ob_start();
		SEB_Closures_Page::render_day_panel( SEB_Schedule::parse_date( '2027-01-09' ), $this->event_id, array() );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'This date is closed for all events.', $html );
		$this->assertStringNotContainsString( 'seb_toggle_closure', $html );
		$this->assertStringContainsString( 'closed all day, so no session can be booked now', $html );
		$this->assertStringContainsString( 'seb_save_session_closures', $html );
	}

	/**
	 * "All events" lists every event with sessions on that date; a date without sessions says so.
	 */
	public function test_render_day_panel_for_all_events() {
		$other = $this->create_event( 'Other tour' );
		$this->add_rule( $other, '6,7,8', array( '10:00' ) );
		$quiet = $this->create_event( 'Quiet tour' );
		SEB_Closures::add( '2027-01-09', $other );
		$events = array( get_post( $this->event_id ), get_post( $other ), get_post( $quiet ) );

		ob_start();
		SEB_Closures_Page::render_day_panel( SEB_Schedule::parse_date( '2027-01-09' ), null, $events );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Test tour', $html );
		$this->assertStringContainsString( 'Other tour', $html );
		$this->assertStringNotContainsString( 'Quiet tour', $html, 'Events without sessions on the date are not listed.' );
		$this->assertStringContainsString( '(closed all day)', $html );
		$this->assertStringContainsString( 'name="stops[' . $other . '][]" value="10:00"', $html );
		$this->assertStringContainsString( 'name="events[]" value="' . $this->event_id . '"', $html );

		ob_start();
		SEB_Closures_Page::render_day_panel( SEB_Schedule::parse_date( '2027-01-12' ), null, $events );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'There are no sessions on this date.', $html );
		$this->assertStringNotContainsString( 'seb_save_session_closures', $html );
	}

	/**
	 * The calendar shows closed sessions and marks the open date.
	 */
	public function test_render_calendar_shows_session_closures() {
		$this->add_override( '2027-01-09', '11:00', 'stop' );
		$this->add_override( '2027-01-09', '14:00', 'stop' );
		$month = SEB_Schedule::parse_date( '2027-01-01' );

		ob_start();
		SEB_Closures_Page::render_calendar( $month, $this->event_id, '2027-01-10' );
		$event_view = ob_get_clean();

		$this->assertStringContainsString( '11:00, 14:00 closed', $event_view );
		$this->assertMatchesRegularExpression( '/class="seb-day is-partly-closed">\s*<a href="[^"]*day=2027-01-09/', $event_view );
		$this->assertMatchesRegularExpression( '/class="seb-day is-selected">\s*<a [^>]*data-date="2027-01-10" aria-current="date"/', $event_view );

		ob_start();
		SEB_Closures_Page::render_calendar( $month, null );
		$all_view = ob_get_clean();

		$this->assertStringContainsString( '2 sessions closed', $all_view );
		$this->assertStringNotContainsString( 'aria-current', $all_view );
	}

	/**
	 * The screen opens the panel of the date in the URL and shows the result message.
	 */
	public function test_render_page_with_day() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'month'       => '2027-01',
			'target'      => (string) $this->event_id,
			'day'         => '2027-01-09',
			'seb_message' => 'sessions_saved',
			'seb_date'    => '2027-01-09',
		);

		ob_start();
		SEB_Closures_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Saved the session closures on', $html );
		$this->assertStringContainsString( 'id="seb-day-panel"', $html );
		$this->assertLessThan( strpos( $html, 'class="seb-closures-calendar"' ), strpos( $html, 'id="seb-day-panel"' ), 'The panel is above the calendar.' );

		$_GET['day'] = '2027-02-30';
		ob_start();
		SEB_Closures_Page::render();
		$this->assertStringNotContainsString( 'id="seb-day-panel"', ob_get_clean() );
	}

	/**
	 * Sending the session form needs an administrator and a valid nonce.
	 */
	public function test_sessions_request_permissions() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::SESSIONS_ACTION );

		$this->expectException( WPDieException::class );
		SEB_Closures_Page::verify_request( SEB_Closures_Page::SESSIONS_ACTION );
	}

	/**
	 * After a form, the screen returns to the panel of the date.
	 */
	public function test_redirect_url() {
		$url = SEB_Closures_Page::redirect_url(
			array(
				'target' => 'all',
				'month'  => '2027-01',
				'day'    => '2027-01-09',
			)
		);
		$this->assertStringContainsString( 'page=seb-closures', $url );
		$this->assertStringContainsString( 'day=2027-01-09', $url );
		$this->assertStringEndsWith( '#seb-day-panel', $url );

		$this->assertStringEndsNotWith( '#seb-day-panel', SEB_Closures_Page::redirect_url( array( 'month' => '2027-01' ) ) );
	}
}
