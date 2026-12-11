<?php
/**
 * Tests for booking emails, the settings and the settings screen.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Mailer, SEB_Settings and SEB_Settings_Page.
 */
class SEB_Mailer_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Creates the event and empties the mailbox.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'admin_email', 'admin@example.com' );
		update_option( 'blogname', 'Example Site' );

		$this->event_id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Test tour',
			)
		);
		SEB_Event_Type::save_settings(
			$this->event_id,
			array(
				'capacity'        => 8,
				'deadline_days'   => 3,
				'max_per_booking' => 8,
				'duration'        => 'About 60 minutes',
				'notes'           => 'Wear comfortable shoes.',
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
						'price'  => 500,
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

		// Changing admin_email sends a notice to the old address.
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox again.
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
				'quantities' => array(
					'adult' => 2,
					'child' => 1,
				),
				'fields'     => array(
					'name'      => 'Test User',
					'name_kana' => 'Test',
					'email'     => 'customer@example.com',
					'phone'     => '000-0000-0000',
					'note'      => "Line 1\nLine 2",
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
	 * Rows of the mail log.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function get_log(): array {
		global $wpdb;

		$table = SEB_Install::table_name( 'mail_log' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test table name.
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A );
	}

	/**
	 * Valid settings input.
	 *
	 * @param array<string, string> $changes Values to change.
	 * @return array<string, string>
	 */
	private function get_settings_input( array $changes = array() ): array {
		return array_merge(
			array(
				'shop_name'  => 'Test Shop',
				'shop_phone' => '000-1111-2222',
				'from_name'  => 'Test Shop',
				'from_email' => 'shop@example.com',
				'notify_to'  => "staff1@example.com\nstaff2@example.com",
				'few_seats'  => '3',
			),
			$changes
		);
	}

	/**
	 * A new booking sends the "received" email to the customer and a notification to the administrator.
	 */
	public function test_new_booking_sends_two_emails() {
		SEB_Settings::save( SEB_Settings::sanitize( $this->get_settings_input( array( 'notify_to' => '' ) ) )['values'] );
		$id     = $this->book();
		$mailer = tests_retrieve_phpmailer_instance();

		$received = $mailer->get_sent( 0 );
		$this->assertSame( 'customer@example.com', $mailer->get_recipient( 'to', 0 )->address );
		$this->assertStringContainsString( '[Test Shop]', $received->subject );
		$this->assertStringContainsString( 'Dear Test User,', $received->body );
		$this->assertStringContainsString( 'Date: 2027-01-10 (Sun) 11:00', $received->body );
		$this->assertStringContainsString( 'People: Adult: 2 / Child: 1', $received->body );
		$this->assertStringContainsString( 'Price: 4,500 yen', $received->body );
		$this->assertStringContainsString( 'call Test Shop at 000-1111-2222', $received->body );

		$notify = $mailer->get_sent( 1 );
		$this->assertSame( 'admin@example.com', $mailer->get_recipient( 'to', 1 )->address );
		$this->assertStringContainsString( 'Reply-To: customer@example.com', $notify->header );
		$this->assertStringContainsString( "Remarks: Line 1\n  Line 2", str_replace( "\r\n", "\n", $notify->body ) );
		$this->assertStringContainsString( 'Phone number: 000-0000-0000', $notify->body );
		$this->assertStringContainsString( 'I agree to the notes and the privacy policy.: Yes', $notify->body );
		$this->assertFalse( $mailer->get_sent( 2 ) );

		$log = $this->get_log();
		$this->assertSame( array( 'received', 'notify' ), array_column( $log, 'mail_type' ) );
		$this->assertSame( array( 'customer@example.com', 'admin@example.com' ), array_column( $log, 'recipient' ) );
		$this->assertSame( array( 'sent', 'sent' ), array_column( $log, 'result' ) );
		$this->assertSame( array( (string) $id, (string) $id ), array_column( $log, 'booking_id' ) );
	}

	/**
	 * Notifications go to every saved address, one email each, from the saved sender.
	 */
	public function test_notifications_and_sender() {
		SEB_Settings::save( SEB_Settings::sanitize( $this->get_settings_input() )['values'] );
		$this->book();
		$mailer = tests_retrieve_phpmailer_instance();

		$this->assertSame( 'staff1@example.com', $mailer->get_recipient( 'to', 1 )->address );
		$this->assertSame( 'staff2@example.com', $mailer->get_recipient( 'to', 2 )->address );
		$this->assertSame( 'shop@example.com', $mailer->From );
		$this->assertSame( 'Test Shop', $mailer->FromName );
		$this->assertCount( 3, $this->get_log() );
	}

	/**
	 * A failed email is logged with its reason, and the booking is kept.
	 */
	public function test_failed_email_is_logged() {
		$fail = static function () {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) );
			return false;
		};
		add_filter( 'pre_wp_mail', $fail );
		$id = $this->book();
		remove_filter( 'pre_wp_mail', $fail );

		$this->assertNotNull( SEB_Booking::get( $id ) );
		$log = $this->get_log();
		$this->assertSame( array( 'failed', 'failed' ), array_column( $log, 'result' ) );
		$this->assertSame( 'SMTP connect() failed.', $log[0]['error_message'] );
	}

	/**
	 * The sender filters are removed even when another plugin throws an exception while sending, so
	 * other emails of the same request keep their own sender.
	 */
	public function test_sender_filters_removed_after_an_exception() {
		$id    = $this->book();
		$throw = static function () {
			throw new RuntimeException( 'SMTP plugin failed.' );
		};
		add_filter( 'pre_wp_mail', $throw );

		try {
			SEB_Mailer::send( $id, 'received' );
			$this->fail( 'The exception should reach the caller.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'SMTP plugin failed.', $e->getMessage() );
		} finally {
			remove_filter( 'pre_wp_mail', $throw );
		}

		$this->assertFalse( has_filter( 'wp_mail_from' ) );
		$this->assertFalse( has_filter( 'wp_mail_from_name' ) );
		$this->assertFalse( has_action( 'wp_mail_failed' ) );
	}

	/**
	 * Without a reason from WordPress, a general message is logged.
	 */
	public function test_failed_email_without_reason() {
		$id = $this->book();
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->assertFalse( SEB_Mailer::send( $id, 'approved' ) );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$log = $this->get_log();
		$this->assertSame( 'The email could not be sent.', $log[2]['error_message'] );
	}

	/**
	 * Unknown bookings and kinds of email send nothing.
	 */
	public function test_send_rejects_unknown_input() {
		$id = $this->book();
		reset_phpmailer_instance();

		$this->assertFalse( SEB_Mailer::send( $id + 1000, 'approved' ) );
		$this->assertFalse( SEB_Mailer::send( $id, 'unknown' ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ) );
	}

	/**
	 * The staff message is inserted, and an empty one leaves no extra blank lines.
	 */
	public function test_message_and_blank_lines() {
		SEB_Settings::save( SEB_Settings::sanitize( $this->get_settings_input() )['values'] );
		$booking = SEB_Booking::get( $this->book() );

		$with = SEB_Mailer::compose( $booking, 'approved', "  See you at the gate.\n" );
		$this->assertStringContainsString( "look forward to seeing you.\n\nSee you at the gate.\n\nBooking number:", $with['body'] );
		$this->assertStringContainsString( 'Duration: About 60 minutes', $with['body'] );
		$this->assertStringContainsString( 'Wear comfortable shoes.', $with['body'] );
		$this->assertStringContainsString( 'Phone: 000-1111-2222', $with['body'] );
		$this->assertSame( array( 'customer@example.com' ), $with['to'] );

		$without = SEB_Mailer::compose( $booking, 'approved' );
		$this->assertStringContainsString( "look forward to seeing you.\n\nBooking number:", $without['body'] );
	}

	/**
	 * Placeholders work with the key or the translated name, and subjects stay on one line.
	 */
	public function test_merge() {
		$values = array(
			'name'   => 'Test User',
			'number' => "270105-ABCDE\nBcc: x@example.com",
		);

		$this->assertSame( 'Test User / {unknown}', SEB_Mailer::merge( '{name} / {unknown}', $values ) );
		$this->assertSame( "a\n\nb", SEB_Mailer::merge( "a\r\n\r\n{message}\r\n\r\nb", $values ) );
		$this->assertTrue( SEB_Mailer::has_placeholder( 'Call {shop_phone}', 'shop_phone' ) );
		$this->assertFalse( SEB_Mailer::has_placeholder( 'Call {shop}', 'shop_phone' ) );

		update_option(
			SEB_Mailer::OPTION,
			array(
				'received' => array(
					'subject' => 'No. {number}',
					'body'    => 'Body',
				),
			)
		);
		$booking                   = SEB_Booking::get( $this->book() );
		$booking['booking_number'] = $values['number'];
		$this->assertSame( 'No. 270105-ABCDE Bcc: x@example.com', SEB_Mailer::compose( $booking, 'received' )['subject'] );
	}

	/**
	 * Templates are checked before saving; empty ones go back to the initial wording.
	 */
	public function test_sanitize_templates() {
		$defaults = SEB_Mailer::default_templates();
		$result   = SEB_Mailer::sanitize_templates(
			array(
				'received'  => array(
					'subject' => "New subject\n",
					'body'    => "Hello {name}\r\n",
				),
				'notify'    => array(
					'subject' => '',
					'body'    => '',
				),
				'approved'  => array(
					'subject' => 'Confirmed',
					'body'    => 'No phone number here',
				),
				'declined'  => array(
					'subject' => '',
					'body'    => 'Body only',
				),
				'cancelled' => array(
					'subject' => 'Cancelled',
					'body'    => str_repeat( 'a', SEB_Mailer::MAX_BODY + 1 ),
				),
			)
		);

		$this->assertSame( array( 'approved-phone', 'declined-subject', 'cancelled-body' ), $result['errors'] );
		$this->assertSame(
			array(
				'received' => array(
					'subject' => 'New subject',
					'body'    => 'Hello {name}',
				),
				'notify'   => null,
				'pending'  => null,
				'changed'  => null,
				'reminder' => null,
			),
			$result['templates']
		);

		update_option( SEB_Mailer::OPTION, array( 'notify' => $defaults['received'] ) );
		SEB_Mailer::save_templates( $result['templates'] );
		$templates = SEB_Mailer::get_templates();
		$this->assertSame( 'New subject', $templates['received']['subject'] );
		$this->assertSame( $defaults['notify'], $templates['notify'] );
		$this->assertSame( $defaults['approved'], $templates['approved'] );
	}

	/**
	 * The admin link is filled in only in emails to the shop; emails to customers get nothing, with
	 * either spelling of the placeholder. The saved templates are not changed.
	 */
	public function test_admin_link_only_for_the_shop() {
		$booking = SEB_Booking::get( $this->book() );
		$link    = SEB_Bookings_Page::open_url( (int) $booking['id'] );
		$saved   = array_fill_keys(
			SEB_Mailer::TYPES,
			array(
				'subject' => 'Subject {admin_link}',
				'body'    => "Before\n{admin_link}\nAfter",
			)
		);
		update_option( SEB_Mailer::OPTION, $saved );

		foreach ( SEB_Mailer::TYPES as $type ) {
			$mail = SEB_Mailer::compose( $booking, $type );
			if ( in_array( $type, SEB_Mailer::SHOP_TYPES, true ) ) {
				$this->assertStringContainsString( 'action=seb_open_booking', $mail['subject'], $type );
				$this->assertSame( "Before\n{$link}\nAfter", $mail['body'], $type );
			} else {
				$this->assertSame( 'Subject', $mail['subject'], $type );
				$this->assertSame( "Before\n\nAfter", $mail['body'], $type );
			}
		}
		$this->assertSame( $saved, get_option( SEB_Mailer::OPTION ), 'Templates are kept as saved.' );

		// The Japanese name of the placeholder.
		$this->assertTrue( load_textdomain( 'simple-event-booking', SEB_PLUGIN_DIR . 'languages/simple-event-booking-ja.mo' ) );
		try {
			$this->assertSame( '{予約の管理画面URL}', SEB_Mailer::tag( 'admin_link' ) );
			$template = array(
				'subject' => '件名 {予約の管理画面URL}',
				'body'    => '本文 {予約の管理画面URL}',
			);
			update_option( SEB_Mailer::OPTION, array_fill_keys( array( 'approved', 'reminder', 'pending' ), $template ) );

			foreach ( array( 'approved', 'reminder' ) as $type ) {
				$mail = SEB_Mailer::compose( $booking, $type );
				$this->assertSame( array( '件名', '本文' ), array( $mail['subject'], $mail['body'] ), $type );
			}
			$this->assertSame( '本文 ' . $link, SEB_Mailer::compose( $booking, 'pending' )['body'] );
		} finally {
			unload_textdomain( 'simple-event-booking' );
		}
	}

	/**
	 * The initial confirmation email includes the shop phone number.
	 */
	public function test_default_confirmation_has_phone() {
		$this->assertTrue( SEB_Mailer::has_placeholder( SEB_Mailer::default_templates()['approved']['body'], 'shop_phone' ) );
		$this->assertSame( array(), SEB_Mailer::sanitize_templates( SEB_Mailer::default_templates() )['errors'] );
	}

	/**
	 * Settings are checked; invalid ones keep their saved value.
	 */
	public function test_sanitize_settings() {
		$result = SEB_Settings::sanitize(
			$this->get_settings_input(
				array(
					'from_name'  => 'Shop "A", B',
					'notify_to'  => 'staff1@example.com, staff1@example.com staff2@example.com',
					'few_seats'  => '5',
					'shop_phone' => "000-1111-2222\n",
				)
			)
		);
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 'Shop A B', $result['values']['from_name'] );
		$this->assertSame( array( 'staff1@example.com', 'staff2@example.com' ), $result['values']['notify_to'] );
		$this->assertSame( '000-1111-2222', $result['values']['shop_phone'] );

		$result = SEB_Settings::sanitize(
			array(
				'shop_name'  => str_repeat( 'a', SEB_Settings::MAX_LENGTH + 1 ),
				'shop_phone' => '',
				'from_email' => 'not an address',
				'notify_to'  => 'staff1@example.com wrong',
				'few_seats'  => '0',
			)
		);
		$this->assertSame( array( 'shop_name', 'shop_phone', 'from_email', 'notify_to', 'few_seats' ), $result['errors'] );
		$this->assertSame( array( 'from_name' => '' ), $result['values'] );

		$too_many = implode( "\n", array_map( static fn( $i ) => "staff{$i}@example.com", range( 1, SEB_Settings::MAX_NOTIFY + 1 ) ) );
		$this->assertSame( array( 'notify_to' ), SEB_Settings::sanitize( $this->get_settings_input( array( 'notify_to' => $too_many ) ) )['errors'] );
	}

	/**
	 * Without saved values, the site title and administrator address are used.
	 */
	public function test_settings_fallbacks() {
		$this->assertSame( 'Example Site', SEB_Settings::shop_name() );
		$this->assertSame( array( 'admin@example.com' ), SEB_Settings::notify_to() );
		$this->assertSame( SEB_Rest::DEFAULT_FEW_SEATS, SEB_Settings::few_seats() );
	}

	/**
	 * The settings screen saves valid items and reports the others.
	 */
	public function test_settings_page_save() {
		$args = SEB_Settings_Page::process_save(
			array(
				'seb_settings'  => $this->get_settings_input( array( 'few_seats' => '5' ) ),
				'seb_templates' => array(
					'approved' => array(
						'subject' => 'Confirmed',
						'body'    => 'No phone',
					),
				),
			)
		);

		$this->assertSame( 'approved-phone', $args['seb_errors'] );
		$this->assertSame( 'Test Shop', SEB_Settings::get()['shop_name'] );
		$this->assertSame( 5, SEB_Settings::few_seats() );
		$this->assertSame( SEB_Mailer::default_templates()['approved'], SEB_Mailer::get_templates()['approved'] );
		$this->assertSame(
			array( 'Booking confirmed (to the customer): Include {shop_phone} in the body, so customers know whom to call to cancel.' ),
			SEB_Settings_Page::error_messages( $args['seb_errors'] . ',unknown,x-body' )
		);
	}

	/**
	 * Without a sender name, emails come from the shop name instead of "WordPress".
	 */
	public function test_sender_name_defaults_to_shop_name() {
		SEB_Settings::save( SEB_Settings::sanitize( $this->get_settings_input( array( 'from_name' => '' ) ) )['values'] );
		$this->book();

		$this->assertSame( 'Test Shop', tests_retrieve_phpmailer_instance()->FromName );
	}

	/**
	 * Emails use the site language, even when the staff member's own language is different.
	 */
	public function test_emails_use_the_site_language() {
		// WordPress switches only to installed languages, so pretend Japanese is installed.
		$installed = WP_LANG_DIR . '/ja.mo';
		wp_mkdir_p( WP_LANG_DIR );
		copy( SEB_PLUGIN_DIR . 'languages/simple-event-booking-ja.mo', $installed );
		$switcher                      = $GLOBALS['wp_locale_switcher'];
		$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		$GLOBALS['wp_locale_switcher']->init();
		$site_locale = static fn() => 'ja';
		add_filter( 'locale', $site_locale, 100 );

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_meta( $user_id, 'locale', 'en_US' );
		wp_set_current_user( $user_id );
		set_current_screen( 'dashboard' );

		try {
			SEB_Settings::save( SEB_Settings::sanitize( $this->get_settings_input() )['values'] );
			$booking = SEB_Booking::get( $this->book() );
			$this->assertSame( 'en_US', determine_locale() );

			$mail = SEB_Mailer::compose( $booking, 'approved', 'Message' );
			$this->assertStringContainsString( 'Test User 様', $mail['body'] );
			$this->assertStringContainsString( 'ご予約が確定しました', $mail['body'] );
			$this->assertStringContainsString( '000-1111-2222', $mail['body'] );
			$this->assertSame( 'Settings', __( 'Settings', 'simple-event-booking' ), 'The admin screen is in English again.' );
		} finally {
			set_current_screen( 'front' );
			remove_filter( 'locale', $site_locale, 100 );
			$GLOBALS['wp_locale_switcher'] = $switcher; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the original.
			wp_delete_file( $installed );
			unload_textdomain( 'simple-event-booking' );
		}
	}

	/**
	 * After a failed save, the settings screen shows what was typed once.
	 */
	public function test_settings_page_keeps_typed_values() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		SEB_Settings::save( SEB_Settings::sanitize( $this->get_settings_input() )['values'] );

		$args = SEB_Settings_Page::process_save(
			array(
				'seb_settings'  => $this->get_settings_input(
					array(
						'shop_name'  => 'New Shop',
						'from_email' => 'not an address',
					)
				),
				'seb_templates' => array(
					'approved' => array(
						'subject' => 'Confirmed',
						'body'    => 'A long text without the phone number',
					),
				),
			)
		);
		$this->assertSame( 'from_email,approved-phone', $args['seb_errors'] );

		$_GET['seb_errors'] = $args['seb_errors'];
		$values             = SEB_Settings_Page::form_values();
		$this->assertSame( 'New Shop', $values['settings']['shop_name'], 'Saved.' );
		$this->assertSame( 'not an address', $values['settings']['from_email'], 'Shown again, not saved.' );
		$this->assertSame( 'shop@example.com', SEB_Settings::get()['from_email'] );
		$this->assertSame( 'A long text without the phone number', $values['templates']['approved']['body'] );
		$this->assertSame( SEB_Mailer::default_templates()['received'], $values['templates']['received'] );

		$this->assertSame( 'shop@example.com', SEB_Settings_Page::form_values()['settings']['from_email'], 'Shown only once.' );
		unset( $_GET['seb_errors'] );
	}

	/**
	 * Only administrators may save the settings.
	 */
	public function test_settings_page_needs_administrator() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$this->expectException( WPDieException::class );
		SEB_Settings_Page::verify_request();
	}
}
