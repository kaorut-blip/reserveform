<?php
/**
 * Tests for the mail log and resending.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Mailer::get_log(), resend(), failed_booking_ids() and SEB_Bookings_Page::process_resend().
 */
class SEB_Mail_Log_Test extends WP_UnitTestCase {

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
				'capacity'        => 20,
				'max_per_booking' => 8,
				'categories'      => array(
					array(
						'key'    => 'adult',
						'label'  => 'Adult',
						'price'  => 1000,
						'counts' => true,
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
		SEB_Settings::save(
			array(
				'shop_phone' => '000-1111-2222',
				'notify_to'  => array( 'staff1@example.com', 'staff2@example.com' ),
			)
		);
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Makes a booking and returns its ID.
	 *
	 * @return int
	 */
	private function book(): int {
		global $wpdb;

		$number = SEB_Booking::create(
			array(
				'event'      => $this->event_id,
				'date'       => '2027-01-10',
				'time'       => '11:00',
				'quantities' => array( 'adult' => 2 ),
				'fields'     => array(
					'name'      => 'Test User',
					'name_kana' => 'Test',
					'email'     => 'customer@example.com',
					'phone'     => '000-0000-0000',
					'note'      => '',
					'agree'     => '1',
				),
			),
			new DateTimeImmutable( '2027-01-05 10:00', wp_timezone() )
		);
		$this->assertIsString( $number );

		$table = SEB_Install::table_name( 'bookings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test table name.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE booking_number = %s", $number ) );
	}

	/**
	 * Lets wp_mail() fail for some addresses.
	 *
	 * @param string[] $addresses Addresses that fail.
	 * @return callable The filter, to remove it later.
	 */
	private function fail_for( array $addresses ): callable {
		$filter = static function ( $result, $atts ) use ( $addresses ) {
			if ( in_array( $atts['to'], $addresses, true ) ) {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Could not connect.' ) );
				return false;
			}
			return $result;
		};
		add_filter( 'pre_wp_mail', $filter, 10, 2 );

		return $filter;
	}

	/**
	 * The log lists every email with its result; the staff message is kept.
	 */
	public function test_log() {
		$id = $this->book();
		SEB_Booking::change_status( $id, 'approved', "Bring a hat.\nThanks." );

		$log = SEB_Mailer::get_log( $id );
		$this->assertSame( array( 'received', 'notify', 'notify', 'approved' ), array_column( $log, 'mail_type' ) );
		$this->assertSame( array( 'customer@example.com', 'staff1@example.com', 'staff2@example.com', 'customer@example.com' ), array_column( $log, 'recipient' ) );
		$this->assertSame( array( null, null, null, "Bring a hat.\nThanks." ), array_column( $log, 'message' ) );
		$this->assertSame( array( false, false, false, false ), array_column( $log, 'resent' ) );
		$this->assertSame( array(), SEB_Mailer::get_log( $id + 1000 ) );
	}

	/**
	 * A failed email is sent again to the same address only, with the same message.
	 */
	public function test_resend() {
		$filter = $this->fail_for( array( 'customer@example.com', 'staff2@example.com' ) );
		$id     = $this->book();
		SEB_Booking::change_status( $id, 'approved', 'Bring a hat.' );
		remove_filter( 'pre_wp_mail', $filter );

		$this->assertSame( array( $id ), SEB_Mailer::failed_booking_ids( array( $id, $id + 1000 ) ) );
		$log    = SEB_Mailer::get_log( $id );
		$failed = array_values( array_filter( $log, static fn( $row ) => 'failed' === $row['result'] ) );
		$this->assertCount( 3, $failed );
		$this->assertSame( 'Could not connect.', $failed[0]['error_message'] );

		reset_phpmailer_instance();
		$approved = $failed[2];
		$this->assertSame( 'approved', $approved['mail_type'] );
		$this->assertTrue( SEB_Mailer::resend( $approved['id'], $id ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'customer@example.com', $mailer->get_recipient( 'to', 0 )->address );
		$this->assertStringContainsString( 'Bring a hat.', $mailer->get_sent( 0 )->body );
		$this->assertFalse( $mailer->get_sent( 1 ), 'Only the failed address gets the email.' );

		$log = SEB_Mailer::get_log( $id );
		$this->assertTrue( $log[ array_search( $approved['id'], array_column( $log, 'id' ), true ) ]['resent'] );
		$this->assertSame( array( $id ), SEB_Mailer::failed_booking_ids( array( $id ) ), 'Two emails have still not been sent.' );

		foreach ( array_slice( $failed, 0, 2 ) as $row ) {
			$this->assertTrue( SEB_Mailer::resend( $row['id'], $id ) );
		}
		$this->assertSame( array(), SEB_Mailer::failed_booking_ids( array( $id ) ) );
	}

	/**
	 * Sent emails, unknown rows and rows of other bookings cannot be resent.
	 */
	public function test_resend_rejects_other_rows() {
		$id    = $this->book();
		$other = $this->book();
		$log   = SEB_Mailer::get_log( $id );

		$this->assertWPError( SEB_Mailer::resend( $log[0]['id'], $id ), 'Already sent.' );
		$this->assertWPError( SEB_Mailer::resend( $log[0]['id'] + 1000, $id ) );

		$filter = $this->fail_for( array( 'customer@example.com' ) );
		SEB_Booking::change_status( $id, 'declined' );
		remove_filter( 'pre_wp_mail', $filter );
		$log    = SEB_Mailer::get_log( $id );
		$failed = end( $log );
		$this->assertWPError( SEB_Mailer::resend( $failed['id'], $other ), 'The row belongs to another booking.' );
		$this->assertSame( array( $id ), SEB_Mailer::failed_booking_ids( array( $id, $other ) ) );
	}

	/**
	 * The resend button result is turned into redirect arguments.
	 */
	public function test_process_resend() {
		$id     = $this->book();
		$filter = $this->fail_for( array( 'customer@example.com' ) );
		SEB_Booking::change_status( $id, 'approved' );
		$log    = SEB_Mailer::get_log( $id );
		$failed = end( $log );

		$this->assertSame(
			array(
				'view'       => 'booking',
				'id'         => $id,
				'seb_resent' => 'failed',
			),
			SEB_Bookings_Page::process_resend( $failed['id'], $id )
		);
		remove_filter( 'pre_wp_mail', $filter );

		$this->assertSame( 'sent', SEB_Bookings_Page::process_resend( $failed['id'], $id )['seb_resent'] );
		$this->assertSame( 'invalid', SEB_Bookings_Page::process_resend( $log[0]['id'], $id )['seb_resent'] );
	}

	/**
	 * A failed reminder can be sent again only on the day before the event (site time), while the
	 * booking is confirmed. Other emails keep their rule.
	 */
	public function test_reminder_resend_window() {
		$id = $this->book();
		SEB_Booking::change_status( $id, 'approved' );
		$reminder = $this->failed_reminder( $id );

		$at = static fn( string $time ) => new DateTimeImmutable( $time, wp_timezone() );
		foreach ( array( '2027-01-08 23:59', '2027-01-10 00:00', '2027-01-10 11:00' ) as $time ) {
			$this->assertFalse( $this->log_row( $id, $reminder, $at( $time ) )['resendable'], $time );
			$this->assertWPError( SEB_Mailer::resend( $reminder, $id, $at( $time ) ), $time );
		}
		$this->assertWPError( SEB_Mailer::resend( $reminder, $id, new DateTimeImmutable( '2027-01-09 15:00', new DateTimeZone( 'UTC' ) ) ), 'Midnight of the event day in Tokyo.' );
		$this->assertTrue( $this->log_row( $id, $reminder, $at( '2027-01-09 00:00' ) )['resendable'] );
		$this->assertTrue( $this->log_row( $id, $reminder, $at( '2027-01-09 23:59' ) )['resendable'] );

		reset_phpmailer_instance();
		$this->assertTrue( SEB_Mailer::resend( $reminder, $id, $at( '2027-01-09 08:00' ) ) );
		$this->assertSame( 'customer@example.com', tests_retrieve_phpmailer_instance()->get_recipient( 'to', 0 )->address );

		$filter = $this->fail_for( array( 'customer@example.com' ) );
		SEB_Booking::change_status( $id, 'cancelled' );
		remove_filter( 'pre_wp_mail', $filter );
		$this->assertWPError( SEB_Mailer::resend( $reminder, $id, $at( '2027-01-09 12:00' ) ), 'Cancelled.' );

		$log       = SEB_Mailer::get_log( $id, $at( '2027-01-11 09:00' ) );
		$cancelled = end( $log );
		$this->assertSame( 'cancelled', $cancelled['mail_type'] );
		$this->assertTrue( $cancelled['resendable'], 'Other emails can be sent again after the event day.' );
		$this->assertTrue( SEB_Mailer::resend( $cancelled['id'], $id, $at( '2027-01-11 09:00' ) ) );
	}

	/**
	 * The screen shows the button only on the day before the event, and an old screen's request is
	 * refused.
	 */
	public function test_reminder_resend_on_screen() {
		global $wpdb;

		$id = $this->book();
		SEB_Booking::change_status( $id, 'approved' );
		$reminder = $this->failed_reminder( $id );
		$table    = SEB_Install::table_name( 'bookings' );
		$today    = new DateTimeImmutable( 'now', wp_timezone() );

		$wpdb->update( $table, array( 'event_date' => $today->format( 'Y-m-d' ) ), array( 'id' => $id ) );
		$html = $this->mail_log_html( $id );
		$this->assertStringNotContainsString( 'name="seb_resend"', $html );
		$this->assertStringContainsString( 'A reminder can be sent again only on the day before the event', $html );
		$this->assertSame( 'invalid', SEB_Bookings_Page::process_resend( $reminder, $id )['seb_resent'] );

		$wpdb->update( $table, array( 'event_date' => $today->modify( '+1 day' )->format( 'Y-m-d' ) ), array( 'id' => $id ) );
		$html = $this->mail_log_html( $id );
		$this->assertStringContainsString( 'name="seb_resend" value="' . $reminder . '"', $html );
		$this->assertStringNotContainsString( 'A reminder can be sent again only', $html );
		$this->assertSame( 'sent', SEB_Bookings_Page::process_resend( $reminder, $id )['seb_resent'] );
	}

	/**
	 * Sends the reminder of a booking so that it fails.
	 *
	 * @param int $id Booking ID.
	 * @return int Log row of the failed reminder.
	 */
	private function failed_reminder( int $id ): int {
		$filter = $this->fail_for( array( 'customer@example.com' ) );
		$this->assertFalse( SEB_Mailer::send( $id, 'reminder' ) );
		remove_filter( 'pre_wp_mail', $filter );

		$log = SEB_Mailer::get_log( $id );
		$row = end( $log );
		$this->assertSame( array( 'reminder', 'failed' ), array( $row['mail_type'], $row['result'] ) );

		return $row['id'];
	}

	/**
	 * One row of the mail log.
	 *
	 * @param int               $id     Booking ID.
	 * @param int               $log_id Log row.
	 * @param DateTimeImmutable $now    Current time.
	 * @return array<string, mixed>
	 */
	private function log_row( int $id, int $log_id, DateTimeImmutable $now ): array {
		$log = SEB_Mailer::get_log( $id, $now );

		return $log[ array_search( $log_id, array_column( $log, 'id' ), true ) ];
	}

	/**
	 * HTML of the emails section of the booking screen.
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	private function mail_log_html( int $id ): string {
		ob_start();
		( new ReflectionMethod( 'SEB_Bookings_Page', 'render_mail_log' ) )->invoke( null, SEB_Booking::get( $id ) );

		return (string) ob_get_clean();
	}

	/**
	 * Without IDs there is nothing to check.
	 */
	public function test_failed_booking_ids_without_ids() {
		$this->assertSame( array(), SEB_Mailer::failed_booking_ids( array() ) );
	}
}
