<?php
/**
 * Tests for SEB_Schedule (availability calculation).
 *
 * Calendar used below: 2027-01-08 Fri, 01-09 Sat, 01-10 Sun, 01-11 Mon, 01-12 Tue.
 *
 * @package Simple_Event_Booking
 */

/**
 * Rules, overrides, holidays, closures, deadline and remaining seats.
 */
class SEB_Schedule_Test extends WP_UnitTestCase {

	/**
	 * Event under test.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Booking number counter.
	 *
	 * @var int
	 */
	private static $booking_seq = 0;

	/**
	 * Creates a configured event in the Asia/Tokyo time zone.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = $this->create_event();
	}

	/**
	 * Creates an event with capacity 8, deadline 3 days, max 8 per booking.
	 *
	 * @param array<string, mixed> $settings Settings to override.
	 * @param string               $status   Post status.
	 * @return int
	 */
	private function create_event( array $settings = array(), string $status = 'publish' ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => $status,
			)
		);

		SEB_Event_Type::save_settings(
			$post_id,
			array_merge(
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
						array(
							'key'    => 'child',
							'label'  => 'Child',
							'price'  => 0,
							'counts' => false,
						),
					),
				),
				$settings
			)
		);

		return $post_id;
	}

	/**
	 * Adds a schedule rule.
	 *
	 * @param string      $weekdays Day codes, e.g. "1,2,3,4,5".
	 * @param string[]    $times    Start times.
	 * @param string|null $start    Start date.
	 * @param string|null $end      End date.
	 * @param int|null    $capacity Capacity.
	 * @param int|null    $event_id Event (defaults to the test event).
	 * @return int Rule ID.
	 */
	private function add_rule( string $weekdays, array $times, ?string $start = null, ?string $end = null, ?int $capacity = null, ?int $event_id = null ): int {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'rules' ),
			array(
				'event_id'    => $event_id ?? $this->event_id,
				'start_date'  => $start,
				'end_date'    => $end,
				'weekdays'    => $weekdays,
				'start_times' => wp_json_encode( $times ),
				'capacity'    => $capacity,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Adds the usual rules: weekdays 11:00, weekends and holidays 11:00 and 14:00.
	 */
	private function add_standard_rules() {
		$this->add_rule( '1,2,3,4,5', array( '11:00' ) );
		$this->add_rule( '6,7,8', array( '11:00', '14:00' ) );
	}

	/**
	 * Adds an override.
	 *
	 * @param string   $date     Date.
	 * @param string   $time     Start time.
	 * @param string   $status   add or stop.
	 * @param int|null $capacity Capacity.
	 */
	private function add_override( string $date, string $time, string $status, ?int $capacity = null ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'overrides' ),
			array(
				'event_id'   => $this->event_id,
				'event_date' => $date,
				'start_time' => $time,
				'capacity'   => $capacity,
				'status'     => $status,
			)
		);
	}

	/**
	 * Adds a closure.
	 *
	 * @param string   $date     Date.
	 * @param int|null $event_id Event, or null for all events.
	 */
	private function add_closure( string $date, ?int $event_id = null ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'closures' ),
			array(
				'closure_date' => $date,
				'event_id'     => $event_id,
				'reason'       => 'Test',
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
	 * Adds a booking with fictional customer data.
	 *
	 * @param string $date    Date.
	 * @param string $time    Start time.
	 * @param int    $counted People counted toward capacity.
	 * @param int    $total   All people.
	 * @param string $status  Booking state.
	 */
	private function add_booking( string $date, string $time, int $counted, int $total, string $status = 'pending' ) {
		global $wpdb;

		++self::$booking_seq;
		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => 'TEST-' . self::$booking_seq,
				'event_id'       => $this->event_id,
				'event_date'     => $date,
				'start_time'     => $time,
				'quantities'     => wp_json_encode(
					array(
						'adult' => $counted,
						'child' => $total - $counted,
					)
				),
				'total_people'   => $total,
				'counted_people' => $counted,
				'name'           => 'Test User',
				'email'          => 'test@example.com',
				'note'           => '',
				'status'         => $status,
				'created_at'     => '2026-12-01 10:00:00',
			)
		);
	}

	/**
	 * A time in the site time zone.
	 *
	 * @param string $time Y-m-d H:i:s.
	 * @return DateTimeImmutable
	 */
	private function local_time( string $time ): DateTimeImmutable {
		return new DateTimeImmutable( $time, wp_timezone() );
	}

	/**
	 * Sessions of the test event on one date, well before any deadline.
	 *
	 * @param string                 $date Date.
	 * @param DateTimeImmutable|null $now  Current time.
	 * @return array<int, array<string, mixed>>
	 */
	private function sessions( string $date, ?DateTimeImmutable $now = null ): array {
		$all = SEB_Schedule::get_sessions( $this->event_id, $date, $date, $now ?? $this->local_time( '2026-12-01 09:00:00' ) );

		return $all[ $date ] ?? array();
	}

	/**
	 * Start times of the test event on one date.
	 *
	 * @param string $date Date.
	 * @return string[]
	 */
	private function times( string $date ): array {
		return wp_list_pluck( $this->sessions( $date ), 'time' );
	}

	/**
	 * Session states keyed by time.
	 *
	 * @param string                 $date Date.
	 * @param DateTimeImmutable|null $now  Current time.
	 * @return array<string, string>
	 */
	private function statuses( string $date, ?DateTimeImmutable $now = null ): array {
		return wp_list_pluck( $this->sessions( $date, $now ), 'status', 'time' );
	}

	/**
	 * Weekdays get 11:00, weekends 11:00 and 14:00.
	 */
	public function test_weekday_and_weekend_rules() {
		$this->add_standard_rules();

		$this->assertSame( array( '11:00' ), $this->times( '2027-01-08' ) );
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-01-09' ) );

		$session = $this->sessions( '2027-01-08' )[0];
		$this->assertSame( $this->event_id, $session['event_id'] );
		$this->assertSame( 8, $session['capacity'] );
		$this->assertSame( 0, $session['booked'] );
		$this->assertSame( 8, $session['remaining'] );
		$this->assertSame( SEB_Schedule::STATUS_AVAILABLE, $session['status'] );
	}

	/**
	 * A weekday holiday follows the holiday rule, not the weekday rule.
	 */
	public function test_weekday_holiday_uses_holiday_rule() {
		$this->add_standard_rules();
		$this->add_holiday( '2027-01-11' );

		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-01-11' ) );
		$this->assertSame( array( '11:00' ), $this->times( '2027-01-12' ) );
	}

	/**
	 * Without a rule for holidays, holidays have no sessions.
	 */
	public function test_holiday_without_holiday_rule_has_no_sessions() {
		$this->add_rule( '1,2,3,4,5', array( '11:00' ) );

		$this->assertSame( array( '11:00' ), $this->times( '2027-01-11' ) );

		$this->add_holiday( '2027-01-11' );
		$this->assertSame( array(), $this->times( '2027-01-11' ) );
	}

	/**
	 * A Saturday holiday counts as a holiday.
	 */
	public function test_saturday_holiday_counts_as_holiday() {
		$this->add_rule( '6', array( '10:00' ) );
		$this->add_rule( '8', array( '13:00' ) );
		$this->add_holiday( '2027-01-09' );

		$this->assertSame( array( '13:00' ), $this->times( '2027-01-09' ) );
	}

	/**
	 * Rule capacity is used, otherwise the event's standard capacity.
	 */
	public function test_rule_capacity_falls_back_to_event_capacity() {
		$this->add_rule( '1,2,3,4,5', array( '11:00' ), null, null, 6 );
		$this->add_rule( '6,7', array( '11:00' ) );

		$this->assertSame( 6, $this->sessions( '2027-01-08' )[0]['capacity'] );
		$this->assertSame( 8, $this->sessions( '2027-01-09' )[0]['capacity'] );
	}

	/**
	 * When rules overlap, the one with the shortest period wins (times and capacity).
	 */
	public function test_shorter_rule_wins() {
		$this->add_rule( '1,2,3,4,5', array( '11:00' ) );
		$this->add_rule( '1,2,3,4,5', array( '11:00', '14:00' ), '2027-07-01', '2027-08-31', 6 );

		// 2027-06-30 Wed: only the year-round rule applies.
		$this->assertSame( array( '11:00' ), $this->times( '2027-06-30' ) );
		$this->assertSame( 8, $this->sessions( '2027-06-30' )[0]['capacity'] );

		// 2027-07-01 Thu: the summer rule replaces it.
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-07-01' ) );
		$this->assertSame( 6, $this->sessions( '2027-07-01' )[0]['capacity'] );

		// 2027-08-31 Tue is the last day of the summer rule; 2027-09-01 Wed is not.
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-08-31' ) );
		$this->assertSame( array( '11:00' ), $this->times( '2027-09-01' ) );
	}

	/**
	 * A shorter rule for other weekdays does not hide the longer rule.
	 */
	public function test_shorter_rule_only_applies_to_its_weekdays() {
		$this->add_rule( '1,2,3,4,5,6,7', array( '11:00' ) );
		$this->add_rule( '6,7', array( '11:00', '14:00' ), '2027-07-01', '2027-08-31' );

		$this->assertSame( array( '11:00' ), $this->times( '2027-07-01' ) );
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-07-03' ) );
	}

	/**
	 * Open-ended rules tie as "longest": the later start date wins, then the newer rule.
	 */
	public function test_rule_tie_breaks() {
		$this->add_rule( '1', array( '11:00' ) );
		$this->add_rule( '1', array( '10:00' ), '2027-04-01' );

		// 2027-05-03 Mon.
		$this->assertSame( array( '10:00' ), $this->times( '2027-05-03' ) );

		$rules = array(
			array(
				'id'          => 1,
				'start_date'  => '2027-01-01',
				'end_date'    => '2027-01-31',
				'weekdays'    => '1',
				'start_times' => '["11:00"]',
			),
			array(
				'id'          => 2,
				'start_date'  => '2027-01-01',
				'end_date'    => '2027-01-31',
				'weekdays'    => '1',
				'start_times' => '["15:00"]',
			),
		);
		$this->assertSame( 2, SEB_Schedule::select_rule( $rules, '2027-01-11', 1 )['id'] );
	}

	/**
	 * Overrides stop and add sessions and change capacity.
	 */
	public function test_overrides_stop_add_and_change_capacity() {
		$this->add_standard_rules();
		$this->add_override( '2027-01-09', '14:00', 'stop' );
		$this->add_override( '2027-01-09', '16:00', 'add', 4 );
		$this->add_override( '2027-01-09', '11:00', 'add', 6 );

		$sessions = $this->sessions( '2027-01-09' );

		$this->assertSame( array( '11:00', '16:00' ), wp_list_pluck( $sessions, 'time' ) );
		$this->assertSame( array( 6, 4 ), wp_list_pluck( $sessions, 'capacity' ) );
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-01-10' ) );
	}

	/**
	 * An added session without capacity uses the rule's, then the event's capacity.
	 */
	public function test_added_session_capacity_fallback() {
		$this->add_rule( '6,7', array( '11:00' ), null, null, 6 );
		$this->add_override( '2027-01-09', '15:00', 'add' );
		$this->add_override( '2027-01-08', '15:00', 'add' );

		$this->assertSame( 6, $this->sessions( '2027-01-09' )[1]['capacity'] );
		$this->assertSame( array( '15:00' ), $this->times( '2027-01-08' ) );
		$this->assertSame( 8, $this->sessions( '2027-01-08' )[0]['capacity'] );
	}

	/**
	 * For the same date and time, the newer override wins.
	 */
	public function test_newer_override_wins() {
		$this->add_standard_rules();
		$this->add_override( '2027-01-09', '11:00', 'stop' );
		$this->add_override( '2027-01-09', '11:00', 'add' );
		$this->add_override( '2027-01-10', '11:00', 'add', 5 );
		$this->add_override( '2027-01-10', '11:00', 'stop' );

		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-01-09' ) );
		$this->assertSame( array( '14:00' ), $this->times( '2027-01-10' ) );
	}

	/**
	 * All-event and event-specific closures close every session; other events' closures do not.
	 */
	public function test_closures() {
		$this->add_standard_rules();
		$other_event = $this->create_event();

		$this->add_closure( '2027-01-08' );
		$this->add_closure( '2027-01-09', $this->event_id );
		$this->add_closure( '2027-01-10', $other_event );

		$this->assertSame( array( '11:00' => 'closed' ), $this->statuses( '2027-01-08' ) );
		$this->assertSame(
			array(
				'11:00' => 'closed',
				'14:00' => 'closed',
			),
			$this->statuses( '2027-01-09' )
		);
		$this->assertSame(
			array(
				'11:00' => 'available',
				'14:00' => 'available',
			),
			$this->statuses( '2027-01-10' )
		);
	}

	/**
	 * Holiday, override and closure on the same day: rules and overrides decide the times,
	 * and the closure closes all of them, including the added one.
	 */
	public function test_holiday_override_and_closure_on_same_day() {
		$this->add_standard_rules();
		$this->add_holiday( '2027-01-11' );
		$this->add_override( '2027-01-11', '11:00', 'stop' );
		$this->add_override( '2027-01-11', '16:00', 'add' );

		$this->assertSame(
			array(
				'14:00' => 'available',
				'16:00' => 'available',
			),
			$this->statuses( '2027-01-11' )
		);

		$this->add_closure( '2027-01-11' );

		$this->assertSame(
			array(
				'14:00' => 'closed',
				'16:00' => 'closed',
			),
			$this->statuses( '2027-01-11' )
		);
		$this->assertSame( array( '11:00' => 'available' ), $this->statuses( '2027-01-12' ) );
	}

	/**
	 * Cutoff is 00:00 on the day after "N days before" in the site time zone.
	 */
	public function test_booking_cutoff() {
		$this->assertSame( '2027-01-08 00:00:00 +09:00', SEB_Schedule::booking_cutoff( '2027-01-10', 3 )->format( 'Y-m-d H:i:s P' ) );
		$this->assertSame( '2027-01-11 00:00:00 +09:00', SEB_Schedule::booking_cutoff( '2027-01-10', 0 )->format( 'Y-m-d H:i:s P' ) );
		$this->assertSame( '2027-03-01 00:00:00 +09:00', SEB_Schedule::booking_cutoff( '2027-03-03', 3 )->format( 'Y-m-d H:i:s P' ) );
	}

	/**
	 * 3 days before 01-10: open until 01-07 23:59:59, closed from 01-08 00:00.
	 */
	public function test_deadline_boundary_at_midnight() {
		$this->add_standard_rules();

		$this->assertSame(
			array(
				'11:00' => 'available',
				'14:00' => 'available',
			),
			$this->statuses( '2027-01-10', $this->local_time( '2027-01-07 23:59:59' ) )
		);
		$this->assertSame(
			array(
				'11:00' => 'deadline',
				'14:00' => 'deadline',
			),
			$this->statuses( '2027-01-10', $this->local_time( '2027-01-08 00:00:00' ) )
		);
	}

	/**
	 * The deadline is judged in the site time zone even if "now" is given in UTC.
	 */
	public function test_deadline_uses_site_time_zone() {
		$this->add_standard_rules();
		$utc = new DateTimeZone( 'UTC' );

		// 2027-01-07 14:59:59 UTC = 2027-01-07 23:59:59 JST.
		$this->assertSame( 'available', $this->statuses( '2027-01-10', new DateTimeImmutable( '2027-01-07 14:59:59', $utc ) )['11:00'] );
		// 2027-01-07 15:00:00 UTC = 2027-01-08 00:00:00 JST.
		$this->assertSame( 'deadline', $this->statuses( '2027-01-10', new DateTimeImmutable( '2027-01-07 15:00:00', $utc ) )['11:00'] );
	}

	/**
	 * With a 0-day deadline, a session closes at its start time.
	 */
	public function test_same_day_deadline_closes_at_start_time() {
		$this->event_id = $this->create_event( array( 'deadline_days' => 0 ) );
		$this->add_standard_rules();

		$this->assertSame(
			array(
				'11:00' => 'available',
				'14:00' => 'available',
			),
			$this->statuses( '2027-01-10', $this->local_time( '2027-01-10 10:59:59' ) )
		);
		$this->assertSame(
			array(
				'11:00' => 'deadline',
				'14:00' => 'available',
			),
			$this->statuses( '2027-01-10', $this->local_time( '2027-01-10 11:00:00' ) )
		);
		$this->assertSame( 'deadline', $this->statuses( '2027-01-10', $this->local_time( '2027-01-11 00:00:00' ) )['14:00'] );
	}

	/**
	 * Only counted people of pending and approved bookings use seats; children do not.
	 */
	public function test_remaining_counts_only_counted_people_of_active_bookings() {
		$this->add_standard_rules();
		$this->add_booking( '2027-01-09', '11:00', 3, 5, 'pending' );
		$this->add_booking( '2027-01-09', '11:00', 2, 2, 'approved' );
		$this->add_booking( '2027-01-09', '11:00', 4, 4, 'declined' );
		$this->add_booking( '2027-01-09', '11:00', 1, 1, 'cancelled' );
		$this->add_booking( '2027-01-09', '14:00', 0, 3, 'pending' );

		$sessions = $this->sessions( '2027-01-09' );

		$this->assertSame( 5, $sessions[0]['booked'] );
		$this->assertSame( 3, $sessions[0]['remaining'] );
		$this->assertSame( 'available', $sessions[0]['status'] );
		$this->assertSame( 0, $sessions[1]['booked'] );
		$this->assertSame( 8, $sessions[1]['remaining'] );
	}

	/**
	 * 8 adults + 4 children fill the session exactly; other sessions are unaffected.
	 */
	public function test_full_session() {
		$this->add_standard_rules();
		$this->add_booking( '2027-01-09', '11:00', 8, 12, 'approved' );

		$sessions = $this->sessions( '2027-01-09' );

		$this->assertSame( 0, $sessions[0]['remaining'] );
		$this->assertSame( 'full', $sessions[0]['status'] );
		$this->assertSame( 'available', $sessions[1]['status'] );
	}

	/**
	 * Overbooked sessions (e.g. capacity lowered later) show 0 remaining, not negative.
	 */
	public function test_remaining_is_never_negative() {
		$this->add_standard_rules();
		$this->add_booking( '2027-01-09', '11:00', 8, 8, 'approved' );
		$this->add_override( '2027-01-09', '11:00', 'add', 6 );

		$session = $this->sessions( '2027-01-09' )[0];

		$this->assertSame( 8, $session['booked'] );
		$this->assertSame( 0, $session['remaining'] );
		$this->assertSame( 'full', $session['status'] );
	}

	/**
	 * Priority: closed > deadline > full.
	 */
	public function test_status_priority() {
		$this->add_standard_rules();
		$this->add_booking( '2027-01-09', '11:00', 8, 8, 'approved' );
		$after_deadline = $this->local_time( '2027-01-08 00:00:00' );

		$this->assertSame( 'deadline', $this->statuses( '2027-01-09', $after_deadline )['11:00'] );

		$this->add_closure( '2027-01-09' );
		$this->assertSame( 'closed', $this->statuses( '2027-01-09', $after_deadline )['11:00'] );
	}

	/**
	 * The booked count matches the calculation used for the calendar.
	 */
	public function test_count_booked() {
		$this->add_booking( '2027-01-09', '11:00', 3, 5, 'pending' );
		$this->add_booking( '2027-01-09', '11:00', 2, 2, 'approved' );
		$this->add_booking( '2027-01-09', '11:00', 4, 4, 'declined' );
		$this->add_booking( '2027-01-09', '14:00', 1, 1, 'pending' );

		$this->assertSame( 5, SEB_Schedule::count_booked( $this->event_id, '2027-01-09', '11:00' ) );
		$this->assertSame( 5, SEB_Schedule::count_booked( $this->event_id, '2027-01-09', '11:00:00' ) );
		$this->assertSame( 0, SEB_Schedule::count_booked( $this->event_id, '2027-01-10', '11:00' ) );
		$this->assertSame( 0, SEB_Schedule::count_booked( $this->event_id, '2027-01-09', 'bad' ) );
	}

	/**
	 * Unconfigured or unpublished events have no sessions.
	 */
	public function test_events_that_cannot_take_bookings() {
		$events = array(
			$this->create_event( array( 'capacity' => 0 ) ),
			$this->create_event( array( 'max_per_booking' => 0 ) ),
			$this->create_event( array( 'categories' => array() ) ),
			$this->create_event( array(), 'draft' ),
			self::factory()->post->create(),
		);

		foreach ( $events as $event_id ) {
			$this->add_rule( '1,2,3,4,5,6,7,8', array( '11:00' ), null, null, null, $event_id );

			$this->assertFalse( SEB_Schedule::is_bookable_event( $event_id ) );
			$this->assertSame( array(), SEB_Schedule::get_sessions( $event_id, '2027-01-08', '2027-01-08' ) );
		}
	}

	/**
	 * Invalid and too long ranges return nothing.
	 */
	public function test_invalid_ranges() {
		$this->add_standard_rules();

		$this->assertSame( array(), SEB_Schedule::get_sessions( $this->event_id, '2027-02-30', '2027-03-01' ) );
		$this->assertSame( array(), SEB_Schedule::get_sessions( $this->event_id, '2027-01-10', '2027-01-09' ) );
		$this->assertSame( array(), SEB_Schedule::get_sessions( $this->event_id, '2027-01-01', '2028-01-02' ) );
		$this->assertSame( array(), SEB_Schedule::get_sessions( $this->event_id, '20270101', '2027-01-02' ) );
		$this->assertSame( array(), SEB_Schedule::get_month( $this->event_id, 2027, 13 ) );
	}

	/**
	 * A month returns every date, including days without sessions.
	 */
	public function test_get_month() {
		$this->add_rule( '6,7', array( '11:00' ) );

		$month = SEB_Schedule::get_month( $this->event_id, 2027, 2, $this->local_time( '2026-12-01 09:00:00' ) );

		$this->assertCount( 28, $month );
		$this->assertSame( '2027-02-01', array_key_first( $month ) );
		$this->assertSame( '2027-02-28', array_key_last( $month ) );
		$this->assertSame( array(), $month['2027-02-01'] );
		$this->assertSame( '11:00', $month['2027-02-06'][0]['time'] );
	}

	/**
	 * A single session is found by date and time.
	 */
	public function test_get_session() {
		$this->add_standard_rules();
		$now = $this->local_time( '2026-12-01 09:00:00' );

		$this->assertSame( '14:00', SEB_Schedule::get_session( $this->event_id, '2027-01-09', '14:00:00', $now )['time'] );
		$this->assertNull( SEB_Schedule::get_session( $this->event_id, '2027-01-09', '12:00', $now ) );
		$this->assertNull( SEB_Schedule::get_session( $this->event_id, '2027-01-08', '14:00', $now ) );
		$this->assertNull( SEB_Schedule::get_session( $this->event_id, '2027-01-09', '25:00', $now ) );
	}

	/**
	 * Parsing helpers.
	 */
	public function test_parsing_helpers() {
		$this->assertSame( '09:00', SEB_Schedule::normalize_time( '9:00' ) );
		$this->assertSame( '14:30', SEB_Schedule::normalize_time( '14:30:00' ) );
		$this->assertNull( SEB_Schedule::normalize_time( '24:00' ) );
		$this->assertNull( SEB_Schedule::normalize_time( '11:60' ) );
		$this->assertNull( SEB_Schedule::normalize_time( '11' ) );

		$this->assertSame( array( 1, 2, 8 ), SEB_Schedule::parse_weekdays( '1, 2,8,9,0,x,2' ) );
		$this->assertSame( array( '09:00', '14:00' ), SEB_Schedule::parse_times( '["9:00","14:00","14:00:00","bad",5]' ) );
		$this->assertSame( array(), SEB_Schedule::parse_times( 'not json' ) );
	}
}
