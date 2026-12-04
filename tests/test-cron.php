<?php
/**
 * Tests for the scheduled tasks.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Cron: the notice for bookings still pending after 24 hours.
 */
class SEB_Cron_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Time used as "now".
	 *
	 * @var DateTimeImmutable
	 */
	private $now;

	/**
	 * Creates the event and the settings.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->now      = new DateTimeImmutable( '2027-01-06 12:00', wp_timezone() );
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
				'deadline_days'   => 0,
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
				'notify_to'  => array( 'shop@example.com' ),
			)
		);
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox and removes the schedule.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		SEB_Cron::unschedule();
		parent::tear_down();
	}

	/**
	 * Makes a booking received at the given time and returns its ID.
	 *
	 * @param string $date     Session date.
	 * @param string $received When the booking was received, Y-m-d H:i.
	 * @return int
	 */
	private function book( string $date, string $received ): int {
		global $wpdb;

		$number = SEB_Booking::create(
			array(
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
			),
			new DateTimeImmutable( $received, wp_timezone() )
		);
		$this->assertIsString( $number );
		reset_phpmailer_instance();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test lookup.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE booking_number = %s', SEB_Install::table_name( 'bookings' ), $number ) );
	}

	/**
	 * Only bookings pending for 24 hours or more, with a date from today, are notified.
	 */
	public function test_pending_to_notify() {
		$today    = $this->book( '2027-01-06', '2027-01-05 09:00' );
		$day_old  = $this->book( '2027-01-10', '2027-01-05 11:00' );
		$boundary = $this->book( '2027-01-10', '2027-01-05 12:00' );
		$this->book( '2027-01-10', '2027-01-05 12:01' );
		$this->book( '2027-01-05', '2027-01-04 09:00' );
		$approved = $this->book( '2027-01-10', '2027-01-04 10:00' );
		SEB_Booking::change_status( $approved, 'approved' );
		$declined = $this->book( '2027-01-10', '2027-01-04 10:00' );
		SEB_Booking::change_status( $declined, 'declined' );

		$this->assertSame( array( $today, $day_old, $boundary ), SEB_Cron::pending_to_notify( $this->now ) );
	}

	/**
	 * The notice goes to the shop once per booking, with a link to the booking.
	 */
	public function test_send_once() {
		$id = $this->book( '2027-01-10', '2027-01-05 11:00' );

		$this->assertSame( 1, SEB_Cron::send_pending_notices( $this->now ) );
		$mailer = tests_retrieve_phpmailer_instance();
		$mail   = $mailer->get_sent( 0 );
		$this->assertSame( 'shop@example.com', $mailer->get_recipient( 'to', 0 )->address );
		$this->assertStringContainsString( 'Still pending after 24 hours: Test tour', $mail->subject );
		$this->assertStringContainsString( 'Reply-To: customer@example.com', $mail->header );
		$this->assertStringContainsString( 'admin-post.php?action=seb_open_booking&id=' . $id, $mail->body );
		$this->assertFalse( $mailer->get_sent( 1 ) );
		$this->assertContains( 'pending', array_column( SEB_Mailer::get_log( $id ), 'mail_type' ) );

		reset_phpmailer_instance();
		$this->assertSame( 0, SEB_Cron::send_pending_notices( $this->now->modify( '+1 day' ) ), 'Sent only once.' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ) );
	}

	/**
	 * Approves a booking at the given time.
	 *
	 * @param int    $id       Booking ID.
	 * @param string $approved When it was approved, Y-m-d H:i.
	 * @return void
	 */
	private function approve( int $id, string $approved ) {
		$this->assertIsArray( SEB_Booking::change_status( $id, 'approved', '', 0, new DateTimeImmutable( $approved, wp_timezone() ) ) );
		reset_phpmailer_instance();
	}

	/**
	 * Reminders go to bookings for tomorrow that were confirmed before the reminder hour.
	 */
	public function test_reminders_to_send() {
		$early = $this->book( '2027-01-07', '2027-01-04 09:00' );
		$this->approve( $early, '2027-01-05 09:00' );
		$just_before = $this->book( '2027-01-07', '2027-01-05 09:00' );
		$this->approve( $just_before, '2027-01-06 09:59' );
		$at_hour = $this->book( '2027-01-07', '2027-01-05 09:00' );
		$this->approve( $at_hour, '2027-01-06 10:00' );
		$this->book( '2027-01-07', '2027-01-05 09:00' );
		$later = $this->book( '2027-01-08', '2027-01-04 09:00' );
		$this->approve( $later, '2027-01-05 09:00' );
		$today = $this->book( '2027-01-06', '2027-01-04 09:00' );
		$this->approve( $today, '2027-01-05 09:00' );
		$cancelled = $this->book( '2027-01-07', '2027-01-04 09:00' );
		$this->approve( $cancelled, '2027-01-05 09:00' );
		SEB_Booking::change_status( $cancelled, 'cancelled' );

		$this->assertSame( array( $early, $just_before ), SEB_Cron::reminders_to_send( $this->now ), 'At the hour, the booking confirmed at that time is left out.' );
		$this->assertSame( array(), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-06 09:59', wp_timezone() ) ), 'Not before the hour.' );
		$this->assertSame( array( $early, $just_before ), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-06 23:59', wp_timezone() ) ) );
		$this->assertSame( array( $later ), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-07 10:00', wp_timezone() ) ), 'Not on the day itself.' );

		SEB_Settings::save( SEB_Settings::sanitize( array( 'reminder_hour' => '13' ) )['values'] );
		$this->assertSame( 13, SEB_Settings::get()['reminder_hour'] );
		$this->assertSame( array(), SEB_Cron::reminders_to_send( $this->now ) );
		$this->assertSame( array( $early, $just_before, $at_hour ), SEB_Cron::reminders_to_send( new DateTimeImmutable( '2027-01-06 13:00', wp_timezone() ) ) );

		SEB_Settings::save( SEB_Settings::sanitize( array( 'reminder_hour' => '24' ) )['values'] );
		$this->assertSame( 13, SEB_Settings::get()['reminder_hour'], 'A wrong hour is ignored.' );
	}

	/**
	 * The reminder is off at first, and goes to the customer once per booking.
	 */
	public function test_send_reminder_once() {
		$id = $this->book( '2027-01-07', '2027-01-04 09:00' );
		$this->approve( $id, '2027-01-05 09:00' );

		$this->assertFalse( SEB_Settings::get()['reminder'] );
		$this->assertSame( 0, SEB_Cron::send_reminders( $this->now ), 'Off at first.' );

		SEB_Settings::save( SEB_Settings::sanitize( array( 'reminder' => '1' ) )['values'] );
		$this->assertSame( 1, SEB_Cron::send_reminders( $this->now ) );
		$mailer = tests_retrieve_phpmailer_instance();
		$mail   = $mailer->get_sent( 0 );
		$this->assertSame( 'customer@example.com', $mailer->get_recipient( 'to', 0 )->address );
		$this->assertStringContainsString( 'Reminder: your booking tomorrow', $mail->subject );
		$this->assertStringContainsString( 'Test tour', $mail->body );
		$this->assertStringContainsString( '000-1111-2222', $mail->body );
		$this->assertFalse( $mailer->get_sent( 1 ) );
		$this->assertContains( 'reminder', array_column( SEB_Mailer::get_log( $id ), 'mail_type' ) );

		reset_phpmailer_instance();
		$this->assertSame( 0, SEB_Cron::send_reminders( $this->now->modify( '+1 hour' ) ), 'Sent only once.' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ) );
	}

	/**
	 * Nothing is sent when the setting is off, or while another run holds the lock.
	 */
	public function test_setting_and_lock() {
		$this->book( '2027-01-10', '2027-01-05 11:00' );

		SEB_Settings::save( SEB_Settings::sanitize( array( 'pending_notice' => '0' ) )['values'] );
		$this->assertFalse( SEB_Settings::get()['pending_notice'] );
		$this->assertSame( 0, SEB_Cron::send_pending_notices( $this->now ) );

		SEB_Settings::save( SEB_Settings::sanitize( array( 'pending_notice' => '1' ) )['values'] );
		$this->assertTrue( SEB_Settings::get()['pending_notice'] );
		$this->assertArrayNotHasKey( 'pending_notice', SEB_Settings::sanitize( array() )['values'], 'Missing means keep.' );

		$other = $this->other_connection();
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', SEB_Cron::lock_name() ) ) );
		SEB_Cron::run( $this->now );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ), 'Not while another process holds the lock.' );

		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', SEB_Cron::lock_name() ) );
		SEB_Cron::run( $this->now );
		$this->assertNotFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 1 ) );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', SEB_Cron::lock_name() ) ), 'Released after the run.' );

		reset_phpmailer_instance();
		SEB_Cron::run( $this->now );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ), 'Not sent twice.' );
		$other->close();
	}

	/**
	 * The lock is released when sending fails with an error.
	 */
	public function test_lock_released_after_error() {
		$this->book( '2027-01-10', '2027-01-05 11:00' );
		$fail = static function () {
			throw new RuntimeException( 'Mail server stopped.' );
		};
		add_filter( 'pre_wp_mail', $fail );
		try {
			SEB_Cron::run( $this->now );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Mail server stopped.', $e->getMessage() );
		}
		remove_filter( 'pre_wp_mail', $fail );

		$other = $this->other_connection();
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', SEB_Cron::lock_name() ) ) );
		$other->close();
	}

	/**
	 * Each booking is checked again just before sending.
	 */
	public function test_checked_again_before_sending() {
		$first  = $this->book( '2027-01-10', '2027-01-05 09:00' );
		$second = $this->book( '2027-01-10', '2027-01-05 10:00' );
		$this->assertSame( array( $first ), SEB_Cron::pending_to_notify( $this->now, $first ) );
		$this->assertSame( array( $first, $second ), SEB_Cron::pending_to_notify( $this->now ) );

		// Staff approve the second booking while the first notice is being sent.
		$done    = false;
		$approve = static function ( $value ) use ( $second, &$done ) {
			if ( ! $done ) {
				$done = true;
				SEB_Booking::change_status( $second, 'approved' );
			}
			return $value;
		};
		add_filter( 'pre_wp_mail', $approve );
		$this->assertSame( 1, SEB_Cron::send_pending_notices( $this->now ) );
		remove_filter( 'pre_wp_mail', $approve );
		$this->assertContains( 'pending', array_column( SEB_Mailer::get_log( $first ), 'mail_type' ) );
		$this->assertNotContains( 'pending', array_column( SEB_Mailer::get_log( $second ), 'mail_type' ) );

		$day_before = new DateTimeImmutable( '2027-01-09 10:00', wp_timezone() );
		$this->assertSame( array( $second ), SEB_Cron::reminders_to_send( $day_before, $second ) );
		SEB_Booking::change_status( $second, 'cancelled' );
		$this->assertSame( array(), SEB_Cron::reminders_to_send( $day_before, $second ) );
	}

	/**
	 * A second connection to the database, as another PHP process would have.
	 *
	 * @return wpdb
	 */
	private function other_connection(): wpdb {
		return new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	}

	/**
	 * The task is scheduled every hour and removed on deactivation.
	 */
	public function test_schedule() {
		SEB_Cron::unschedule();
		SEB_Cron::schedule();
		$this->assertIsInt( wp_next_scheduled( SEB_Cron::HOOK ) );
		$this->assertSame( 'hourly', wp_get_schedule( SEB_Cron::HOOK ) );
		$this->assertSame( 10, has_action( SEB_Cron::HOOK, array( 'SEB_Cron', 'run' ) ) );

		SEB_Cron::unschedule();
		$this->assertFalse( wp_next_scheduled( SEB_Cron::HOOK ) );
	}

	/**
	 * The link in the email opens the booking on the screen of the logged-in user.
	 */
	public function test_open_link() {
		$this->assertStringContainsString( 'wp-admin/admin-post.php?action=seb_open_booking&id=5', SEB_Bookings_Page::open_url( 5 ) );
		$this->assertSame( 10, has_action( 'admin_post_nopriv_' . SEB_Bookings_Page::OPEN_ACTION, 'auth_redirect' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$this->assertStringContainsString( 'admin.php?page=seb-bookings&view=booking&id=5', SEB_Bookings_Page::booking_url( 5 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'edit.php?post_type=seb_event&page=seb-bookings&view=booking&id=5', SEB_Bookings_Page::booking_url( 5 ) );
	}
}
