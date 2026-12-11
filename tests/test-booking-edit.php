<?php
/**
 * Tests for changing the details of a booking from the bookings list.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Booking::update() and SEB_Booking_Edit.
 */
class SEB_Booking_Edit_Test extends WP_UnitTestCase {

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
				'post_title' => 'Harbor tour',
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
				'start_times' => '["11:00","14:00"]',
			)
		);
		$this->staff_id = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );
		wp_set_current_user( $this->staff_id );
		SEB_Settings::save( array( 'shop_phone' => '000-1111-2222' ) );
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox, the request and the screen state.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		SEB_Booking_Edit::reset();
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
	 * Adds a pending booking from the booking form and returns its ID.
	 *
	 * @param string $date   Date.
	 * @param int    $adults Adults.
	 * @param string $time   Start time.
	 * @return int
	 */
	private function book_online( string $date, int $adults, string $time = '11:00' ): int {
		global $wpdb;

		$number = SEB_Booking::create(
			array(
				'event'      => $this->event_id,
				'date'       => $date,
				'time'       => $time,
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
		reset_phpmailer_instance();

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE booking_number = %s', SEB_Install::table_name( 'bookings' ), $number ) );
	}

	/**
	 * Input that keeps everything of a booking, with some values changed.
	 *
	 * @param int                  $id      Booking ID.
	 * @param array<string, mixed> $changes Values to change; `fields` are merged with the answers.
	 * @return array<string, mixed>
	 */
	private function input( int $id, array $changes = array() ): array {
		$booking = SEB_Booking::get( $id );
		$fields  = array_merge( SEB_Booking_Edit::answers( $booking ), $changes['fields'] ?? array() );
		unset( $changes['fields'] );

		return array_merge(
			array(
				'event'      => $booking['event_id'],
				'date'       => $booking['event_date'],
				'time'       => $booking['start_time'],
				'quantities' => $booking['quantities'],
				'fields'     => $fields,
			),
			$changes
		);
	}

	/**
	 * Saves a change with the current version of the booking.
	 *
	 * @param int                    $id        Booking ID.
	 * @param array<string, mixed>   $changes   See input().
	 * @param bool                   $confirmed Whether the warning is confirmed.
	 * @param DateTimeImmutable|null $now       Current time; now() by default.
	 * @return array<string, mixed>|WP_Error
	 */
	private function update( int $id, array $changes, bool $confirmed = false, ?DateTimeImmutable $now = null ) {
		return SEB_Booking::update( $id, $this->input( $id, $changes ), SEB_Booking::version( SEB_Booking::get( $id ) ), $this->staff_id, $confirmed, $now ?? $this->now() );
	}

	/**
	 * Seats left in a session.
	 *
	 * @param string $date Date.
	 * @param string $time Start time.
	 * @return int
	 */
	private function remaining( string $date, string $time = '11:00' ): int {
		return SEB_Schedule::get_session( $this->event_id, $date, $time, $this->now() )['remaining'];
	}

	/**
	 * The people and the answers change; answers that are not on the staff form are kept, and who
	 * changed the booking and when is saved. Nothing else changes and no email is sent.
	 */
	public function test_changes_people_and_answers() {
		$id      = $this->book_online( '2027-01-20', 2 );
		$before  = SEB_Booking::get( $id );
		$changed = did_action( 'seb_booking_changed' );

		$result = $this->update(
			$id,
			array(
				'quantities' => array(
					'adult'  => 3,
					'infant' => 1,
				),
				'fields'     => array(
					'name' => 'Renamed Customer',
					'note' => 'Window seat',
				),
			)
		);

		$this->assertSame( array( 'rescheduled' => false ), $result );
		$after = SEB_Booking::get( $id );
		$this->assertSame( 'Renamed Customer', $after['name'] );
		$this->assertSame( 'Window seat', $after['note'] );
		$this->assertSame( 'online@example.com', $after['email'] );
		$this->assertSame( 4, $after['total_people'] );
		$this->assertSame( 3, $after['counted_people'] );
		$this->assertSame( 'pending', $after['status'] );
		$this->assertSame( $before['booking_number'], $after['booking_number'] );
		$this->assertSame( $this->staff_id, (int) $after['changed_by'] );
		$this->assertSame( '2027-01-05 10:00:00', $after['changed_at'] );
		$this->assertNull( $after['rescheduled_at'] );
		$this->assertSame( $before['updated_at'], $after['updated_at'], 'The status was not changed.' );
		$this->assertSame( $before['extra_fields'], $after['extra_fields'], 'The consent answer is kept.' );
		$this->assertSame( 5, $this->remaining( '2027-01-20' ) );

		$this->assertSame( $changed + 1, did_action( 'seb_booking_changed' ) );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );

		$this->assertSame(
			array(
				array( 'Number of people', 'Adult: 2', 'Adult: 3 / Infant: 1' ),
				array( 'Price', SEB_Booking::format_price( 2000 ), SEB_Booking::format_price( 3000 ) ),
				array( 'Full name', 'Online Customer', 'Renamed Customer' ),
				array( 'Remarks', '', 'Window seat' ),
			),
			SEB_Booking::changes( $before, $after )
		);
	}

	/**
	 * Moving the booking frees the old seats, uses the new ones and records when it was moved.
	 */
	public function test_reschedule() {
		$id = $this->book_online( '2027-01-20', 3 );

		$result = $this->update(
			$id,
			array(
				'date' => '2027-01-21',
				'time' => '14:00',
			)
		);

		$this->assertSame( array( 'rescheduled' => true ), $result );
		$booking = SEB_Booking::get( $id );
		$this->assertSame( '2027-01-21', $booking['event_date'] );
		$this->assertSame( '14:00', $booking['start_time'] );
		$this->assertSame( '2027-01-05 10:00:00', $booking['rescheduled_at'] );
		$this->assertSame( 8, $this->remaining( '2027-01-20' ) );
		$this->assertSame( 5, $this->remaining( '2027-01-21', '14:00' ) );

		$result = $this->update( $id, array( 'time' => '12:00' ), true );
		$this->assertSame( 'seb_unavailable', $result->get_error_code(), 'No session at 12:00, even when confirmed.' );

		$result = $this->update( $id, array( 'fields' => array( 'name' => ' ' ) ), true );
		$this->assertSame( 'seb_invalid', $result->get_error_code() );
		$this->assertSame( array( 'name' ), array_keys( $result->get_error_data()['fields'] ) );
	}

	/**
	 * A full session, a passed deadline or a closed day need the confirmation. In the same session the
	 * seats of the booking itself are free for it, and fewer people or other answers give no warning.
	 */
	public function test_warnings() {
		$id = $this->book_online( '2027-01-20', 1 );
		$this->book_online( '2027-01-20', 4 );
		$this->book_online( '2027-01-20', 3 );
		$this->assertSame( 0, $this->remaining( '2027-01-20' ) );

		$this->assertIsArray( $this->update( $id, array( 'fields' => array( 'note' => 'Allergy' ) ) ), 'Same people in a full session.' );

		$result = $this->update( $id, array( 'quantities' => array( 'adult' => 2 ) ) );
		$this->assertSame( 'seb_warning', $result->get_error_code() );
		$this->assertStringContainsString( 'Only 1 seat is left (capacity 8)', $result->get_error_message() );
		$this->assertSame( 1, SEB_Booking::get( $id )['counted_people'] );
		$this->assertIsArray( $this->update( $id, array( 'quantities' => array( 'adult' => 2 ) ), true ) );
		$this->assertSame( 2, SEB_Booking::get( $id )['counted_people'] );

		$this->assertIsArray( $this->update( $id, array( 'quantities' => array( 'adult' => 1 ) ) ), 'Fewer people.' );

		$result = $this->update( $id, array( 'date' => '2027-01-07' ) );
		$this->assertSame( 'seb_warning', $result->get_error_code(), 'The deadline (3 days before) has passed.' );
		$this->assertStringContainsString( 'has closed', $result->get_error_message() );

		SEB_Closures::add( '2027-01-25', null );
		$result = $this->update( $id, array( 'date' => '2027-01-25' ) );
		$this->assertStringContainsString( 'closed day', $result->get_error_message() );
		$this->assertIsArray( $this->update( $id, array( 'date' => '2027-01-25' ), true ) );
		$this->assertSame( '2027-01-25', SEB_Booking::get( $id )['event_date'] );
	}

	/**
	 * Only pending and confirmed bookings can be changed, and only from the version that was read.
	 */
	public function test_status_and_conflict() {
		$this->assertTrue( SEB_Booking::can_edit( 'pending' ) );
		$this->assertTrue( SEB_Booking::can_edit( 'approved' ) );
		$this->assertFalse( SEB_Booking::can_edit( 'declined' ) );
		$this->assertFalse( SEB_Booking::can_edit( 'cancelled' ) );

		$id      = $this->book_online( '2027-01-20', 2 );
		$version = SEB_Booking::version( SEB_Booking::get( $id ) );
		$input   = $this->input( $id, array( 'fields' => array( 'name' => 'First Change' ) ) );

		$this->assertIsArray( $this->update( $id, array( 'fields' => array( 'name' => 'Other Staff' ) ) ) );
		$result = SEB_Booking::update( $id, $input, $version, $this->staff_id, true, $this->now() );
		$this->assertSame( 'seb_changed', $result->get_error_code() );
		$this->assertSame( 'Other Staff', SEB_Booking::get( $id )['name'] );

		$version = SEB_Booking::version( SEB_Booking::get( $id ) );
		$this->assertIsArray( SEB_Booking::change_status( $id, 'approved' ) );
		$result = SEB_Booking::update( $id, $input, $version, $this->staff_id, true, $this->now() );
		$this->assertSame( 'seb_changed', $result->get_error_code(), 'Approved in the meantime.' );

		$this->assertIsArray( $this->update( $id, array(), false ), 'Saving without any difference works.' );

		SEB_Booking::change_status( $id, 'cancelled' );
		$result = $this->update( $id, array( 'fields' => array( 'name' => 'Too Late' ) ), true );
		$this->assertSame( 'seb_status', $result->get_error_code() );
		$this->assertSame( 'seb_not_found', SEB_Booking::update( 999999, $input, $version, $this->staff_id )->get_error_code() );
	}

	/**
	 * A booking keeps its event when the event no longer takes bookings, but cannot move to such an
	 * event.
	 */
	public function test_event_that_no_longer_takes_bookings() {
		$id = $this->book_online( '2027-01-20', 2 );
		wp_update_post(
			array(
				'ID'          => $this->event_id,
				'post_status' => 'private',
			)
		);

		$this->assertIsArray( $this->update( $id, array( 'fields' => array( 'phone' => '090-2222-3333' ) ) ) );
		$this->assertSame( '090-2222-3333', SEB_Booking::get( $id )['phone'] );

		$draft = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 'seb_unavailable', $this->update( $id, array( 'event' => $draft ), true )->get_error_code() );
	}

	/**
	 * After the booking is moved, the reminder is sent for the new date even if one was sent before.
	 * A booking moved to tomorrow after the reminder hour gets no reminder.
	 */
	public function test_reminder_after_reschedule() {
		global $wpdb;

		$result = SEB_Booking::create_manual(
			array(
				'event'      => $this->event_id,
				'date'       => '2027-01-06',
				'time'       => '11:00',
				'quantities' => array( 'adult' => 2 ),
				'fields'     => array(
					'name'  => 'Phone Customer',
					'email' => 'phone@example.com',
				),
			),
			$this->staff_id,
			true,
			new DateTimeImmutable( '2027-01-04 09:00', wp_timezone() )
		);

		$id = $result['id'];
		SEB_Settings::save( SEB_Settings::sanitize( array( 'reminder' => '1' ) )['values'] );
		$this->assertSame( 1, SEB_Cron::send_reminders( $this->now() ) );
		$wpdb->update( SEB_Install::table_name( 'mail_log' ), array( 'sent_at' => '2027-01-05 10:00:00' ), array( 'booking_id' => $id ) );

		$this->assertIsArray( $this->update( $id, array( 'date' => '2027-01-09' ), true, new DateTimeImmutable( '2027-01-05 15:00', wp_timezone() ) ) );
		$this->assertSame( array(), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-07 12:00', wp_timezone() ) ) );
		$this->assertSame( array( $id ), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-08 12:00', wp_timezone() ) ), 'The old reminder does not count.' );

		$this->assertIsArray( $this->update( $id, array( 'date' => '2027-01-10' ), true, new DateTimeImmutable( '2027-01-09 11:00', wp_timezone() ) ) );
		$this->assertSame( array(), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-09 12:00', wp_timezone() ) ), 'Moved after the reminder hour.' );
	}

	/**
	 * The notice to the customer is sent only when chosen and with an email address, with the message.
	 */
	public function test_process_and_mail() {
		$id   = $this->book_online( '2030-01-10', 2 );
		$post = array(
			'seb_event'      => (string) $this->event_id,
			'seb_date'       => '2030-01-11',
			'seb_time'       => '11:00',
			'seb_quantities' => array( 'adult' => '2' ),
			'seb_fields'     => SEB_Booking_Edit::answers( SEB_Booking::get( $id ) ),
			'seb_version'    => SEB_Booking::version( SEB_Booking::get( $id ) ),
			'seb_send'       => '1',
			'seb_message'    => 'See you on the new day.',
		);

		$this->assertNull( SEB_Booking_Edit::process( $id, $post ), 'Without seb_save only the preview is made.' );
		$this->assertSame( '2030-01-10', SEB_Booking::get( $id )['event_date'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );

		$args = SEB_Booking_Edit::process( $id, $post + array( 'seb_save' => '1' ) );
		$this->assertSame( 'changed', $args['seb_result'] );
		$this->assertSame( 'sent', $args['seb_mail'] );
		$this->assertSame( '2030-01-11', SEB_Booking::get( $id )['event_date'] );
		$mail = tests_retrieve_phpmailer_instance()->get_sent( 0 );
		$this->assertSame( 'online@example.com', tests_retrieve_phpmailer_instance()->get_recipient( 'to', 0 )->address );
		$this->assertStringContainsString( 'Your booking has been changed', $mail->subject );
		$this->assertStringContainsString( 'See you on the new day.', $mail->body );
		$this->assertStringNotContainsString( 'confirmed', $mail->body );
		$this->assertContains( 'changed', array_column( SEB_Mailer::get_log( $id ), 'mail_type' ) );

		reset_phpmailer_instance();
		$post['seb_version'] = SEB_Booking::version( SEB_Booking::get( $id ) );
		unset( $post['seb_send'] );
		$this->assertSame( 'none', SEB_Booking_Edit::process( $id, $post + array( 'seb_save' => '1' ) )['seb_mail'] );

		$post['seb_version']         = SEB_Booking::version( SEB_Booking::get( $id ) );
		$post['seb_send']            = '1';
		$post['seb_fields']['email'] = '';
		$this->assertSame( 'none', SEB_Booking_Edit::process( $id, $post + array( 'seb_save' => '1' ) )['seb_mail'], 'No address.' );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * The screen is filled in with the booking, marks its session, and shows the changes and the email
	 * after "Update the preview". A saved version that is out of date is shown again.
	 */
	public function test_screen() {
		$id   = $this->book_online( '2030-01-10', 2 );
		$_GET = array(
			'view' => SEB_Booking_Edit::VIEW,
			'id'   => (string) $id,
		);
		ob_start();
		SEB_Booking_Edit::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'value="2030-01-10"', $html );
		$this->assertStringContainsString( 'name="seb_time" value="11:00"  checked=\'checked\'', $html );
		$this->assertStringContainsString( 'Current session of this booking', $html );
		$this->assertStringContainsString( 'name="seb_quantities[adult]" value="2"', $html );
		$this->assertStringContainsString( 'value="Online Customer"', $html );
		$this->assertStringContainsString( 'name="seb_send" value="1"  checked=\'checked\'', $html );
		$this->assertStringContainsString( 'name="seb_version"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'name="id" value="' . $id . '"', $html, 'The picker keeps the booking.' );

		$post = array(
			'seb_event'      => (string) $this->event_id,
			'seb_date'       => '2030-01-10',
			'seb_time'       => '14:00',
			'seb_quantities' => array( 'adult' => '2' ),
			'seb_fields'     => SEB_Booking_Edit::answers( SEB_Booking::get( $id ) ),
			'seb_version'    => SEB_Booking::version( SEB_Booking::get( $id ) ),
			'seb_send'       => '1',
		);
		SEB_Booking_Edit::process( $id, $post );
		ob_start();
		SEB_Booking_Edit::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'seb-edit-changes', $html );
		$this->assertStringContainsString( 'Date and time', $html );
		$this->assertStringContainsString( 'Email preview', $html );
		$this->assertStringContainsString( 'Your booking has been changed', $html );
		$this->assertStringContainsString( 'name="seb_time" value="14:00"  checked=\'checked\'', $html );

		SEB_Booking_Edit::reset();
		$this->update( $id, array( 'fields' => array( 'name' => 'Other Staff' ) ) );
		$this->assertNull( SEB_Booking_Edit::process( $id, $post + array( 'seb_save' => '1' ) ) );
		ob_start();
		SEB_Booking_Edit::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Someone else changed this booking first.', $html );
		$this->assertStringContainsString( 'Other Staff', $html, 'The changes are shown against the current booking.' );
		$this->assertStringContainsString( 'value="' . SEB_Booking::version( SEB_Booking::get( $id ) ) . '"', $html );

		SEB_Booking_Edit::reset();
		SEB_Booking::change_status( $id, 'declined' );
		ob_start();
		SEB_Booking_Edit::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Only pending and confirmed bookings can be changed.', $html );
		$this->assertStringNotContainsString( 'seb_version', $html );
	}

	/**
	 * The booking shows the button while it can be changed, the result and who changed it.
	 */
	public function test_booking_details() {
		$id = $this->book_online( '2030-01-10', 2 );
		$this->update( $id, array( 'fields' => array( 'name' => 'Renamed Customer' ) ) );
		$_GET = array(
			'view'       => 'booking',
			'id'         => (string) $id,
			'seb_result' => 'changed',
			'seb_mail'   => 'none',
		);
		ob_start();
		SEB_Bookings_Page::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'The booking was changed. No email was sent to the customer.', $html );
		$this->assertStringContainsString( 'Change the booking', $html );
		$this->assertStringContainsString( esc_url( SEB_Booking_Edit::url( $id ) ), $html );
		$this->assertStringContainsString( 'Details changed', $html );
		$this->assertStringContainsString( get_userdata( $this->staff_id )->display_name, $html );

		SEB_Booking::change_status( $id, 'declined' );
		$_GET = array(
			'view' => 'booking',
			'id'   => (string) $id,
		);
		ob_start();
		SEB_Bookings_Page::render();
		$this->assertStringNotContainsString( 'Change the booking', (string) ob_get_clean() );
	}

	/**
	 * Only staff can submit, with the nonce of the booking.
	 */
	public function test_permission_and_nonce() {
		$id                        = $this->book_online( '2030-01-10', 2 );
		$_GET                      = array(
			'view' => SEB_Booking_Edit::VIEW,
			'id'   => (string) $id,
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'seb_event'      => (string) $this->event_id,
			'seb_date'       => '2030-01-10',
			'seb_time'       => '11:00',
			'seb_quantities' => array( 'adult' => '2' ),
			'seb_fields'     => array( 'name' => 'Intruder' ),
			'seb_version'    => SEB_Booking::version( SEB_Booking::get( $id ) ),
			'seb_save'       => '1',
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Booking_Edit::nonce_action( $id ) );
		SEB_Bookings_Page::handle_load();
		$this->assertSame( 'Online Customer', SEB_Booking::get( $id )['name'] );

		wp_set_current_user( $this->staff_id );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Booking_Edit::nonce_action( $id + 1 ) );
		try {
			SEB_Bookings_Page::handle_load();
			$this->fail( 'The nonce of another booking must stop.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Online Customer', SEB_Booking::get( $id )['name'] );
		}
	}
}
