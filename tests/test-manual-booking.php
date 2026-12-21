<?php
/**
 * Tests for adding a booking manually from the bookings list.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Booking::create_manual() and SEB_Manual_Booking.
 */
class SEB_Manual_Booking_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session: capacity 8, deadline 3 days, 4 seats per booking,
	 * adults (counted) and small children (not counted).
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Booking staff member.
	 *
	 * @var int
	 */
	private $staff_id;

	/**
	 * Creates the event and a staff member.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Phone tour',
			)
		);
		SEB_Event_Type::save_settings(
			$this->event_id,
			array(
				'capacity'        => 8,
				'deadline_days'   => 3,
				'max_per_booking' => 4,
				'categories'      => array(
					array(
						'key'    => 'adult',
						'label'  => 'Adult',
						'price'  => 1000,
						'counts' => true,
					),
					array(
						'key'    => 'infant',
						'label'  => 'Infant',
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
		$this->staff_id = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );
		wp_set_current_user( $this->staff_id );
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox, the request and the screen state.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		SEB_Manual_Booking::reset();
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * The time used by the tests: 2027-01-05 10:00.
	 *
	 * @return DateTimeImmutable
	 */
	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-01-05 10:00', wp_timezone() );
	}

	/**
	 * Input with only the required values.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 * @return array<string, mixed>
	 */
	private function input( array $changes = array() ): array {
		return array_merge(
			array(
				'event'      => $this->event_id,
				'date'       => '2027-01-20',
				'time'       => '11:00',
				'quantities' => array( 'adult' => 2 ),
				'fields'     => array( 'name' => 'Phone Customer' ),
			),
			$changes
		);
	}

	/**
	 * Adds a pending booking from the booking form.
	 *
	 * @param string $date   Date.
	 * @param int    $adults Adults.
	 */
	private function book_online( string $date, int $adults ) {
		$number = SEB_Booking::create(
			array(
				'event'      => $this->event_id,
				'date'       => $date,
				'time'       => '11:00',
				'quantities' => array( 'adult' => $adults ),
				'fields'     => array(
					'name'      => 'Online Customer',
					'name_kana' => 'Online Kana',
					'email'     => 'online@example.com',
					'phone'     => '090-0000-1111',
					'agree'     => '1',
				),
			),
			$this->now()
		);
		$this->assertIsString( $number );
	}

	/**
	 * Number of entries in the mail log.
	 *
	 * @return int
	 */
	private function mail_log_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', SEB_Install::table_name( 'mail_log' ) ) );
	}

	/**
	 * With only the session, the people and the name, the booking is saved as confirmed by the staff
	 * member, without any email. The limit per booking does not apply.
	 */
	public function test_saves_a_confirmed_booking_without_email() {
		$created = did_action( 'seb_booking_created' );
		$people  = array(
			'adult'  => 6,
			'infant' => 1,
		);

		$result = seb_test_create_manual( $this->input( array( 'quantities' => $people ) ), $this->staff_id, false, $this->now() );

		$this->assertIsArray( $result );
		$booking = SEB_Booking::get( $result['id'] );
		$this->assertSame( $result['number'], $booking['booking_number'] );
		$this->assertMatchesRegularExpression( '/^270105-[A-Z0-9]{5}$/', $booking['booking_number'] );
		$this->assertSame( 'approved', $booking['status'] );
		$this->assertSame( 'Phone Customer', $booking['name'] );
		$this->assertSame( '', $booking['email'] );
		$this->assertSame( 7, $booking['total_people'] );
		$this->assertSame( 6, $booking['counted_people'], 'More than the 4 people the booking form accepts.' );
		foreach ( array( 'approved_by', 'updated_by', 'created_by' ) as $column ) {
			$this->assertSame( $this->staff_id, (int) $booking[ $column ], $column );
		}
		$this->assertSame( '2027-01-05 10:00:00', $booking['approved_at'] );
		$this->assertNotContains( 'agree', array_column( $booking['extra_fields'], 'key' ), 'The consent checkbox is not asked.' );

		$this->assertSame( $created, did_action( 'seb_booking_created' ) );
		$this->assertSame( 0, $this->mail_log_count() );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( 2, SEB_Schedule::get_session( $this->event_id, '2027-01-20', '11:00', $this->now() )['remaining'], 'The seats are used.' );
	}

	/**
	 * Optional answers are kept, and checked like on the booking form when they are filled in.
	 */
	public function test_optional_answers() {
		$fields = array(
			'name'  => 'Phone Customer',
			'email' => 'not an email',
			'phone' => '０９０−１２３４−５６７８',
			'note'  => "Line 1\nLine 2",
		);
		$result = seb_test_create_manual( $this->input( array( 'fields' => $fields ) ), $this->staff_id, false, $this->now() );
		$this->assertWPError( $result );
		$this->assertSame( array( 'email' ), array_keys( $result->get_error_data()['fields'] ) );

		$fields['email'] = 'phone@example.com';
		$result          = seb_test_create_manual( $this->input( array( 'fields' => $fields ) ), $this->staff_id, false, $this->now() );
		$booking         = SEB_Booking::get( $result['id'] );
		$this->assertSame( 'phone@example.com', $booking['email'] );
		$this->assertSame( '090-1234-5678', $booking['phone'] );
		$this->assertSame( "Line 1\nLine 2", $booking['note'] );
		$this->assertSame( 0, $this->mail_log_count() );
	}

	/**
	 * The name, at least one counted person and a session are required.
	 */
	public function test_required_values() {
		$result = seb_test_create_manual(
			$this->input(
				array(
					'fields'     => array( 'name' => ' ' ),
					'quantities' => array( 'infant' => 2 ),
				)
			),
			$this->staff_id,
			true,
			$this->now()
		);
		$this->assertSame( 'seb_invalid', $result->get_error_code() );
		$this->assertEqualSets( array( 'name', 'quantities' ), array_keys( $result->get_error_data()['fields'] ) );

		$result = seb_test_create_manual( $this->input( array( 'time' => '' ) ), $this->staff_id, true, $this->now() );
		$this->assertSame( array( 'time' ), array_keys( $result->get_error_data()['fields'] ) );

		$draft  = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$result = seb_test_create_manual( $this->input( array( 'event' => $draft ) ), $this->staff_id, true, $this->now() );
		$this->assertSame( 'seb_unavailable', $result->get_error_code() );
	}

	/**
	 * Too few seats, a passed deadline and a closed day need the confirmation of the staff member.
	 */
	public function test_warnings_need_a_confirmation() {
		$this->book_online( '2027-01-20', 4 );
		$this->book_online( '2027-01-20', 3 );

		$result = seb_test_create_manual( $this->input(), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'Only 1 seat is left (capacity 8)', $result->get_error_message() );

		$result = seb_test_create_manual( $this->input(), $this->staff_id, true, $this->now() );
		$this->assertIsArray( $result );
		$this->assertSame( 0, SEB_Schedule::get_session( $this->event_id, '2027-01-20', '11:00', $this->now() )['remaining'] );

		$result = seb_test_create_manual( $this->input( array( 'date' => '2027-01-07' ) ), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code(), 'The deadline (3 days before) has passed.' );
		$this->assertStringContainsString( 'has closed', $result->get_error_message() );

		SEB_Closures::add( '2027-01-25', null );
		$result = seb_test_create_manual( $this->input( array( 'date' => '2027-01-25' ) ), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'closed day', $result->get_error_message() );
		$this->assertIsArray( seb_test_create_manual( $this->input( array( 'date' => '2027-01-25' ) ), $this->staff_id, true, $this->now() ) );

		$large  = $this->input(
			array(
				'date'       => '2027-01-22',
				'quantities' => array( 'adult' => 12 ),
			)
		);
		$result = seb_test_create_manual( $large, $this->staff_id, false, $this->now() );
		$this->assertStringContainsString( 'Only 8 seats are left (capacity 8). Saving goes over the capacity.', $result->get_error_message() );
		$result = seb_test_create_manual( $large, $this->staff_id, true, $this->now() );
		$this->assertSame( 12, SEB_Booking::get( $result['id'] )['counted_people'], 'More than the capacity.' );
		$this->assertSame( 0, SEB_Schedule::get_session( $this->event_id, '2027-01-22', '11:00', $this->now() )['remaining'] );
	}

	/**
	 * A time that is not in the schedule is saved alone after a warning: no session is made, so it is
	 * not offered to customers, and the seats are not checked. The status calendar lists it as not in
	 * the schedule.
	 */
	public function test_time_not_in_the_schedule() {
		global $wpdb;

		$input  = $this->input(
			array(
				'time'       => '12:30',
				'quantities' => array( 'adult' => 20 ),
			)
		);
		$result = seb_test_create_manual( $input, $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertSame( 'This time is not in the schedule. Only the booking is saved, and no session is made (it is not shown on the booking calendar for customers, and the capacity is not checked).', $result->get_error_message() );
		$this->assertSame( array(), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', SEB_Install::table_name( 'bookings' ) ) ) );

		$result = seb_test_create_manual( $input, $this->staff_id, true, $this->now() );
		$this->assertIsArray( $result );
		$booking = SEB_Booking::get( $result['id'] );
		$this->assertSame( '12:30', $booking['start_time'] );
		$this->assertSame( 'approved', $booking['status'] );
		$this->assertSame( 20, (int) $booking['counted_people'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', SEB_Install::table_name( 'overrides' ) ) ), 'The schedule is not changed.' );
		$this->assertNull( SEB_Schedule::get_session( $this->event_id, '2027-01-20', '12:30', $this->now() ), 'Customers cannot book it.' );
		$this->assertSame( 8, SEB_Schedule::get_session( $this->event_id, '2027-01-20', '11:00', $this->now() )['remaining'] );

		$listed = wp_list_filter( SEB_Calendar_Page::get_sessions( new DateTimeImmutable( '2027-01-01', wp_timezone() ), $this->event_id, $this->now() )['2027-01-20'], array( 'time' => '12:30' ) );
		$this->assertSame( SEB_Calendar_Page::STATUS_UNSCHEDULED, reset( $listed )['status'] );
	}

	/**
	 * Outside the schedule, a stopped session, a closed day and a passed deadline are told too. A typed
	 * time of a session is a normal session.
	 */
	public function test_warnings_for_a_time_not_in_the_schedule() {
		SEB_Rules::save_session_stops( $this->event_id, '2027-01-25', array( '11:00' ), array( '11:00' ) );
		SEB_Closures::add( '2027-01-25', null );

		$result = seb_test_create_manual( $this->input( array( 'date' => '2027-01-25' ) ), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringStartsWith( 'This time is not in the schedule.', $result->get_error_message() );
		$this->assertStringContainsString( 'The session at this time is stopped', $result->get_error_message() );
		$this->assertStringContainsString( 'This day is a closed day.', $result->get_error_message() );

		$result = seb_test_create_manual(
			$this->input(
				array(
					'date' => '2027-01-06',
					'time' => '18:00',
				)
			),
			$this->staff_id,
			false,
			$this->now()
		);
		$this->assertStringContainsString( 'has closed', $result->get_error_message(), 'The deadline (3 days before) has passed.' );
		$this->assertStringNotContainsString( 'stopped', $result->get_error_message() );

		$input = SEB_Manual_Booking::read_input(
			array(
				'seb_event'      => (string) $this->event_id,
				'seb_date'       => '2027-01-20',
				'seb_time'       => 'other',
				'seb_other_time' => '11:00',
				'seb_quantities' => array( 'adult' => '2' ),
				'seb_fields'     => array( 'name' => 'Phone Customer' ),
			)
		);
		$this->assertSame( '11:00', $input['time'] );
		$this->assertIsArray( seb_test_create_manual( $input, $this->staff_id, false, $this->now() ), 'A session with seats needs no confirmation.' );
		$this->assertSame( 6, SEB_Schedule::get_session( $this->event_id, '2027-01-20', '11:00', $this->now() )['remaining'] );
	}

	/**
	 * A day without sessions still has the form, with the time not in the schedule chosen. After a
	 * warning the typed time is shown again.
	 */
	public function test_screen_for_a_time_not_in_the_schedule() {
		SEB_Rules::save_session_stops( $this->event_id, '2030-01-10', array( '11:00' ), array( '11:00' ) );
		$_GET = array(
			'event' => (string) $this->event_id,
			'date'  => '2030-01-10',
		);
		ob_start();
		SEB_Manual_Booking::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'There are no sessions on this day. You can still save', $html );
		$this->assertStringContainsString( 'name="seb_time" value="other" id="seb-add-other-time-choice"  checked=\'checked\'', $html );
		$this->assertStringContainsString( 'name="seb_quantities[adult]"', $html );

		$post = array(
			'seb_event'      => (string) $this->event_id,
			'seb_date'       => '2030-01-10',
			'seb_time'       => 'other',
			'seb_other_time' => '16:45',
			'seb_quantities' => array( 'adult' => '2' ),
			'seb_fields'     => array( 'name' => 'Phone Customer' ),
		);
		$this->assertNull( SEB_Manual_Booking::process( $post ) );
		ob_start();
		SEB_Manual_Booking::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'This time is not in the schedule.', $html );
		$this->assertStringContainsString( 'name="seb_other_time" value="16:45"', $html );
		$this->assertStringContainsString( 'name="seb_confirm_warning"', $html );

		SEB_Manual_Booking::reset();
		$this->assertNull( SEB_Manual_Booking::process( $post + array( 'seb_confirm_warning' => '1' ) ), 'The checkbox alone does not confirm.' );

		SEB_Manual_Booking::reset();
		$args = SEB_Manual_Booking::process( $post + $this->confirmation( $html ) );
		$this->assertSame( '16:45', SEB_Booking::get( $args['id'] )['start_time'] );
	}

	/**
	 * A time not in the schedule that is left empty or is wrong stays chosen after the error, with the
	 * other input, on a day with sessions and on a day without. Nothing is saved until a time is typed.
	 */
	public function test_empty_time_not_in_the_schedule_stays_chosen() {
		global $wpdb;

		SEB_Rules::save_session_stops( $this->event_id, '2030-01-11', array( '11:00' ), array( '11:00' ) );
		foreach ( array( '2030-01-10', '2030-01-11' ) as $date ) {
			$post = array(
				'seb_event'      => (string) $this->event_id,
				'seb_date'       => $date,
				'seb_time'       => 'other',
				'seb_other_time' => '',
				'seb_quantities' => array( 'adult' => '3' ),
				'seb_fields'     => array( 'name' => 'Phone Customer' ),
			);
			foreach ( array( '', '25:99' ) as $typed ) {
				SEB_Manual_Booking::reset();
				$this->assertNull( SEB_Manual_Booking::process( array( 'seb_other_time' => $typed ) + $post ) );
				$_GET = array(
					'event' => (string) $this->event_id,
					'date'  => $date,
				);
				ob_start();
				SEB_Manual_Booking::render();
				$html = (string) ob_get_clean();
				$this->assertStringContainsString( 'name="seb_time" value="other" id="seb-add-other-time-choice"  checked=\'checked\'', $html, $date );
				$this->assertStringNotContainsString( 'name="seb_time" value="11:00"  checked', $html, $date );
				$this->assertStringContainsString( 'Enter the time (for example, 16:30).', $html );
				$this->assertStringContainsString( 'name="seb_other_time" value="' . $typed . '"', $html, 'Not the time of a session.' );
				$this->assertStringContainsString( 'name="seb_quantities[adult]" value="3"', $html );
				$this->assertStringContainsString( 'value="Phone Customer"', $html );
			}
		}
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', SEB_Install::table_name( 'bookings' ) ) ) );

		SEB_Manual_Booking::reset();
		$post['seb_other_time'] = '16:45';
		$this->assertNull( SEB_Manual_Booking::process( $post ) );
		ob_start();
		SEB_Manual_Booking::render();
		$html = (string) ob_get_clean();
		SEB_Manual_Booking::reset();
		$args = SEB_Manual_Booking::process( $post + $this->confirmation( $html ) );
		$this->assertSame( '16:45', SEB_Booking::get( $args['id'] )['start_time'] );
	}

	/**
	 * A confirmation covers only the warning that was shown, for that session and those people. A new
	 * or changed warning must be confirmed again; the same one sent again saves.
	 */
	public function test_confirmation_is_tied_to_the_warning() {
		$this->book_online( '2027-01-20', 4 );
		$this->book_online( '2027-01-20', 4 );
		$other = $this->input( array( 'time' => '12:30' ) );
		$key   = SEB_Booking::create_manual( $other, $this->staff_id, '', $this->now() )->get_error_data()['confirm'];
		$this->assertNotSame( '', $key );

		// The full session at 11:00 with the key of the warning for 12:30.
		$full   = $this->input();
		$result = SEB_Booking::create_manual( $full, $this->staff_id, $key, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'Only 0 seats are left (capacity 8)', $result->get_error_message() );
		$this->assertSame( 8, SEB_Schedule::get_session( $this->event_id, '2027-01-20', '11:00', $this->now() )['booked'] );
		$this->assertIsArray( SEB_Booking::create_manual( $full, $this->staff_id, $result->get_error_data()['confirm'], $this->now() ), 'The same warning confirmed.' );

		// More people than confirmed.
		$more = $this->input(
			array(
				'time'       => '12:30',
				'quantities' => array( 'adult' => 3 ),
			)
		);
		$this->assertSame( 'seb_warning', SEB_Booking::create_manual( $more, $this->staff_id, $key, $this->now() )->get_error_code() );

		// A session added at the time: its seats are now told.
		$large = $this->input(
			array(
				'time'       => '12:30',
				'quantities' => array( 'adult' => 20 ),
			)
		);
		$key   = SEB_Booking::create_manual( $large, $this->staff_id, '', $this->now() )->get_error_data()['confirm'];
		SEB_Rules::add_session( $this->event_id, '2027-01-20', '12:30' );
		$result = SEB_Booking::create_manual( $large, $this->staff_id, $key, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'Only 8 seats are left (capacity 8)', $result->get_error_message() );

		// Another booking takes seats after the warning.
		$key = SEB_Booking::create_manual(
			$this->input(
				array(
					'date'       => '2027-01-21',
					'quantities' => array( 'adult' => 9 ),
				)
			),
			$this->staff_id,
			'',
			$this->now()
		)->get_error_data()['confirm'];
		$this->book_online( '2027-01-21', 2 );
		$result = SEB_Booking::create_manual(
			$this->input(
				array(
					'date'       => '2027-01-21',
					'quantities' => array( 'adult' => 9 ),
				)
			),
			$this->staff_id,
			$key,
			$this->now()
		);
		$this->assertStringContainsString( 'Only 6 seats are left', $result->get_error_message() );
		$this->assertIsArray(
			SEB_Booking::create_manual(
				$this->input(
					array(
						'date'       => '2027-01-21',
						'quantities' => array( 'adult' => 9 ),
					)
				),
				$this->staff_id,
				$result->get_error_data()['confirm'],
				$this->now()
			)
		);

		$this->assertSame(
			'seb_warning',
			SEB_Booking::create_manual(
				$this->input(
					array(
						'date'       => '2027-01-22',
						'quantities' => array( 'adult' => 9 ),
					)
				),
				$this->staff_id,
				'not a key',
				$this->now()
			)->get_error_code()
		);
	}

	/**
	 * Fields that confirm the warning shown on the screen: the checkbox and the key of the warning.
	 *
	 * @param string $html Screen.
	 * @return array<string, string>
	 */
	private function confirmation( string $html ): array {
		$this->assertMatchesRegularExpression( '/name="seb_warning_key" value="([^"]+)"/', $html );
		preg_match( '/name="seb_warning_key" value="([^"]+)"/', $html, $matches );

		return array(
			'seb_confirm_warning' => '1',
			'seb_warning_key'     => $matches[1],
		);
	}

	/**
	 * The booking form still needs every required field and keeps its limit per booking.
	 */
	public function test_booking_form_is_unchanged() {
		$result = SEB_Booking::create( $this->input(), $this->now() );
		$this->assertSame( 'seb_invalid', $result->get_error_code() );
		$this->assertArrayHasKey( 'email', $result->get_error_data()['fields'] );
		$this->assertArrayHasKey( 'agree', $result->get_error_data()['fields'] );

		$staff = SEB_Form_Fields::get_staff_fields();
		$this->assertArrayNotHasKey( 'agree', $staff );
		$this->assertSame( array( 'name' ), array_keys( array_filter( array_column( $staff, 'required', 'key' ) ) ) );
	}

	/**
	 * The screen lists the events and the sessions of the chosen day, and every form field.
	 */
	public function test_screen() {
		$_GET = array(
			'event' => (string) $this->event_id,
			'date'  => '2030-01-10',
		);
		ob_start();
		SEB_Manual_Booking::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-seb-auto-submit', $html );
		$this->assertStringContainsString( 'value="2030-01-10"', $html );
		$this->assertStringContainsString( 'name="seb_time" value="11:00"  checked=\'checked\'', $html );
		$this->assertStringContainsString( 'name="seb_time" value="other" id="seb-add-other-time-choice" >', $html, 'Offered, not chosen.' );
		$this->assertStringContainsString( '8 of 8 seats left', $html );
		$this->assertStringContainsString( 'name="seb_quantities[adult]"', $html );
		$this->assertStringContainsString( 'name="seb_quantities[infant]"', $html );
		$this->assertStringContainsString( 'name="seb_fields[name]"', $html );
		$this->assertStringContainsString( 'name="seb_fields[email]"', $html );
		$this->assertStringNotContainsString( 'seb_fields[agree]', $html );
		$this->assertSame( 3, substr_count( $html, '(required)' ), 'Session, people and name.' );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );

		$_GET['date'] = 'not a date';
		ob_start();
		SEB_Manual_Booking::render();
		$this->assertStringContainsString( 'value="' . wp_date( 'Y-m-d' ) . '"', (string) ob_get_clean(), 'Today by default.' );
	}

	/**
	 * After a warning the form keeps the input and asks for the confirmation; after saving the
	 * booking is shown.
	 */
	public function test_process() {
		$this->book_online( '2030-01-10', 4 );
		$this->book_online( '2030-01-10', 4 );
		$post = array(
			'seb_event'      => (string) $this->event_id,
			'seb_date'       => '2030-01-10',
			'seb_time'       => '11:00',
			'seb_quantities' => array( 'adult' => '2' ),
			'seb_fields'     => array(
				'name'  => 'Phone <b>Customer</b>',
				'phone' => '03-0000-0000',
			),
		);

		$this->assertNull( SEB_Manual_Booking::process( $post ) );
		ob_start();
		SEB_Manual_Booking::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'name="seb_confirm_warning"', $html );
		$this->assertStringContainsString( 'value="03-0000-0000"', $html );
		$this->assertStringContainsString( '0 of 8 seats left', $html );

		SEB_Manual_Booking::reset();
		$this->assertNull(
			SEB_Manual_Booking::process(
				array(
					'seb_time'       => 'other',
					'seb_other_time' => '12:30',
				) + $post + $this->confirmation( $html )
			),
			'Another time after the confirmation.'
		);
		ob_start();
		SEB_Manual_Booking::render();
		$this->assertStringContainsString( 'This time is not in the schedule.', (string) ob_get_clean() );

		SEB_Manual_Booking::reset();
		$args = SEB_Manual_Booking::process( $post + $this->confirmation( $html ) );
		$this->assertSame( 'booking', $args['view'] );
		$this->assertSame( 'added', $args['seb_result'] );
		$booking = SEB_Booking::get( $args['id'] );
		$this->assertSame( 'Phone Customer', $booking['name'] );
		$this->assertSame( 'approved', $booking['status'] );
	}

	/**
	 * Only staff can submit, with a valid nonce.
	 */
	public function test_permission_and_nonce() {
		global $wpdb;

		$_GET                      = array( 'view' => SEB_Manual_Booking::VIEW );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'seb_event'      => (string) $this->event_id,
			'seb_date'       => '2030-01-10',
			'seb_time'       => '11:00',
			'seb_quantities' => array( 'adult' => '2' ),
			'seb_fields'     => array( 'name' => 'Phone Customer' ),
		);

		$count = static fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', SEB_Install::table_name( 'bookings' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Manual_Booking::NONCE_ACTION );
		SEB_Bookings_Page::handle_load();
		$this->assertSame( 0, $count() );

		wp_set_current_user( $this->staff_id );
		$_REQUEST['_wpnonce'] = 'wrong';
		try {
			SEB_Bookings_Page::handle_load();
			$this->fail( 'A wrong nonce must stop.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 0, $count() );
		}
	}

	/**
	 * The list links to the screen, and the booking shows how it was received.
	 */
	public function test_list_button_and_details() {
		$this->assertStringContainsString( 'view=add', SEB_Manual_Booking::url() );

		$result = seb_test_create_manual( $this->input(), $this->staff_id, false, $this->now() );
		$_GET   = array(
			'view'       => 'booking',
			'id'         => (string) $result['id'],
			'seb_result' => 'added',
		);
		ob_start();
		SEB_Bookings_Page::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'The booking was added as confirmed. No email was sent to the customer.', $html );
		$this->assertStringContainsString( 'Received through', $html );
		$this->assertStringContainsString( 'Added manually (', $html );
		$this->assertStringContainsString( get_userdata( $this->staff_id )->display_name, $html );

		$_GET = array();
		set_current_screen( 'dashboard' );
		ob_start();
		SEB_Bookings_Page::render();
		$list = (string) ob_get_clean();
		set_current_screen( 'front' );
		$this->assertStringContainsString( 'Add manually', $list );
		$this->assertStringContainsString( esc_url( SEB_Manual_Booking::url() ), $list );
	}
}
