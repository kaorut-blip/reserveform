<?php
/**
 * Tests for the booking calendar: REST availability and the shortcode.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Rest and SEB_Shortcodes.
 */
class SEB_Calendar_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session, capacity 8, deadline 3 days.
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
		$this->event_id = $this->create_event( 'Tour &amp; tasting' );
	}

	/**
	 * Creates a bookable event with a daily 11:00 session.
	 *
	 * @param string $title  Title.
	 * @param string $status Post status.
	 * @return int
	 */
	private function create_event( string $title, string $status = 'publish' ): int {
		global $wpdb;

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => $status,
				'post_title'  => $title,
			)
		);
		SEB_Event_Type::save_settings(
			$event_id,
			array(
				'color'           => '#8b1e3f',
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
		$wpdb->insert(
			SEB_Install::table_name( 'rules' ),
			array(
				'event_id'    => $event_id,
				'weekdays'    => '1,2,3,4,5,6,7,8',
				'start_times' => '["11:00"]',
			)
		);

		return $event_id;
	}

	/**
	 * Adds a pending booking.
	 *
	 * @param string $date  Date.
	 * @param int    $seats Seats used.
	 */
	private function add_booking( string $date, int $seats ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => 'CAL-' . $date,
				'event_id'       => $this->event_id,
				'event_date'     => $date,
				'start_time'     => '11:00:00',
				'quantities'     => '{}',
				'total_people'   => $seats,
				'counted_people' => $seats,
				'note'           => '',
				'status'         => 'pending',
			)
		);
	}

	/**
	 * Builds January 2027 as seen on 2027-01-05.
	 *
	 * @return array<string, mixed>
	 */
	private function build_january(): array {
		return SEB_Rest::build_month(
			array( $this->event_id ),
			SEB_Schedule::parse_date( '2027-01-01' ),
			new DateTimeImmutable( '2027-01-05 10:00', wp_timezone() )
		);
	}

	/**
	 * Days carry the sessions with the status shown to visitors.
	 */
	public function test_build_month() {
		$this->add_booking( '2027-01-10', 4 );
		$this->add_booking( '2027-01-11', 5 );
		$this->add_booking( '2027-01-12', 8 );
		SEB_Closures::add( '2027-01-13', null );
		$data = $this->build_january();

		$this->assertSame( '2027-01', $data['month'] );
		$this->assertNull( $data['prev'] );
		$this->assertSame( '2027-02', $data['next'] );
		$this->assertCount( 31, $data['days'] );
		$this->assertSame( 'Tour & tasting', $data['events'][0]['title'] );

		$status = array();
		foreach ( $data['days'] as $day ) {
			$status[ $day['day'] ] = $day['sessions'][0]['status'] ?? '';
		}
		$this->assertSame( '', $status[4], 'Past dates have no sessions.' );
		$this->assertSame( 'deadline', $status[7] );
		$this->assertSame( 'available', $status[8] );
		$this->assertSame( 'available', $status[10], '4 seats left.' );
		$this->assertSame( 'few', $status[11], '3 seats left.' );
		$this->assertSame( 'full', $status[12] );
		$this->assertSame( 'closed', $status[13] );
	}

	/**
	 * The first column follows the start of the week. 2027-01-01 is a Friday.
	 */
	public function test_week_offset() {
		update_option( 'start_of_week', 0 );
		$this->assertSame( 5, $this->build_january()['offset'] );
		update_option( 'start_of_week', 1 );
		$this->assertSame( 4, $this->build_january()['offset'] );
	}

	/**
	 * Visitors can read the current month; drafts are left out and nothing is cached.
	 */
	public function test_rest_response() {
		$draft = $this->create_event( 'Draft', 'draft' );
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/seb/v1/availability' );
		$request->set_param( 'events', $this->event_id . ',' . $draft );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( wp_date( 'Y-m' ), $response->get_data()['month'] );
		$this->assertSame( array( $this->event_id ), array_column( $response->get_data()['events'], 'id' ) );
		$this->assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	/**
	 * Invalid parameters and months out of range are rejected.
	 *
	 * @dataProvider data_invalid_params
	 *
	 * @param array<string, string> $params Parameters.
	 */
	public function test_rest_rejects_invalid_params( array $params ) {
		$request = new WP_REST_Request( 'GET', '/seb/v1/availability' );
		$request->set_query_params( $params );

		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	/**
	 * Data for test_rest_rejects_invalid_params().
	 *
	 * @return array<string, array<int, array<string, string>>>
	 */
	public function data_invalid_params(): array {
		return array(
			'no events'     => array( array() ),
			'bad events'    => array( array( 'events' => '1,x' ) ),
			'bad month'     => array(
				array(
					'events' => '1',
					'month'  => '2027-13',
				),
			),
			'past month'    => array(
				array(
					'events' => '1',
					'month'  => '2020-01',
				),
			),
			'distant month' => array(
				array(
					'events' => '1',
					'month'  => '2999-01',
				),
			),
			'21 events'     => array( array( 'events' => implode( ',', range( 1, 21 ) ) ) ),
			'21 same IDs'   => array( array( 'events' => implode( ',', array_fill( 0, 21, '1' ) ) ) ),
			'long ID'       => array( array( 'events' => str_repeat( '9', 21 ) ) ),
			'long list'     => array( array( 'events' => implode( ',', array_fill( 0, 20, str_repeat( '9', 25 ) ) ) ) ),
		);
	}

	/**
	 * Too many or too long event IDs are refused before any event is looked up; 20 are accepted.
	 */
	public function test_rest_limits_events_before_lookup() {
		$queries = 0;
		$count   = static function () use ( &$queries ) {
			++$queries;
		};
		add_action( 'pre_get_posts', $count );

		$request = new WP_REST_Request( 'GET', '/seb/v1/availability' );
		$request->set_param( 'events', implode( ',', range( 1, 21 ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 0, $queries, 'No event is looked up.' );

		$request->set_param( 'events', implode( ',', array_merge( array( $this->event_id ), range( 900001, 900019 ) ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $this->event_id ), array_column( $response->get_data()['events'], 'id' ) );

		remove_action( 'pre_get_posts', $count );
	}

	/**
	 * The shortcode asks for the first 20 bookable events in the display order, with or without a list.
	 */
	public function test_shortcode_limits_events() {
		$draft = $this->create_event( 'Draft', 'draft' );
		$ids   = array( $this->event_id );
		for ( $i = 2; $i <= 22; $i++ ) {
			$ids[] = $this->create_event( sprintf( 'Tour %02d', $i ) );
		}
		// The draft comes first in the display order, but it is not bookable.
		$this->assertTrue( SEB_Event_List::move( $draft, 'up' ) );
		$expected = array_slice( SEB_Event_Type::sort_by_display_order( $ids ), 0, SEB_Rest::MAX_EVENTS );
		$this->assertCount( 20, $expected );

		$this->assertSame( $expected, $this->get_config( do_shortcode( '[seb_calendar]' ) )['events'] );

		$listed = implode( ',', array_reverse( array_merge( array( $draft ), $ids ) ) );
		$this->assertSame( $expected, $this->get_config( do_shortcode( '[seb_calendar events="' . $listed . '"]' ) )['events'] );

		// What the shortcode sends is accepted by the calendar.
		$request = new WP_REST_Request( 'GET', '/seb/v1/availability' );
		$request->set_param( 'events', implode( ',', $expected ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * The shortcode outputs the calendar for the chosen events only.
	 */
	public function test_shortcode() {
		$other = $this->create_event( 'Other' );
		$html  = do_shortcode( '[seb_calendar events="' . $this->event_id . '"]' );

		$this->assertSame( array( $this->event_id ), $this->get_config( $html )['events'] );
		$this->assertTrue( wp_script_is( 'seb-calendar', 'enqueued' ) );

		$all = $this->get_config( do_shortcode( '[seb_calendar]' ) );
		$this->assertSame( array( $this->event_id, $other ), $all['events'], 'Every event, in the display order: a new event comes last.' );
	}

	/**
	 * The calendar follows the display order, also when the shortcode lists the events in another
	 * order. Events that were never moved (number 0) are ordered by title.
	 */
	public function test_calendar_follows_the_display_order() {
		global $wpdb;

		$other = $this->create_event( 'Other' );
		$this->assertTrue( SEB_Event_List::move( $other, 'up' ) );

		$this->assertSame( array( $other, $this->event_id ), $this->get_config( do_shortcode( '[seb_calendar]' ) )['events'] );
		$this->assertSame( array( $other, $this->event_id ), $this->get_config( do_shortcode( '[seb_calendar events="' . $this->event_id . ',' . $other . '"]' ) )['events'] );

		$request = new WP_REST_Request( 'GET', '/seb/v1/availability' );
		$request->set_param( 'events', $this->event_id . ',' . $other );
		$this->assertSame( array( $other, $this->event_id ), array_column( rest_do_request( $request )->get_data()['events'], 'id' ) );

		// Events saved before the display order existed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET menu_order = 0 WHERE post_type = %s', $wpdb->posts, SEB_Event_Type::POST_TYPE ) );
		clean_post_cache( $other );
		clean_post_cache( $this->event_id );
		$this->assertSame( array( $other, $this->event_id ), $this->get_config( do_shortcode( '[seb_calendar events="' . $this->event_id . ',' . $other . '"]' ) )['events'], 'By title: "Other" before "Tour".' );
	}

	/**
	 * Two events at the same time appear together with independent availability.
	 */
	public function test_main_calendar_combines_events() {
		$other = $this->create_event( 'Other' );
		$this->create_event( 'Draft', 'draft' );
		$this->add_booking( '2027-01-10', 5 );

		$config = $this->get_config( do_shortcode( '[seb_calendar]' ) );
		$data   = SEB_Rest::build_month(
			$config['events'],
			SEB_Schedule::parse_date( '2027-01-01' ),
			new DateTimeImmutable( '2027-01-05 10:00', wp_timezone() )
		);

		$sessions = $data['days'][9]['sessions'];
		$this->assertSame( array( $this->event_id, $other ), array_column( $sessions, 'event' ), 'Sessions at the same time, in the display order.' );
		$this->assertSame( array( '11:00', '11:00' ), array_column( $sessions, 'time' ) );
		$this->assertSame( array( 3, 8 ), array_column( $sessions, 'remaining' ) );
	}

	/**
	 * Without a bookable event a short message is shown.
	 */
	public function test_shortcode_without_events() {
		$draft = $this->create_event( 'Draft', 'draft' );

		$this->assertStringContainsString( 'seb-calendar-empty', do_shortcode( '[seb_calendar events="' . $draft . '"]' ) );
	}

	/**
	 * Reads the data for the script from the HTML.
	 *
	 * @param string $html Shortcode output.
	 * @return array<string, mixed>
	 */
	private function get_config( string $html ): array {
		$this->assertSame( 1, preg_match( '/data-seb-calendar="([^"]+)"/', $html, $matches ) );

		return json_decode( html_entity_decode( $matches[1], ENT_QUOTES ), true );
	}
}
