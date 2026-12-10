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

		$result = SEB_Booking::create_manual( $this->input( array( 'quantities' => $people ) ), $this->staff_id, false, $this->now() );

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
		$result = SEB_Booking::create_manual( $this->input( array( 'fields' => $fields ) ), $this->staff_id, false, $this->now() );
		$this->assertWPError( $result );
		$this->assertSame( array( 'email' ), array_keys( $result->get_error_data()['fields'] ) );

		$fields['email'] = 'phone@example.com';
		$result          = SEB_Booking::create_manual( $this->input( array( 'fields' => $fields ) ), $this->staff_id, false, $this->now() );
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
		$result = SEB_Booking::create_manual(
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

		$result = SEB_Booking::create_manual( $this->input( array( 'time' => '' ) ), $this->staff_id, true, $this->now() );
		$this->assertSame( array( 'time' ), array_keys( $result->get_error_data()['fields'] ) );

		$result = SEB_Booking::create_manual( $this->input( array( 'time' => '12:00' ) ), $this->staff_id, true, $this->now() );
		$this->assertSame( 'seb_unavailable', $result->get_error_code(), 'No session at 12:00, even when confirmed.' );

		$draft  = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$result = SEB_Booking::create_manual( $this->input( array( 'event' => $draft ) ), $this->staff_id, true, $this->now() );
		$this->assertSame( 'seb_unavailable', $result->get_error_code() );
	}

	/**
	 * Too few seats, a passed deadline and a closed day need the confirmation of the staff member.
	 */
	public function test_warnings_need_a_confirmation() {
		$this->book_online( '2027-01-20', 4 );
		$this->book_online( '2027-01-20', 3 );

		$result = SEB_Booking::create_manual( $this->input(), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'Only 1 seat is left (capacity 8)', $result->get_error_message() );

		$result = SEB_Booking::create_manual( $this->input(), $this->staff_id, true, $this->now() );
		$this->assertIsArray( $result );
		$this->assertSame( 0, SEB_Schedule::get_session( $this->event_id, '2027-01-20', '11:00', $this->now() )['remaining'] );

		$result = SEB_Booking::create_manual( $this->input( array( 'date' => '2027-01-07' ) ), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code(), 'The deadline (3 days before) has passed.' );
		$this->assertStringContainsString( 'has closed', $result->get_error_message() );

		SEB_Closures::add( '2027-01-25', null );
		$result = SEB_Booking::create_manual( $this->input( array( 'date' => '2027-01-25' ) ), $this->staff_id, false, $this->now() );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'closed day', $result->get_error_message() );
		$this->assertIsArray( SEB_Booking::create_manual( $this->input( array( 'date' => '2027-01-25' ) ), $this->staff_id, true, $this->now() ) );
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
		$args = SEB_Manual_Booking::process( $post + array( 'seb_confirm_warning' => '1' ) );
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

		$result = SEB_Booking::create_manual( $this->input(), $this->staff_id, false, $this->now() );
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
