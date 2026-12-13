<?php
/**
 * Tests for SEB_Closures and SEB_Closures_Page.
 *
 * Calendar used below: 2027-01-01 Fri; Tuesdays in January 2027 are 5, 12, 19 and 26.
 *
 * @package Simple_Event_Booking
 */

/**
 * Closures: toggling, bulk changes, permissions and the calendar screen.
 */
class SEB_Closures_Test extends WP_UnitTestCase {

	/**
	 * Event under test.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Creates an event.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = $this->create_event();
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
	 * Creates a bookable event.
	 *
	 * @return int
	 */
	private function create_event(): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Test tour',
			)
		);
		SEB_Event_Type::save_settings(
			$post_id,
			array(
				'capacity'        => 8,
				'deadline_days'   => 3,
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
	 * Adds a public holiday.
	 *
	 * @param string $date Date.
	 * @param string $name Name.
	 */
	private function add_holiday( string $date, string $name = 'Test holiday' ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'holidays' ),
			array(
				'holiday_date' => $date,
				'name'         => $name,
			)
		);
	}

	/**
	 * Closed dates for a target in a range.
	 *
	 * @param int|null $event_id Event, or null for all events.
	 * @param string   $from     First date.
	 * @param string   $to       Last date.
	 * @return string[]
	 */
	private function closed_dates( ?int $event_id, string $from = '2027-01-01', string $to = '2028-12-31' ): array {
		$dates = array();
		foreach ( SEB_Closures::get_closures( $from, $to ) as $row ) {
			$row_event = null === $row['event_id'] ? null : (int) $row['event_id'];
			if ( $row_event === $event_id ) {
				$dates[] = $row['closure_date'];
			}
		}

		return $dates;
	}

	/**
	 * Adding is idempotent and targets are kept apart.
	 */
	public function test_add_exists_remove() {
		$this->assertTrue( SEB_Closures::add( '2027-01-09', null, 'Maintenance' ) );
		$this->assertFalse( SEB_Closures::add( '2027-01-09', null ) );
		$this->assertTrue( SEB_Closures::add( '2027-01-09', $this->event_id ) );

		$this->assertTrue( SEB_Closures::exists( '2027-01-09', null ) );
		$this->assertTrue( SEB_Closures::exists( '2027-01-09', $this->event_id ) );
		$this->assertCount( 2, SEB_Closures::get_closures( '2027-01-09', '2027-01-09' ) );
		$this->assertSame( 'Maintenance', SEB_Closures::get_closures( '2027-01-09', '2027-01-09' )[0]['reason'] );

		$this->assertTrue( SEB_Closures::remove( '2027-01-09', $this->event_id ) );
		$this->assertFalse( SEB_Closures::remove( '2027-01-09', $this->event_id ) );
		$this->assertTrue( SEB_Closures::exists( '2027-01-09', null ) );
	}

	/**
	 * Toggling switches between closed and open.
	 */
	public function test_toggle() {
		$this->assertTrue( SEB_Closures::toggle( '2027-01-09', null ) );
		$this->assertTrue( SEB_Closures::exists( '2027-01-09', null ) );
		$this->assertFalse( SEB_Closures::toggle( '2027-01-09', null ) );
		$this->assertFalse( SEB_Closures::exists( '2027-01-09', null ) );
	}

	/**
	 * A toggled closure closes the sessions of that date.
	 */
	public function test_toggled_closure_closes_sessions() {
		SEB_Rules::save_rules(
			$this->event_id,
			array(
				array(
					'weekdays'    => array( '6', '7' ),
					'start_times' => '11:00',
				),
			)
		);
		$now = new DateTimeImmutable( '2026-12-01 09:00:00', wp_timezone() );

		SEB_Closures::toggle( '2027-01-09', $this->event_id );

		$sessions = SEB_Schedule::get_sessions( $this->event_id, '2027-01-09', '2027-01-10', $now );
		$this->assertSame( 'closed', $sessions['2027-01-09'][0]['status'] );
		$this->assertSame( 'available', $sessions['2027-01-10'][0]['status'] );
	}

	/**
	 * Every Tuesday of a month; repeating adds nothing; removing opens them again.
	 */
	public function test_bulk_weekdays() {
		$this->assertSame( 4, SEB_Closures::bulk( 'add', '2027-01-01', '2027-01-31', array( 2 ), null, 'Regular closing day' ) );
		$this->assertSame( array( '2027-01-05', '2027-01-12', '2027-01-19', '2027-01-26' ), $this->closed_dates( null ) );
		$this->assertSame( 'Regular closing day', SEB_Closures::get_closures( '2027-01-05', '2027-01-05' )[0]['reason'] );

		$this->assertSame( 0, SEB_Closures::bulk( 'add', '2027-01-01', '2027-01-31', array( 2 ), null ) );
		$this->assertCount( 4, SEB_Closures::get_closures( '2027-01-01', '2027-01-31' ) );

		$this->assertSame( 2, SEB_Closures::bulk( 'remove', '2027-01-10', '2027-01-20', array( 2 ), null ) );
		$this->assertSame( array( '2027-01-05', '2027-01-26' ), $this->closed_dates( null ) );
	}

	/**
	 * No days selected means every day in the period (across the new year).
	 */
	public function test_bulk_every_day() {
		$this->assertSame( 6, SEB_Closures::bulk( 'add', '2027-12-29', '2028-01-03', array(), $this->event_id ) );
		$this->assertCount( 6, $this->closed_dates( $this->event_id ) );
		$this->assertSame( array(), $this->closed_dates( null ) );
	}

	/**
	 * "Holiday" closes public holidays; a holiday that is also a selected weekday is counted once.
	 */
	public function test_bulk_holidays() {
		$this->add_holiday( '2027-01-01' );
		$this->add_holiday( '2027-01-11' );
		$this->add_holiday( '2027-01-12' );

		$this->assertSame( 3, SEB_Closures::bulk( 'add', '2027-01-01', '2027-01-31', array( 8 ), null ) );
		$this->assertSame( array( '2027-01-01', '2027-01-11', '2027-01-12' ), $this->closed_dates( null ) );

		$this->assertSame( 6, SEB_Closures::bulk( 'add', '2027-01-01', '2027-01-31', array( 2, 8 ), $this->event_id ) );
		$this->assertSame( array( '2027-01-01', '2027-01-05', '2027-01-11', '2027-01-12', '2027-01-19', '2027-01-26' ), $this->closed_dates( $this->event_id ) );
	}

	/**
	 * Invalid periods are rejected.
	 */
	public function test_bulk_errors() {
		$this->assertSame( 'dates', SEB_Closures::bulk( 'add', '2027-01-31', '2027-01-01', array(), null )->get_error_code() );
		$this->assertSame( 'dates', SEB_Closures::bulk( 'add', '2027-02-30', '2027-03-01', array(), null )->get_error_code() );
		$this->assertSame( 'range', SEB_Closures::bulk( 'add', '2027-01-01', '2028-01-02', array(), null )->get_error_code() );
		$this->assertSame( 'action', SEB_Closures::bulk( 'drop', '2027-01-01', '2027-01-02', array(), null )->get_error_code() );
		$this->assertSame( 366, SEB_Closures::bulk( 'add', '2028-01-01', '2028-12-31', array(), null ) );
	}

	/**
	 * Targets from forms.
	 */
	public function test_parse_target() {
		$post    = self::factory()->post->create();
		$trashed = $this->create_event();
		wp_trash_post( $trashed );

		$this->assertNull( SEB_Closures::parse_target( 'all' ) );
		$this->assertNull( SEB_Closures::parse_target( '' ) );
		$this->assertSame( $this->event_id, SEB_Closures::parse_target( (string) $this->event_id ) );
		$this->assertFalse( SEB_Closures::parse_target( (string) $post ) );
		$this->assertFalse( SEB_Closures::parse_target( (string) $trashed ) );
		$this->assertFalse( SEB_Closures::parse_target( '12abc' ) );
		$this->assertFalse( SEB_Closures::parse_target( array( '1' ) ) );
	}

	/**
	 * A date click toggles the selected target and returns to that month.
	 */
	public function test_process_toggle() {
		$args = SEB_Closures_Page::process_toggle(
			array(
				'date'   => '2027-01-09',
				'target' => (string) $this->event_id,
			)
		);

		$this->assertSame( 'closed', $args['seb_message'] );
		$this->assertSame( '2027-01', $args['month'] );
		$this->assertSame( '2027-01-09', $args['day'], 'The panel of the date stays open.' );
		$this->assertSame( $this->event_id, $args['target'] );
		$this->assertTrue( SEB_Closures::exists( '2027-01-09', $this->event_id ) );

		$args = SEB_Closures_Page::process_toggle(
			array(
				'date'   => '2027-01-09',
				'target' => (string) $this->event_id,
			)
		);
		$this->assertSame( 'opened', $args['seb_message'] );
		$this->assertFalse( SEB_Closures::exists( '2027-01-09', $this->event_id ) );
	}

	/**
	 * A day closed for all events cannot be toggled from an event's view.
	 */
	public function test_process_toggle_respects_all_events_closure() {
		SEB_Closures::add( '2027-01-09', null );

		$args = SEB_Closures_Page::process_toggle(
			array(
				'date'   => '2027-01-09',
				'target' => (string) $this->event_id,
			)
		);

		$this->assertArrayNotHasKey( 'seb_message', $args );
		$this->assertFalse( SEB_Closures::exists( '2027-01-09', $this->event_id ) );
		$this->assertTrue( SEB_Closures::exists( '2027-01-09', null ) );
	}

	/**
	 * Bad dates and targets are reported.
	 */
	public function test_process_toggle_errors() {
		$this->assertSame(
			'error_dates',
			SEB_Closures_Page::process_toggle(
				array(
					'date'   => '2027-13-01',
					'target' => 'all',
				)
			)['seb_message']
		);
		$this->assertSame(
			'error_target',
			SEB_Closures_Page::process_toggle(
				array(
					'date'   => '2027-01-09',
					'target' => '999999',
				)
			)['seb_message']
		);
		$this->assertSame( array(), SEB_Closures::get_closures( '2000-01-01', '2100-01-01' ) );
	}

	/**
	 * The bulk form reports counts and errors.
	 */
	public function test_process_bulk() {
		$args = SEB_Closures_Page::process_bulk(
			array(
				'target'      => 'all',
				'from'        => '2027-01-01',
				'to'          => '2027-01-31',
				'days'        => array( '2', array( 'x' ) ),
				'reason'      => '<b>Closed</b>',
				'bulk_action' => 'add',
				'month'       => '2027-01',
			)
		);

		$this->assertSame( 'bulk_added', $args['seb_message'] );
		$this->assertSame( 4, $args['seb_count'] );
		$this->assertSame( '2027-01', $args['month'] );
		$this->assertSame( 'Closed', SEB_Closures::get_closures( '2027-01-05', '2027-01-05' )[0]['reason'] );

		$args = SEB_Closures_Page::process_bulk(
			array(
				'target'      => 'all',
				'from'        => '2027-01-01',
				'to'          => '2027-01-31',
				'bulk_action' => 'remove',
			)
		);
		$this->assertSame( 'bulk_removed', $args['seb_message'] );
		$this->assertSame( 4, $args['seb_count'] );

		$args = SEB_Closures_Page::process_bulk(
			array(
				'target' => 'all',
				'from'   => '2027-01-01',
				'to'     => '2028-06-01',
			)
		);
		$this->assertSame( 'error_range', $args['seb_message'] );
	}

	/**
	 * Administrators may change closures; booking staff may not; a nonce is required.
	 */
	public function test_verify_request_permissions() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::TOGGLE_ACTION );

		SEB_Closures_Page::verify_request( SEB_Closures_Page::TOGGLE_ACTION );
		$this->assertTrue( true, 'An administrator with a valid nonce passes.' );

		$_REQUEST['_wpnonce'] = 'invalid';
		try {
			SEB_Closures_Page::verify_request( SEB_Closures_Page::TOGGLE_ACTION );
			$this->fail( 'An invalid nonce must stop the request.' );
		} catch ( WPDieException $e ) {
			$this->assertNotEmpty( $e->getMessage() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::TOGGLE_ACTION );

		$this->expectException( WPDieException::class );
		SEB_Closures_Page::verify_request( SEB_Closures_Page::TOGGLE_ACTION );
	}

	/**
	 * The calendar shows closures, holidays and the week layout.
	 */
	public function test_render_calendar() {
		update_option( 'start_of_week', 1 );
		$this->add_holiday( '2027-01-11', 'Coming of Age Day' );
		SEB_Closures::add( '2027-01-09', null );
		SEB_Closures::add( '2027-01-10', $this->event_id );
		$month = SEB_Schedule::parse_date( '2027-01-01' );

		ob_start();
		SEB_Closures_Page::render_calendar( $month, null );
		$all_view = ob_get_clean();

		// January 2027 starts on Friday: 4 empty cells before it when weeks start on Monday.
		$this->assertSame( 4, substr_count( $all_view, 'seb-day is-empty' ) );
		$this->assertSame( 31, substr_count( $all_view, 'data-date="' ) );
		$this->assertMatchesRegularExpression( '/class="seb-day is-closed">\s*<a href="[^"]*day=2027-01-09#seb-day-panel"/', $all_view );
		$this->assertMatchesRegularExpression( '/class="seb-day is-partly-closed">\s*<a href="[^"]*day=2027-01-10#seb-day-panel"/', $all_view );
		$this->assertStringContainsString( '1 event closed', $all_view );
		$this->assertStringContainsString( 'Coming of Age Day', $all_view );
		$this->assertStringContainsString( 'target=all', $all_view );
		$this->assertStringNotContainsString( '<button', $all_view );

		ob_start();
		SEB_Closures_Page::render_calendar( $month, $this->event_id );
		$event_view = ob_get_clean();

		$this->assertMatchesRegularExpression( '/class="seb-day is-closed">\s*<a href="[^"]*day=2027-01-09#seb-day-panel"/', $event_view );
		$this->assertMatchesRegularExpression( '/class="seb-day is-closed">\s*<a href="[^"]*day=2027-01-10#seb-day-panel"/', $event_view );
		$this->assertStringContainsString( 'target=' . $this->event_id, $event_view );
		$this->assertStringContainsString( 'Closed (all events)', $event_view );

		update_option( 'start_of_week', 0 );
		ob_start();
		SEB_Closures_Page::render_calendar( $month, null );
		$sunday_view = ob_get_clean();

		// Sunday start: 5 empty cells before Friday and 6 after Sunday the 31st.
		$this->assertSame( 11, substr_count( $sunday_view, 'seb-day is-empty' ) );
	}

	/**
	 * The screen renders for administrators with the result message, and not for booking staff.
	 */
	public function test_render_page() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'month'       => '2027-01',
			'target'      => (string) $this->event_id,
			'seb_message' => 'bulk_added',
			'seb_count'   => '4',
		);

		ob_start();
		SEB_Closures_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Closed 4 days.', $html );
		$this->assertStringContainsString( 'value="2027-01"', $html );
		$this->assertStringContainsString( 'Test tour', $html );
		$this->assertMatchesRegularExpression( '/<option value="' . $this->event_id . '"\s+selected/', $html );
		$this->assertStringContainsString( 'name="action" value="seb_bulk_closures"', $html );
		// The filter form stays on the screen under "Booking Events".
		$this->assertStringContainsString( 'name="post_type" value="seb_event"', $html );
		$this->assertMatchesRegularExpression( '/edit\.php\?post_type=seb_event&#038;page=seb-closures/', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		ob_start();
		SEB_Closures_Page::render();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Yesterday, today and tomorrow in the site's time zone.
	 *
	 * @return string[] Dates, Y-m-d.
	 */
	private function days_around_today(): array {
		$today = new DateTimeImmutable( 'now', wp_timezone() );

		return array(
			$today->modify( '-1 day' )->format( 'Y-m-d' ),
			$today->format( 'Y-m-d' ),
			$today->modify( '+1 day' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Closes yesterday, today and tomorrow for all events, the event under test and another event.
	 *
	 * @return int The other event.
	 */
	private function add_closures_around_today(): int {
		$other = $this->create_event();
		foreach ( $this->days_around_today() as $date ) {
			SEB_Closures::add( $date, null );
			SEB_Closures::add( $date, $this->event_id );
			SEB_Closures::add( $date, $other );
		}

		return $other;
	}

	/**
	 * Only closures of exactly this target from today on are counted and removed.
	 */
	public function test_count_and_remove_from() {
		$days      = $this->days_around_today();
		$yesterday = $days[0];
		$today     = $days[1];
		$tomorrow  = $days[2];
		$other     = $this->add_closures_around_today();

		$this->assertSame( 2, SEB_Closures::count_from( $today, null ) );
		$this->assertSame( 2, SEB_Closures::count_from( $today, $this->event_id ) );
		$this->assertSame( 3, SEB_Closures::count_from( $yesterday, $other ) );

		$this->assertSame( 2, SEB_Closures::remove_from( $today, null ) );
		$this->assertSame( array( $yesterday ), $this->closed_dates( null, '2000-01-01', '2100-12-31' ) );
		$this->assertSame( array( $yesterday, $today, $tomorrow ), $this->closed_dates( $this->event_id, '2000-01-01', '2100-12-31' ) );
		$this->assertSame( 0, SEB_Closures::count_from( $today, null ) );
		$this->assertSame( 0, SEB_Closures::remove_from( $today, null ) );

		$this->assertSame( 2, SEB_Closures::remove_from( $today, $this->event_id ) );
		$this->assertSame( array( $yesterday ), $this->closed_dates( $this->event_id, '2000-01-01', '2100-12-31' ) );
		$this->assertSame( array( $yesterday, $today, $tomorrow ), $this->closed_dates( $other, '2000-01-01', '2100-12-31' ) );
	}

	/**
	 * Removing all upcoming closures keeps the public holiday list.
	 */
	public function test_remove_from_keeps_holidays() {
		$today = $this->days_around_today()[1];
		$this->add_holiday( $today );
		SEB_Closures::bulk( 'add', $today, $today, array( 8 ), null );

		$this->assertSame( 1, SEB_Closures::remove_from( $today, null ) );
		$this->assertSame( array( $today => 'Test holiday' ), SEB_Closures::get_holiday_names( $today, $today ) );
	}

	/**
	 * The form removes the upcoming closures of the posted target and reports the count.
	 */
	public function test_process_clear() {
		$yesterday = $this->days_around_today()[0];
		$other     = $this->add_closures_around_today();

		$args = SEB_Closures_Page::process_clear(
			array(
				'target' => 'all',
				'month'  => '2027-01',
			)
		);
		$this->assertSame( 'cleared', $args['seb_message'] );
		$this->assertSame( 2, $args['seb_count'] );
		$this->assertSame( 'all', $args['target'] );
		$this->assertSame( '2027-01', $args['month'] );
		$this->assertSame( array( $yesterday ), $this->closed_dates( null, '2000-01-01', '2100-12-31' ) );
		$this->assertCount( 3, $this->closed_dates( $this->event_id, '2000-01-01', '2100-12-31' ) );

		$args = SEB_Closures_Page::process_clear( array( 'target' => (string) $this->event_id ) );
		$this->assertSame( 'cleared', $args['seb_message'] );
		$this->assertSame( 2, $args['seb_count'] );
		$this->assertSame( $this->event_id, $args['target'] );
		$this->assertSame( array( $yesterday ), $this->closed_dates( $this->event_id, '2000-01-01', '2100-12-31' ) );
		$this->assertCount( 3, $this->closed_dates( $other, '2000-01-01', '2100-12-31' ) );

		$args = SEB_Closures_Page::process_clear( array( 'target' => (string) $this->event_id ) );
		$this->assertSame( 0, $args['seb_count'] );

		$args = SEB_Closures_Page::process_clear( array( 'target' => '999999' ) );
		$this->assertSame( 'error_target', $args['seb_message'] );
		$this->assertArrayNotHasKey( 'seb_count', $args );
		$this->assertCount( 3, $this->closed_dates( $other, '2000-01-01', '2100-12-31' ) );
	}

	/**
	 * Booking staff and requests without the right nonce cannot remove closures.
	 */
	public function test_handle_clear_requires_permission_and_nonce() {
		$this->add_closures_around_today();
		$form = array(
			'action' => SEB_Closures_Page::CLEAR_ACTION,
			'target' => 'all',
		);

		$_POST    = $form;
		$_REQUEST = $form;

		// A nonce for another action of the screen is not enough.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::TOGGLE_ACTION );
		try {
			SEB_Closures_Page::handle_clear();
			$this->fail( 'A nonce for another action must stop the request.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 3, SEB_Closures::count_from( '2000-01-01', null ) );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::CLEAR_ACTION );
		try {
			SEB_Closures_Page::handle_clear();
			$this->fail( 'Booking staff must not remove closures.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 3, SEB_Closures::count_from( '2000-01-01', null ) );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Closures_Page::CLEAR_ACTION );
		SEB_Closures_Page::verify_request( SEB_Closures_Page::CLEAR_ACTION );
		$this->assertTrue( true, 'An administrator with a valid nonce passes.' );
	}

	/**
	 * The clear form shows the target, the count and the confirmation, or that nothing is left.
	 */
	public function test_render_clear_form() {
		$this->add_closures_around_today();
		$month = SEB_Schedule::parse_date( '2027-01-01' );

		ob_start();
		SEB_Closures_Page::render_clear_form( null, $month );
		$all_view = ob_get_clean();

		$this->assertStringContainsString( 'Target: All events', $all_view );
		$this->assertStringContainsString( 'Remove all 2 upcoming closures', $all_view );
		$this->assertStringContainsString( 'data-seb-confirm="Remove 2 closures. Are you sure?"', $all_view );
		$this->assertStringContainsString( 'name="action" value="seb_clear_closures"', $all_view );
		$this->assertStringContainsString( 'name="target" value="all"', $all_view );
		$this->assertStringContainsString( 'name="month" value="2027-01"', $all_view );
		$this->assertStringContainsString( 'name="_wpnonce"', $all_view );

		ob_start();
		SEB_Closures_Page::render_clear_form( $this->event_id, $month );
		$event_view = ob_get_clean();

		$this->assertStringContainsString( 'Target: Test tour', $event_view );
		$this->assertStringContainsString( 'name="target" value="' . $this->event_id . '"', $event_view );

		SEB_Closures::remove_from( '2000-01-01', null );
		ob_start();
		SEB_Closures_Page::render_clear_form( null, $month );
		$empty_view = ob_get_clean();

		$this->assertStringContainsString( 'There are no closures from today on.', $empty_view );
		$this->assertStringNotContainsString( 'seb_clear_closures', $empty_view );
	}

	/**
	 * The screen reports how many closures were removed.
	 */
	public function test_render_page_cleared_message() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'seb_message' => 'cleared',
			'seb_count'   => '3',
		);

		ob_start();
		SEB_Closures_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Removed 3 closures.', $html );
		$this->assertStringContainsString( 'Remove all upcoming closures', $html );
	}

	/**
	 * Invalid months fall back to the current month.
	 */
	public function test_parse_month() {
		$this->assertSame( '2027-02-01', SEB_Closures_Page::parse_month( '2027-02' )->format( 'Y-m-d' ) );
		$this->assertSame( wp_date( 'Y-m-01' ), SEB_Closures_Page::parse_month( '2027-13' )->format( 'Y-m-d' ) );
		$this->assertSame( wp_date( 'Y-m-01' ), SEB_Closures_Page::parse_month( 'x' )->format( 'Y-m-d' ) );
	}
}
