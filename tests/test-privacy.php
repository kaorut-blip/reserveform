<?php
/**
 * Tests for anonymizing personal data after the retention period.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Privacy: which bookings are anonymized, what is removed and kept, and what anonymized bookings
 * can no longer do.
 */
class SEB_Privacy_Test extends WP_UnitTestCase {

	/**
	 * Event ID.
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
		$this->event_id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Harbor tour',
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
	 * A time in the site's time zone.
	 *
	 * @param string $time Date and time.
	 * @return DateTimeImmutable
	 */
	private function local_time( string $time ): DateTimeImmutable {
		return new DateTimeImmutable( $time, wp_timezone() );
	}

	/**
	 * Adds a booking with fictitious personal data and two mail log rows (one failed).
	 *
	 * @param string $date   Event date.
	 * @param string $email  Email address.
	 * @param string $status Status.
	 * @return int Booking ID.
	 */
	private function add_booking( string $date, string $email = 'guest@example.com', string $status = 'approved' ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => 'T' . wp_generate_password( 10, false ),
				'event_id'       => $this->event_id,
				'event_date'     => $date,
				'start_time'     => '11:00:00',
				'quantities'     => '{"adult":2,"infant":1}',
				'total_people'   => 3,
				'counted_people' => 2,
				'name'           => 'Test Guest',
				'name_kana'      => 'Test Kana',
				'email'          => $email,
				'phone'          => '090-0000-3333',
				'note'           => 'Window seat, please.',
				'extra_fields'   => '[{"key":"allergy","label":"Allergy","value":"none"},{"key":"agree","label":"Agree","value":"1","type":"checkbox"}]',
				'status'         => $status,
				'token'          => 'abc123',
				'created_at'     => '2025-12-01 09:00:00',
			)
		);
		$id = (int) $wpdb->insert_id;

		foreach ( array( array( 'sent', null ), array( 'failed', 'Could not reach ' . $email ) ) as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
			$wpdb->insert(
				SEB_Install::table_name( 'mail_log' ),
				array(
					'booking_id'    => $id,
					'mail_type'     => 'approved',
					'recipient'     => $email,
					'result'        => $row[0],
					'error_message' => $row[1],
					'message'       => 'See you, Test Guest.',
					'sent_at'       => '2025-12-02 09:00:00',
				)
			);
		}

		return $id;
	}

	/**
	 * Mail log rows of a booking.
	 *
	 * @param int $id Booking ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function log_rows( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT mail_type, recipient, result, error_message, message, sent_at FROM %i WHERE booking_id = %d ORDER BY id', SEB_Install::table_name( 'mail_log' ), $id ), ARRAY_A );
	}

	/**
	 * Turns the setting on.
	 *
	 * @param int $months Retention period.
	 * @return void
	 */
	private function enable( int $months = 12 ) {
		SEB_Settings::save(
			array(
				'retention_enabled' => true,
				'retention_months'  => $months,
			)
		);
	}

	/**
	 * The cutoff is the site's today minus the period; a missing day becomes the last day of the month.
	 */
	public function test_cutoff() {
		$this->assertSame( '2026-01-11', SEB_Privacy::cutoff( 12, $this->local_time( '2027-01-11 00:00' ) ) );
		$this->assertSame( '2026-01-10', SEB_Privacy::cutoff( 12, $this->local_time( '2027-01-10 23:59' ) ) );
		$this->assertSame( '2027-02-28', SEB_Privacy::cutoff( 12, $this->local_time( '2028-02-29 10:00' ) ) );
		$this->assertSame( '2027-02-28', SEB_Privacy::cutoff( 1, $this->local_time( '2027-03-31 10:00' ) ) );
		$this->assertSame( '2026-12-15', SEB_Privacy::cutoff( 1, $this->local_time( '2027-01-15 10:00' ) ), 'Across the year.' );
		$this->assertSame( '2017-01-15', SEB_Privacy::cutoff( 120, $this->local_time( '2027-01-15 10:00' ) ) );
		// 15:00 UTC is already the next day in Japan.
		$this->assertSame( '2026-01-11', SEB_Privacy::cutoff( 12, new DateTimeImmutable( '2027-01-10 15:00', new DateTimeZone( 'UTC' ) ) ) );
	}

	/**
	 * A booking is kept on the last day of the period and anonymized from the next day on.
	 */
	public function test_boundary_of_the_period() {
		$this->enable();
		$id = $this->add_booking( '2026-01-10' );

		$this->assertSame( 0, SEB_Privacy::anonymize_expired( $this->local_time( '2027-01-10 23:59' ) ) );
		$this->assertSame( 'Test Guest', SEB_Booking::get( $id )['name'] );

		$this->assertSame( 1, SEB_Privacy::anonymize_expired( $this->local_time( '2027-01-11 00:00' ) ) );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
		$this->assertSame( 0, SEB_Privacy::anonymize_expired( $this->local_time( '2027-01-11 01:00' ) ), 'Nothing left.' );
	}

	/**
	 * Off by default: nothing changes until the administrator turns it on.
	 */
	public function test_off_by_default() {
		$this->assertFalse( SEB_Settings::get()['retention_enabled'] );
		$this->assertSame( 12, SEB_Settings::get()['retention_months'] );
		$id = $this->add_booking( '2020-01-10' );

		SEB_Cron::run( $this->local_time( '2027-01-11 10:00' ) );
		$this->assertSame( 'Test Guest', SEB_Booking::get( $id )['name'] );
		$this->assertSame( 'guest@example.com', $this->log_rows( $id )[0]['recipient'] );
	}

	/**
	 * The hourly task removes the personal data of old bookings of any status and of their mail log,
	 * and keeps what the counts need. Newer bookings of the same customer are not touched.
	 */
	public function test_removes_personal_data_and_keeps_the_counts() {
		$this->enable();
		$old       = array(
			$this->add_booking( '2025-06-01' ),
			$this->add_booking( '2025-06-02', 'guest@example.com', 'pending' ),
			$this->add_booking( '2025-06-03', 'guest@example.com', 'declined' ),
			$this->add_booking( '2025-06-04', 'other@example.com', 'cancelled' ),
		);
		$new       = $this->add_booking( '2026-06-01' );
		$before    = array_map( array( SEB_Booking::class, 'get' ), $old );
		$log       = $this->log_rows( $old[0] );
		$new_state = SEB_Booking::get( $new );

		SEB_Cron::run( $this->local_time( '2027-01-11 10:00' ) );

		foreach ( $old as $i => $id ) {
			$after = SEB_Booking::get( $id );
			foreach ( SEB_Privacy::EMPTIED as $column ) {
				$this->assertSame( '', $after[ $column ], $column );
			}
			$this->assertSame( array(), $after['extra_fields'] );
			$this->assertSame( '2027-01-11 10:00:00', $after['anonymized_at'] );
			foreach ( array( 'booking_number', 'event_id', 'event_date', 'start_time', 'quantities', 'total_people', 'counted_people', 'status', 'created_at' ) as $column ) {
				$this->assertSame( $before[ $i ][ $column ], $after[ $column ], $column );
			}
			foreach ( $this->log_rows( $id ) as $j => $row ) {
				$this->assertSame( '', $row['recipient'] );
				$this->assertNull( $row['message'] );
				$this->assertNull( $row['error_message'] );
				if ( 0 === $i ) {
					$this->assertSame( array( $log[ $j ]['mail_type'], $log[ $j ]['result'], $log[ $j ]['sent_at'] ), array( $row['mail_type'], $row['result'], $row['sent_at'] ) );
				}
			}
		}

		$this->assertSame( $new_state, SEB_Booking::get( $new ), 'The newer booking with the same address is kept.' );
		$this->assertSame( 'guest@example.com', $this->log_rows( $new )[1]['recipient'] );
		$this->assertStringContainsString( 'guest@example.com', (string) $this->log_rows( $new )[1]['error_message'] );
	}

	/**
	 * Bookings are taken a few at a time, oldest first, and a run that stopped halfway is finished.
	 */
	public function test_batches_and_runs_that_stopped() {
		global $wpdb;

		$this->enable();
		$first  = $this->add_booking( '2025-06-02' );
		$second = $this->add_booking( '2025-06-01' );
		$cutoff = SEB_Privacy::cutoff( 12, $this->local_time( '2027-01-11 10:00' ) );

		$this->assertSame( 2, SEB_Privacy::expired( $cutoff, 0 ) );
		$this->assertSame( array( $second ), SEB_Privacy::expired( $cutoff, 1 ), 'Oldest session first.' );

		// Stopped after the booking was marked, before the mail log was cleared.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->update(
			SEB_Install::table_name( 'bookings' ),
			array(
				'name'          => '',
				'anonymized_at' => '2027-01-11 09:00:00',
			),
			array( 'id' => $first )
		);
		$this->assertSame( array( $second, $first ), SEB_Privacy::expired( $cutoff, 10 ), 'The mail log still has personal data.' );

		$this->assertSame( 2, SEB_Privacy::anonymize_expired( $this->local_time( '2027-01-11 10:00' ) ) );
		$this->assertSame( 0, SEB_Privacy::expired( $cutoff, 0 ) );
		$this->assertSame( '2027-01-11 09:00:00', SEB_Booking::get( $first )['anonymized_at'], 'The first time is kept.' );
		$this->assertSame( '', $this->log_rows( $first )[0]['recipient'] );

		$this->assertTrue( SEB_Privacy::anonymize( $first, $this->local_time( '2027-01-12 10:00' ) ), 'Running it again does no harm.' );
		$this->assertFalse( SEB_Privacy::anonymize( 999999 ) );
	}

	/**
	 * An anonymized booking gets no emails, cannot be resent to, and cannot be changed.
	 */
	public function test_anonymized_booking_brings_nothing_back() {
		$this->enable();
		$id = $this->add_booking( '2025-06-01' );
		SEB_Privacy::anonymize( $id );
		$count = count( $this->log_rows( $id ) );

		$this->assertFalse( SEB_Mailer::send( $id, 'approved' ) );
		$this->assertFalse( SEB_Mailer::send( $id, 'changed', '', array( 'guest@example.com' ) ), 'Not even to a given address.' );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertCount( $count, $this->log_rows( $id ), 'Nothing is logged.' );

		$row = array(
			'result'    => 'failed',
			'mail_type' => 'approved',
		);
		$this->assertFalse( SEB_Mailer::can_resend( $row, SEB_Booking::get( $id ) ) );

		$staff = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );
		wp_set_current_user( $staff );
		$input  = array(
			'event'      => $this->event_id,
			'date'       => '2025-06-01',
			'time'       => '11:00',
			'quantities' => array( 'adult' => 2 ),
			'fields'     => array(
				'name'  => 'Brought Back',
				'email' => 'guest@example.com',
				'phone' => '090-0000-3333',
			),
		);
		$result = SEB_Booking::update( $id, $input, SEB_Booking::version( SEB_Booking::get( $id ) ), $staff, true );
		$this->assertWPError( $result );
		$this->assertSame( 'seb_anonymized', $result->get_error_code() );
		$this->assertSame( '', SEB_Booking::get( $id )['name'] );

		$_GET = array(
			'view' => SEB_Booking_Edit::VIEW,
			'id'   => (string) $id,
		);
		ob_start();
		SEB_Booking_Edit::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'has been anonymized', $html );
		$this->assertStringNotContainsString( 'seb_version', $html );
	}

	/**
	 * The setting is checked, and the screen tells how many bookings it applies to.
	 */
	public function test_setting_and_screen() {
		$result = SEB_Settings::sanitize(
			array(
				'retention_enabled' => '1',
				'retention_months'  => '24',
			)
		);
		$this->assertTrue( $result['values']['retention_enabled'] );
		$this->assertSame( 24, $result['values']['retention_months'] );
		foreach ( array( '0', '121', 'abc', '' ) as $months ) {
			$this->assertContains( 'retention_months', SEB_Settings::sanitize( array( 'retention_months' => $months ) )['errors'], $months );
		}
		$this->assertArrayNotHasKey( 'retention_months', SEB_Settings::sanitize( array() )['values'], 'Missing means "keep".' );
		$this->assertNotContains( 'retention_months', SEB_Settings::sanitize( array() )['errors'] );

		$this->add_booking( '2025-06-01' );
		$this->add_booking( '2025-06-02' );
		$this->add_booking( '2026-12-01' );
		$now = $this->local_time( '2027-01-11 10:00' );
		$this->assertStringContainsString( 'Off. If it is turned on with the saved period, 2 bookings held before January 11, 2026', SEB_Settings_Page::retention_status( $now ) );

		$this->enable();
		$this->assertStringContainsString( '2 bookings held before January 11, 2026 are still to be anonymized', SEB_Settings_Page::retention_status( $now ) );
		SEB_Privacy::anonymize_expired( $now );
		$this->assertStringContainsString( '0 bookings', SEB_Settings_Page::retention_status( $now ) );
	}

	/**
	 * Adds a mail log row.
	 *
	 * @param int    $id        Booking ID.
	 * @param string $recipient Address.
	 * @param string $type      Kind of email.
	 * @return void
	 */
	private function add_mail( int $id, string $recipient, string $type = 'notify' ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->insert(
			SEB_Install::table_name( 'mail_log' ),
			array(
				'booking_id' => $id,
				'mail_type'  => $type,
				'recipient'  => $recipient,
				'result'     => 'sent',
				'sent_at'    => '2025-12-02 09:00:00',
			)
		);
	}

	/**
	 * Values of an export item by name.
	 *
	 * @param array<string, mixed> $item Export item.
	 * @return array<string, string>
	 */
	private function values( array $item ): array {
		return array_column( $item['data'], 'value', 'name' );
	}

	/**
	 * The exporter and the eraser are registered with WordPress.
	 */
	public function test_registered() {
		$this->assertSame( array( SEB_Privacy::class, 'export' ), apply_filters( 'wp_privacy_personal_data_exporters', array() )['simple-event-booking']['callback'] );
		$this->assertSame( array( SEB_Privacy::class, 'erase' ), apply_filters( 'wp_privacy_personal_data_erasers', array() )['simple-event-booking']['callback'] );
	}

	/**
	 * The export has the bookings of the address with the emails sent to it, and nothing of other
	 * people: not their bookings, and not the notices sent to the shop.
	 */
	public function test_export() {
		$mine  = $this->add_booking( '2026-12-01' );
		$also  = $this->add_booking( '2026-12-02', 'GUEST@example.com', 'pending' );
		$other = $this->add_booking( '2026-12-03', 'other@example.com' );
		$this->add_mail( $mine, 'shop@example.com' );
		SEB_Privacy::anonymize( $this->add_booking( '2020-01-01' ) );

		$result = SEB_Privacy::export( 'guest@example.com', 1 );
		$this->assertTrue( $result['done'] );
		$bookings = wp_list_filter( $result['data'], array( 'group_id' => 'seb-bookings' ) );
		$emails   = wp_list_filter( $result['data'], array( 'group_id' => 'seb-emails' ) );
		$this->assertSame( array( 'seb-booking-' . $mine, 'seb-booking-' . $also ), array_values( array_column( $bookings, 'item_id' ) ), 'The anonymized booking has nothing left to export.' );
		$first = $this->values( array_values( $bookings )[0] );
		$this->assertSame( 'Test Guest', $first['Full name'] );
		$this->assertSame( '090-0000-3333', $first['Phone number'] );
		$this->assertSame( 'Window seat, please.', $first['Remarks'] );
		$this->assertSame( 'none', $first['Allergy'] );
		$this->assertSame( 'Confirmed', $first['Status'] );
		$this->assertCount( 4, $emails, 'Two emails of each booking, not the notice to the shop.' );
		foreach ( $emails as $item ) {
			$this->assertSame( 'guest@example.com', strtolower( $this->values( $item )['Sent to'] ) );
		}
		$this->assertStringNotContainsString( 'other@example.com', wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'shop@example.com', wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'seb-booking-' . $other, wp_json_encode( $result ) );

		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			SEB_Privacy::export( 'not an address', 1 )
		);
	}

	/**
	 * Many bookings come a page at a time.
	 */
	public function test_export_pages() {
		for ( $i = 0; $i <= SEB_Privacy::PAGE_SIZE; $i++ ) {
			$this->add_booking( '2026-12-01' );
		}

		$first = SEB_Privacy::export( 'guest@example.com', 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( SEB_Privacy::PAGE_SIZE, wp_list_filter( $first['data'], array( 'group_id' => 'seb-bookings' ) ) );
		$second = SEB_Privacy::export( 'guest@example.com', 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, wp_list_filter( $second['data'], array( 'group_id' => 'seb-bookings' ) ) );
	}

	/**
	 * Erasing anonymizes the bookings of the address a page at a time, and keeps the counts and the
	 * bookings of other people.
	 */
	public function test_erase() {
		$ids = array();
		for ( $i = 0; $i <= SEB_Privacy::PAGE_SIZE; $i++ ) {
			$ids[] = $this->add_booking( '2026-12-01' );
		}
		$other       = $this->add_booking( '2026-12-01', 'other@example.com' );
		$other_state = SEB_Booking::get( $other );
		$this->add_mail( $ids[0], 'shop@example.com' );
		$before = SEB_Booking::get( $ids[0] );

		$first = SEB_Privacy::erase( 'guest@example.com', 1 );
		$this->assertTrue( $first['items_removed'] );
		$this->assertFalse( $first['items_retained'] );
		$this->assertFalse( $first['done'] );
		$second = SEB_Privacy::erase( 'guest@example.com', 2 );
		$this->assertTrue( $second['items_removed'] );
		$this->assertTrue( $second['done'] );

		foreach ( $ids as $id ) {
			$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
		}
		$after = SEB_Booking::get( $ids[0] );
		foreach ( array( 'booking_number', 'event_date', 'quantities', 'total_people', 'counted_people', 'status' ) as $column ) {
			$this->assertSame( $before[ $column ], $after[ $column ], $column );
		}
		$this->assertSame( array( '', '', '' ), array_column( $this->log_rows( $ids[0] ), 'recipient' ), 'The notice to the shop of this booking is cleared too.' );
		$this->assertSame( $other_state, SEB_Booking::get( $other ) );
		$this->assertSame( 'other@example.com', $this->log_rows( $other )[0]['recipient'] );

		$again = SEB_Privacy::erase( 'guest@example.com', 1 );
		$this->assertFalse( $again['items_removed'], 'Nothing is left.' );
		$this->assertTrue( $again['done'] );
	}

	/**
	 * Emails sent to an old address of a booking that now has another address: the export shows only
	 * the emails, and erasing clears them but keeps the booking.
	 */
	public function test_old_address_of_a_booking() {
		global $wpdb;

		$id = $this->add_booking( '2026-12-01', 'old@example.com' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data: the address was corrected.
		$wpdb->update( SEB_Install::table_name( 'bookings' ), array( 'email' => 'new@example.com' ), array( 'id' => $id ) );
		$this->add_mail( $id, 'new@example.com', 'changed' );

		$export = SEB_Privacy::export( 'old@example.com', 1 );
		$this->assertSame( array( 'seb-emails', 'seb-emails' ), array_column( $export['data'], 'group_id' ) );
		$this->assertStringNotContainsString( 'new@example.com', wp_json_encode( $export ) );
		$this->assertStringNotContainsString( '090-0000-3333', wp_json_encode( $export ), 'Not the details of the booking.' );

		$erase = SEB_Privacy::erase( 'old@example.com', 1 );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
		$booking = SEB_Booking::get( $id );
		$this->assertSame( 'Test Guest', $booking['name'], 'The booking now belongs to the new address.' );
		$this->assertFalse( SEB_Privacy::is_anonymized( $booking ) );
		$this->assertSame( array( '', '', 'new@example.com' ), array_column( $this->log_rows( $id ), 'recipient' ) );
	}

	/**
	 * Runs something while the queries that start with a text fail in MySQL (the table is missing).
	 *
	 * @param string   $start Start of the queries. "{bookings}" and "{mail_log}" are the tables.
	 * @param callable $run   What to run.
	 * @return mixed What $run returned.
	 */
	private function with_failing_query( string $start, callable $run ) {
		global $wpdb;

		$tables = array(
			'{bookings}' => SEB_Install::table_name( 'bookings' ),
			'{mail_log}' => SEB_Install::table_name( 'mail_log' ),
		);
		$start  = strtr( $start, $tables );
		$failed = 0;
		$break  = static function ( $query ) use ( $start, $tables, &$failed ) {
			if ( ! str_starts_with( $query, $start ) ) {
				return $query;
			}
			++$failed;
			return str_replace( array_values( $tables ), 'seb_no_such_table', $query );
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$result = $run();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}
		$this->assertGreaterThan( 0, $failed, 'The query was run.' );

		return $result;
	}

	/**
	 * If the bookings cannot be searched, erasing stops with an error and changes nothing, unlike when
	 * there are no bookings. Trying again erases them.
	 */
	public function test_erase_when_the_search_fails() {
		$id     = $this->add_booking( '2026-12-01' );
		$before = SEB_Booking::get( $id );
		$log    = $this->log_rows( $id );
		$erase  = static fn() => SEB_Privacy::erase( 'guest@example.com', 1 );

		$result = $this->with_failing_query( 'SELECT * FROM `{bookings}` WHERE email', $erase );
		$this->assertWPError( $result );
		$this->assertSame( 'seb_erase_failed', $result->get_error_code() );
		$this->assertSame( 'The bookings with this email address could not be looked up, so their personal data may remain. Please try again.', $result->get_error_message() );
		$this->assertSame( $before, SEB_Booking::get( $id ) );
		$this->assertSame( $log, $this->log_rows( $id ) );

		$again = $erase();
		$this->assertTrue( $again['items_removed'] );
		$this->assertFalse( $again['items_retained'] );
		$this->assertSame( array(), $again['messages'] );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
	}

	/**
	 * If something cannot be read, the export stops with an error instead of leaving it out.
	 *
	 * @dataProvider data_export_queries
	 * @param string $start Start of the query that fails.
	 */
	public function test_export_when_a_query_fails( string $start ) {
		$this->add_booking( '2026-12-01' );
		$export = static fn() => SEB_Privacy::export( 'guest@example.com', 1 );

		$result = $this->with_failing_query( $start, $export );
		$this->assertWPError( $result );
		$this->assertSame( 'seb_export_failed', $result->get_error_code() );
		$this->assertSame( 'Some bookings or emails could not be read, so the personal data was not exported. Please try again.', $result->get_error_message() );

		$again = $export();
		$this->assertTrue( $again['done'] );
		$this->assertCount( 3, $again['data'], 'The booking and its two emails.' );
	}

	/**
	 * Queries of the export.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_export_queries(): array {
		return array(
			'search of the bookings'   => array( 'SELECT * FROM `{bookings}` WHERE email' ),
			'emails of a booking'      => array( 'SELECT * FROM `{mail_log}` WHERE recipient' ),
			'emails of other bookings' => array( 'SELECT l.* FROM `{mail_log}`' ),
		);
	}

	/**
	 * Runs something, and changes the customer of a booking just before the first query that matches a
	 * pattern, as if staff saved the change at that moment.
	 *
	 * @param int      $id      Booking ID.
	 * @param string   $pattern Regular expression.
	 * @param callable $run     What to run.
	 * @return mixed What $run returned.
	 */
	private function with_customer_changed_before( int $id, string $pattern, callable $run ) {
		$changed = false;
		$change  = function ( $query ) use ( $id, $pattern, &$changed ) {
			global $wpdb;

			if ( ! $changed && preg_match( $pattern, $query ) ) {
				$changed = true;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
				$wpdb->update(
					SEB_Install::table_name( 'bookings' ),
					array(
						'name'         => 'New Customer',
						'email'        => 'new@example.com',
						'phone'        => '090-0000-4444',
						'extra_fields' => '[{"key":"allergy","label":"Allergy","value":"nuts"}]',
					),
					array( 'id' => $id )
				);
				$this->add_mail( $id, 'new@example.com', 'changed' );
			}
			return $query;
		};

		add_filter( 'query', $change );
		try {
			$result = $run();
		} finally {
			remove_filter( 'query', $change );
		}
		$this->assertTrue( $changed, 'The query was run.' );

		return $result;
	}

	/**
	 * If the customer of a booking is changed while the export runs, nothing of the new customer is
	 * exported, and the emails sent to the address still are.
	 *
	 * @dataProvider data_moments_of_the_export
	 * @param string $pattern  Query before which the customer is changed.
	 * @param int    $bookings Number of bookings in the export.
	 */
	public function test_export_while_the_customer_is_changed( string $pattern, int $bookings ) {
		$id     = $this->add_booking( '2026-12-01' );
		$result = $this->with_customer_changed_before( $id, $pattern, static fn() => SEB_Privacy::export( 'GUEST@example.com', 1 ) );

		$this->assertTrue( $result['done'] );
		$this->assertCount( $bookings, wp_list_filter( $result['data'], array( 'group_id' => 'seb-bookings' ) ) );
		$emails = wp_list_filter( $result['data'], array( 'group_id' => 'seb-emails' ) );
		$this->assertCount( 2, array_unique( array_column( $emails, 'item_id' ) ) );
		$export = wp_json_encode( $result );
		foreach ( array( 'New Customer', 'new@example.com', '090-0000-4444', 'nuts' ) as $text ) {
			$this->assertStringNotContainsString( $text, $export );
		}
	}

	/**
	 * Moments at which the customer is changed.
	 *
	 * @return array<string, array{string, int}>
	 */
	public function data_moments_of_the_export(): array {
		return array(
			'before the search' => array( '/^SELECT .* WHERE email/', 0 ),
			'after the search'  => array( '/^SELECT (?!.* WHERE email)/', 1 ),
		);
	}

	/**
	 * If the customer of a booking is changed between the search and the erasure, the booking and the
	 * emails to the new address are kept. The emails sent to the address are cleared, and the other
	 * bookings of the address are erased.
	 */
	public function test_erase_while_the_customer_is_changed() {
		$id    = $this->add_booking( '2026-12-01' );
		$other = $this->add_booking( '2026-12-02' );

		$result = $this->with_customer_changed_before( $id, '/^UPDATE .* LEFT JOIN/', static fn() => SEB_Privacy::erase( 'GUEST@example.com', 1 ) );
		$this->assertSame(
			array(
				'items_removed'  => true,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$result
		);

		$booking = SEB_Booking::get( $id );
		$this->assertFalse( SEB_Privacy::is_anonymized( $booking ) );
		$this->assertSame( array( 'New Customer', 'new@example.com', '090-0000-4444' ), array( $booking['name'], $booking['email'], $booking['phone'] ) );
		$this->assertSame( 'nuts', $booking['extra_fields'][0]['value'] );
		$this->assertSame( array( '', '', 'new@example.com' ), array_column( $this->log_rows( $id ), 'recipient' ) );
		$this->assertSame( array( null, null, null ), array_column( $this->log_rows( $id ), 'message' ) );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $other ) ) );
	}

	/**
	 * A booking deleted between the search and the erasure is not a failure: nothing is left of it.
	 */
	public function test_erase_of_a_booking_deleted_meanwhile() {
		$id     = $this->add_booking( '2026-12-01' );
		$delete = static function ( $query ) use ( $id, &$delete ) {
			if ( str_starts_with( $query, 'UPDATE `' . SEB_Install::table_name( 'bookings' ) . '`' ) ) {
				remove_filter( 'query', $delete );
				SEB_Booking::delete( $id );
			}
			return $query;
		};
		add_filter( 'query', $delete );

		$result = SEB_Privacy::erase( 'guest@example.com', 1 );
		$this->assertNull( SEB_Booking::get( $id ) );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
	}

	/**
	 * If a booking cannot be anonymized, neither it nor its mail log changes, also not the emails to
	 * another address. The other bookings are erased. Running it again erases the rest.
	 */
	public function test_erase_when_a_write_fails() {
		$id    = $this->add_booking( '2026-12-01' );
		$other = $this->add_booking( '2026-12-02' );
		$this->add_mail( $id, 'old@example.com' );
		$before = SEB_Booking::get( $id );
		$count  = count( $this->log_rows( $id ) );
		$erase  = static fn() => SEB_Privacy::erase( 'guest@example.com', 1 );

		// Only the first update fails: the column of the condition is missing.
		$break = static function ( $query ) use ( &$break ) {
			if ( ! str_starts_with( $query, 'UPDATE' ) ) {
				return $query;
			}
			remove_filter( 'query', $break );
			return str_replace( 'WHERE b.id', 'WHERE b.no_such_column', $query );
		};
		add_filter( 'query', $break );
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $erase();
		$wpdb->suppress_errors( $suppressed );

		$this->assertWPError( $result );
		$this->assertSame( 'seb_erase_failed', $result->get_error_code() );
		$this->assertSame( array( "The personal data of booking {$id} could not be removed. Please try again." ), $result->get_error_messages() );
		$this->assertSame( $before, SEB_Booking::get( $id ) );
		$this->assertContains( 'old@example.com', array_column( $this->log_rows( $id ), 'recipient' ) );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $other ) ) );

		$again = $erase();
		$this->assertTrue( $again['items_removed'] );
		$this->assertTrue( $again['done'] );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
		$this->assertSame( array_fill( 0, $count, '' ), array_column( $this->log_rows( $id ), 'recipient' ) );
		$this->assertSame( array_fill( 0, $count, null ), array_column( $this->log_rows( $id ), 'message' ) );
	}

	/**
	 * A booking without any email in its mail log is anonymized too.
	 */
	public function test_booking_without_mail_log() {
		global $wpdb;

		$id = $this->add_booking( '2026-12-01' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->delete( SEB_Install::table_name( 'mail_log' ), array( 'booking_id' => $id ) );

		$this->assertTrue( SEB_Privacy::erase( 'guest@example.com', 1 )['items_removed'] );
		$this->assertTrue( SEB_Privacy::is_anonymized( SEB_Booking::get( $id ) ) );
	}
}
