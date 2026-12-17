<?php
/**
 * Tests that failed queries leave no personal data in the error log or on the screen.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_DB, and the queries that go through it. All personal data here is fictitious.
 */
class SEB_DB_Test extends WP_UnitTestCase {

	/**
	 * Email address of the customer.
	 */
	const EMAIL = 'hanako@example.com';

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
				'post_title' => 'Harbor tour',
			)
		);
		SEB_Event_Type::save_settings(
			$this->event_id,
			array(
				'capacity'        => 8,
				'max_per_booking' => 4,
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
		SEB_Settings::save( array( 'shop_phone' => '000-1111-2222' ) );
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
	 * The time used by the tests: 2027-01-05 10:00.
	 *
	 * @return DateTimeImmutable
	 */
	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-01-05 10:00', wp_timezone() );
	}

	/**
	 * Input of a booking.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>
	 */
	private function input( string $name = 'Hanako Test' ): array {
		return array(
			'event'      => $this->event_id,
			'date'       => '2027-01-20',
			'time'       => '11:00',
			'quantities' => array( 'adult' => 2 ),
			'fields'     => array(
				'name'      => $name,
				'name_kana' => 'Hanako Kana',
				'email'     => self::EMAIL,
				'phone'     => '090-0000-5555',
				'note'      => 'Allergic to nuts',
				'agree'     => '1',
			),
		);
	}

	/**
	 * Adds a confirmed booking and returns its ID.
	 *
	 * @return int
	 */
	private function book(): int {
		$saved = SEB_Booking::create_manual( $this->input(), 1, true, $this->now() );
		$this->assertIsArray( $saved );

		return $saved['id'];
	}

	/**
	 * Runs something while WordPress logs and shows database errors, and checks what is logged and shown.
	 *
	 * @param callable $run      What to run.
	 * @param string[] $expected The only lines that may be logged, as "number (task)".
	 * @param string   $start    Queries that start with this (and contain $part) fail. Empty: none fails.
	 * @param string   $part     See $start.
	 * @return mixed What $run returned.
	 */
	private function watch( callable $run, array $expected, string $start = '', string $part = '' ) {
		global $wpdb;

		// Like a table that is missing: the query fails in MySQL with error 1146.
		$break = static function ( $query ) use ( $start, $part ) {
			if ( '' === $start || ! str_starts_with( $query, $start ) || ! str_contains( $query, $part ) ) {
				return $query;
			}
			return str_replace( array( SEB_Install::table_name( 'bookings' ), SEB_Install::table_name( 'mail_log' ) ), 'seb_no_such_table', $query );
		};
		$log   = wp_tempnam( 'seb-db-log' );

		// phpcs:disable WordPress.PHP.IniSet -- Catches the error log of this test.
		$old_log      = ini_set( 'error_log', $log );
		$old_suppress = $wpdb->suppress_errors( false );
		$old_show     = $wpdb->show_errors();
		add_filter( 'query', $break );
		ob_start();
		try {
			$result = $run();
			$after  = array( $wpdb->suppress_errors, $wpdb->show_errors );
		} finally {
			$shown = ob_get_clean();
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $old_suppress );
			$wpdb->show_errors( $old_show );
			ini_set( 'error_log', (string) $old_log );
		}
		// phpcs:enable WordPress.PHP.IniSet
		$logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		wp_delete_file( $log );

		$lines = preg_split( '/\R/', $logged, -1, PREG_SPLIT_NO_EMPTY );
		$this->assertSame(
			array_map( static fn( $line ) => "Simple Event Booking: database error {$line}. The query is left out because it contains personal data.", $expected ),
			array_map( static fn( $line ) => preg_replace( '/^\[[^\]]+\] /', '', $line ), $lines )
		);
		$this->assertSame( '', $shown, 'Nothing is shown.' );
		$this->assertSame( array( false, true ), $after, 'The settings are the same as before.' );

		return $result;
	}

	/**
	 * The booking form: the customer sees the same message as always.
	 */
	public function test_booking_form() {
		$result = $this->watch( fn() => SEB_Booking::create( $this->input(), $this->now() ), array( '1146 (booking_insert)' ), 'INSERT INTO', self::EMAIL );

		$this->assertWPError( $result );
		$this->assertSame( 'seb_not_saved', $result->get_error_code() );
		$this->assertSame( 'Your booking could not be saved. Please try again.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		$this->assertSame( 0, SEB_Booking_Query::find( SEB_Booking_Query::sanitize_filters( array() ) )['total'] );
	}

	/**
	 * A booking added by staff.
	 */
	public function test_manual_booking() {
		$result = $this->watch( fn() => SEB_Booking::create_manual( $this->input(), 1, true, $this->now() ), array( '1146 (booking_insert)' ), 'INSERT INTO', self::EMAIL );

		$this->assertWPError( $result );
		$this->assertSame( 'seb_not_saved', $result->get_error_code() );
	}

	/**
	 * A change of a booking. The log has the booking ID.
	 */
	public function test_edit() {
		$id      = $this->book();
		$before  = SEB_Booking::get( $id );
		$version = SEB_Booking::version( $before );
		$update  = fn() => SEB_Booking::update( $id, $this->input( 'Hanako Changed' ), $version, 1, true, $this->now() );
		$result  = $this->watch( $update, array( "1146 (booking_update, booking {$id})" ), 'UPDATE', 'Hanako Changed' );

		$this->assertWPError( $result );
		$this->assertSame( 'seb_changed', $result->get_error_code() );
		$this->assertSame( $before, SEB_Booking::get( $id ) );
	}

	/**
	 * The mail log. The email itself was sent.
	 */
	public function test_mail_log() {
		$id     = $this->book();
		$result = $this->watch( static fn() => SEB_Mailer::send( $id, 'declined', 'Sorry, Hanako.' ), array( "1146 (mail_log_insert, booking {$id})" ), 'INSERT INTO', self::EMAIL );

		$this->assertTrue( $result );
		$this->assertSame( array(), SEB_Mailer::get_log( $id ) );
	}

	/**
	 * Searches of the bookings list, which can be a name, a phone number or an email address.
	 *
	 * @dataProvider data_searches
	 * @param string $search Search text.
	 */
	public function test_search( string $search ) {
		$this->book();
		$filters = SEB_Booking_Query::sanitize_filters( array( 's' => $search ) );
		$run     = static fn() => array( SEB_Booking_Query::find( $filters ), SEB_Booking_Query::count_by_status( $filters )['all'], SEB_Booking_Query::find_all( $filters ) );

		$result = $this->watch( $run, array_fill( 0, 4, '1146 (booking_search)' ), 'SELECT', $search );
		$this->assertSame(
			array(
				array(
					'items' => array(),
					'total' => 0,
				),
				0,
				array(),
			),
			$result
		);

		$result = $this->watch( $run, array() );
		$this->assertSame( array( 1, 1, 1 ), array( $result[0]['total'], $result[1], count( $result[2] ) ) );
	}

	/**
	 * Search texts.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_searches(): array {
		return array(
			'name'  => array( 'Hanako' ),
			'phone' => array( '090-0000-5555' ),
			'email' => array( self::EMAIL ),
		);
	}

	/**
	 * The personal data tools of WordPress look for an email address.
	 */
	public function test_privacy_tools() {
		$id = $this->book();
		SEB_Mailer::send( $id, 'declined' );

		$bookings = '`' . SEB_Install::table_name( 'bookings' ) . '`';
		$mail_log = '`' . SEB_Install::table_name( 'mail_log' ) . '`';
		$export   = static fn() => SEB_Privacy::export( self::EMAIL );
		$this->watch( $export, array( '1146 (privacy_bookings)' ), "SELECT * FROM {$bookings}", self::EMAIL );
		$this->watch( $export, array( "1146 (privacy_mail_log, booking {$id})" ), "SELECT * FROM {$mail_log}", self::EMAIL );
		$this->watch( $export, array( '1146 (privacy_mail_log)' ), 'SELECT l.* FROM', self::EMAIL );
		$this->assertCount( 2, $this->watch( $export, array() )['data'] );

		// The address is a condition of the update that anonymizes a booking.
		$erase  = static fn() => SEB_Privacy::erase( self::EMAIL );
		$result = $this->watch( $erase, array( "1146 (privacy_booking_erase, booking {$id})" ), "UPDATE {$bookings}", self::EMAIL );
		$this->assertSame( array( "The personal data of booking {$id} could not be removed. Please try again." ), $result->get_error_messages() );

		// The last step clears the address in the mail log of other bookings.
		$result = $this->watch( $erase, array( '1146 (privacy_mail_log_erase)' ), "UPDATE {$mail_log}", self::EMAIL );
		$this->assertSame( array( 'Some sent email records could not be cleared. Please try again.' ), $result->get_error_messages() );
	}

	/**
	 * Without an error nothing is logged, and everything is saved.
	 */
	public function test_success() {
		$number = $this->watch( fn() => SEB_Booking::create( $this->input(), $this->now() ), array() );
		$this->assertIsString( $number );

		$id      = (int) SEB_Booking_Query::find( SEB_Booking_Query::sanitize_filters( array( 's' => $number ) ) )['items'][0]['id'];
		$version = SEB_Booking::version( SEB_Booking::get( $id ) );
		$result  = $this->watch( fn() => SEB_Booking::update( $id, $this->input( 'Hanako Changed' ), $version, 1, true, $this->now() ), array() );
		$this->assertIsArray( $result );
		$this->assertSame( 'Hanako Changed', SEB_Booking::get( $id )['name'] );
	}

	/**
	 * Messages of MySQL can quote a value ("Duplicate entry '…'"), so they are not logged either.
	 */
	public function test_message_of_mysql() {
		global $wpdb;

		$id     = $this->book();
		$insert = static fn() => $wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'id'   => $id,
				'name' => 'Hanako Test',
			)
		);
		$result = $this->watch( static fn() => SEB_DB::run_private( $insert, 'test' ), array( '1062 (test)' ) );

		$this->assertFalse( $result );
		$this->assertStringContainsString( "'{$id}'", $wpdb->last_error );
	}

	/**
	 * WordPress refuses a value that is too long before the query is sent.
	 */
	public function test_refused_by_wordpress() {
		global $wpdb;

		$insert = static fn() => $wpdb->insert( SEB_Install::table_name( 'bookings' ), array( 'name' => str_repeat( 'Hanako', 100 ) ) );

		$this->assertFalse( $this->watch( static fn() => SEB_DB::run_private( $insert, 'test' ), array( '0 (test)' ) ) );
	}

	/**
	 * Also after an exception the setting is the same as before.
	 */
	public function test_exception() {
		$caught = $this->watch(
			static function () {
				try {
					SEB_DB::run_private(
						static function () {
							throw new RuntimeException( 'Stopped.' );
						},
						'test'
					);
				} catch ( RuntimeException $e ) {
					return $e->getMessage();
				}
			},
			array()
		);

		$this->assertSame( 'Stopped.', $caught );
	}

	/**
	 * If database errors were already turned off, they stay off and nothing is logged.
	 */
	public function test_already_suppressed() {
		global $wpdb;

		$result = $this->watch(
			static function () use ( $wpdb ) {
				$wpdb->suppress_errors( true );
				$result = SEB_DB::run_private( static fn() => $wpdb->query( 'SELECT 1 FROM seb_no_such_table' ), 'test' );

				return array( $result, $wpdb->suppress_errors( false ) );
			},
			array()
		);

		$this->assertSame( array( false, true ), $result );
	}
}
