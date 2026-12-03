<?php
/**
 * Tests for the booking status calendar.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Calendar_Page, SEB_Booking_Query::session_totals() and the start time filter.
 */
class SEB_Status_Calendar_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session for 20 people.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Time used as "now": before every session of January 2027.
	 *
	 * @var DateTimeImmutable
	 */
	private $now;

	/**
	 * Creates the event.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->now      = new DateTimeImmutable( '2027-01-05 10:00', wp_timezone() );
		$this->event_id = $this->create_event( 'Morning tour', '#8b1e3f', array( '11:00' ) );
	}

	/**
	 * Clears the request.
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Creates a published event with an adult category (counted) and a child category (not counted).
	 *
	 * @param string   $title Title.
	 * @param string   $color Display color.
	 * @param string[] $times Daily start times.
	 * @return int Event ID.
	 */
	private function create_event( string $title, string $color, array $times ): int {
		global $wpdb;

		$id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => $title,
			)
		);
		SEB_Event_Type::save_settings(
			$id,
			array(
				'capacity'        => 20,
				'deadline_days'   => 0,
				'max_per_booking' => 8,
				'color'           => $color,
				'categories'      => array(
					array(
						'key'    => 'adult',
						'label'  => 'Adult',
						'price'  => 1000,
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
				'event_id'    => $id,
				'weekdays'    => '1,2,3,4,5,6,7,8',
				'start_times' => wp_json_encode( $times ),
			)
		);

		return $id;
	}

	/**
	 * Saves a booking directly, so that it can be in a session that is no longer in the schedule.
	 *
	 * @param string $date     Date.
	 * @param string $status   Status.
	 * @param int    $adults   Adults (counted).
	 * @param int    $children Children (not counted).
	 * @param string $time     Start time.
	 * @param int    $event_id Event, defaults to the main event.
	 * @return int Booking ID.
	 */
	private function book( string $date, string $status, int $adults, int $children = 0, string $time = '11:00', int $event_id = 0 ): int {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => wp_generate_password( 12, false ),
				'event_id'       => $event_id > 0 ? $event_id : $this->event_id,
				'event_date'     => $date,
				'start_time'     => $time . ':00',
				'quantities'     => wp_json_encode(
					array(
						'adult' => $adults,
						'child' => $children,
					)
				),
				'total_people'   => $adults + $children,
				'counted_people' => $adults,
				'name'           => 'Test User',
				'email'          => 'customer@example.com',
				'note'           => '',
				'extra_fields'   => '[]',
				'status'         => $status,
				'created_at'     => '2027-01-04 09:00:00',
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Sessions of January 2027.
	 *
	 * @param int $event_id Event, or 0 for every event.
	 * @return array<string, array<int, array>>
	 */
	private function january( int $event_id = 0 ): array {
		return SEB_Calendar_Page::get_sessions( new DateTimeImmutable( '2027-01-01', wp_timezone() ), $event_id, $this->now );
	}

	/**
	 * Seats and people count pending and approved bookings; pending bookings are counted separately.
	 */
	public function test_session_totals() {
		$this->book( '2027-01-10', 'pending', 2, 1 );
		$this->book( '2027-01-10', 'approved', 3 );
		$this->book( '2027-01-10', 'declined', 4 );
		$this->book( '2027-01-10', 'cancelled', 1, 2 );

		$sessions = $this->january();
		$this->assertCount( 31, $sessions );
		$this->assertSame(
			array(
				'event_id' => $this->event_id,
				'time'     => '11:00',
				'capacity' => 20,
				'status'   => 'available',
				'seats'    => 5,
				'people'   => 6,
				'pending'  => 1,
				'bookings' => 4,
			),
			$sessions['2027-01-10'][0]
		);
		$this->assertSame( 0, $sessions['2027-01-11'][0]['bookings'] );
		$this->assertSame( 'deadline', $sessions['2027-01-04'][0]['status'], 'Past sessions are shown as closed for booking.' );
	}

	/**
	 * Bookings left in sessions that are no longer in the schedule are shown as "not in schedule".
	 */
	public function test_unscheduled_sessions() {
		global $wpdb;

		$this->book( '2027-01-12', 'approved', 2 );
		$this->book( '2027-01-13', 'pending', 3 );
		$this->book( '2027-01-14', 'cancelled', 2 );
		$this->book( '2027-01-15', 'approved', 1, 0, '15:30' );

		$wpdb->insert(
			SEB_Install::table_name( 'closures' ),
			array(
				'closure_date' => '2027-01-12',
				'event_id'     => null,
				'reason'       => 'Test',
			)
		);
		foreach ( array( '2027-01-13', '2027-01-14' ) as $date ) {
			$wpdb->insert(
				SEB_Install::table_name( 'overrides' ),
				array(
					'event_id'   => $this->event_id,
					'event_date' => $date,
					'start_time' => '11:00',
					'status'     => 'stop',
				)
			);
		}

		$sessions = $this->january();
		$this->assertSame( 'closed', $sessions['2027-01-12'][0]['status'], 'A closed day still has its session.' );
		$this->assertSame( 2, $sessions['2027-01-12'][0]['seats'] );

		$this->assertCount( 1, $sessions['2027-01-13'] );
		$this->assertSame( 'unscheduled', $sessions['2027-01-13'][0]['status'] );
		$this->assertNull( $sessions['2027-01-13'][0]['capacity'] );
		$this->assertSame( 1, $sessions['2027-01-13'][0]['pending'] );

		$this->assertArrayNotHasKey( '2027-01-14', $sessions, 'A stopped session with only a cancelled booking is not shown.' );

		$this->assertSame( array( '11:00', '15:30' ), array_column( $sessions['2027-01-15'], 'time' ) );
		$this->assertSame( 'unscheduled', $sessions['2027-01-15'][1]['status'] );

		wp_update_post(
			array(
				'ID'          => $this->event_id,
				'post_status' => 'draft',
			)
		);
		$sessions = $this->january();
		$this->assertSame( array( '2027-01-12', '2027-01-13', '2027-01-15' ), array_keys( $sessions ), 'An unpublished event shows only the sessions with bookings.' );
		$this->assertSame( 'unscheduled', $sessions['2027-01-12'][0]['status'] );
	}

	/**
	 * Sessions are sorted by time and event title, and can be limited to one event.
	 */
	public function test_events() {
		$early = $this->create_event( 'Afternoon tasting', '#2271b1', array( '11:00', '14:00' ) );

		$sessions = $this->january();
		$this->assertSame(
			array( array( $early, '11:00' ), array( $this->event_id, '11:00' ), array( $early, '14:00' ) ),
			array_map( static fn( $s ) => array( $s['event_id'], $s['time'] ), $sessions['2027-01-10'] )
		);

		$only = $this->january( $this->event_id );
		$this->assertSame( array( $this->event_id ), array_unique( array_column( $only['2027-01-10'], 'event_id' ) ) );
	}

	/**
	 * The bookings list can be limited to a start time.
	 */
	public function test_time_filter() {
		$morning = $this->book( '2027-01-10', 'pending', 2 );
		$this->book( '2027-01-10', 'pending', 2, 0, '14:00' );

		$filters = SEB_Booking_Query::sanitize_filters( array( 'time' => '11:00' ) );
		$this->assertSame( '11:00', $filters['time'] );
		$this->assertSame( array( $morning ), array_map( 'intval', array_column( SEB_Booking_Query::find( $filters )['items'], 'id' ) ) );
		$this->assertSame( array( 'time' => '11:00' ), SEB_Booking_Query::filter_args( $filters ) );

		$this->assertSame( '09:30', SEB_Booking_Query::sanitize_filters( array( 'time' => '9:30' ) )['time'] );
		$this->assertSame( '', SEB_Booking_Query::sanitize_filters( array( 'time' => '25:00' ) )['time'] );
		$this->assertSame( 2, SEB_Booking_Query::find( SEB_Booking_Query::sanitize_filters( array( 'time' => 'x' ) ) )['total'] );
	}

	/**
	 * The screen shows the counts and links each session with bookings to the bookings list.
	 */
	public function test_render() {
		$this->book( '2027-01-10', 'pending', 2, 1 );
		$this->book( '2027-01-10', 'approved', 3 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render( '2027-01' ), 'Users without the capability see nothing.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$html = $this->render( '2027-01' );
		$this->assertStringContainsString( '5 of 20 booked', $html );
		$this->assertStringContainsString( '+1 not counted', $html );
		$this->assertStringContainsString( '1 pending', $html );
		$this->assertStringContainsString( '1 booking in this month is waiting for approval.', $html );
		$this->assertStringContainsString( 'Morning tour', $html );
		$this->assertStringContainsString( '--seb-event-color: #8b1e3f', $html );
		$this->assertStringContainsString( 'admin.php?page=seb-bookings&#038;event=' . $this->event_id . '&#038;from=2027-01-10&#038;to=2027-01-10&#038;time=11:00', $html );
		$this->assertSame( 1, substr_count( $html, '<a class="seb-session' ), 'Only the session with bookings is a link.' );

		$html = $this->render( '2027-02' );
		$this->assertStringNotContainsString( 'waiting for approval', $html );
	}

	/**
	 * Renders the screen for a month.
	 *
	 * @param string $month Y-m.
	 * @return string
	 */
	private function render( string $month ): string {
		$_GET = array( 'month' => $month );
		ob_start();
		SEB_Calendar_Page::render();

		return (string) ob_get_clean();
	}
}
