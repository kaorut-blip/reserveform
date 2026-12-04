<?php
/**
 * Tests for the CSV download of the bookings list.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Bookings_Export.
 */
class SEB_Bookings_Export_Test extends WP_UnitTestCase {

	/**
	 * Event IDs keyed by name.
	 *
	 * @var array<string, int>
	 */
	private $events = array();

	/**
	 * Creates two events whose "Adult" categories have different keys.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );

		$this->events['tour']  = $this->event(
			'Test tour',
			array(
				array( 'adult', 'Adult', 1000, true ),
				array( 'child', 'Child', 500, false ),
			)
		);
		$this->events['night'] = $this->event(
			'Night walk',
			array(
				array( 'grown', 'Adult', 2000, true ),
				array( 'senior', 'Senior', 1500, true ),
			)
		);
		SEB_Settings::save( array( 'shop_phone' => '000-1111-2222' ) );
	}

	/**
	 * Empties the mailbox.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Creates an event with a daily 11:00 session.
	 *
	 * @param string                                       $title      Title.
	 * @param array<int, array{string, string, int, bool}> $categories Key, label, price, counts.
	 * @return int
	 */
	private function event( string $title, array $categories ): int {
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
				'categories'      => array_map(
					static fn( $category ) => array(
						'key'    => $category[0],
						'label'  => $category[1],
						'price'  => $category[2],
						'counts' => $category[3],
					),
					$categories
				),
			)
		);
		$wpdb->insert(
			SEB_Install::table_name( 'rules' ),
			array(
				'event_id'    => $id,
				'weekdays'    => '1,2,3,4,5,6,7,8',
				'start_times' => '["11:00"]',
			)
		);

		return $id;
	}

	/**
	 * Makes a booking and returns it as SEB_Booking::get() does.
	 *
	 * @param string             $event      Key of $this->events.
	 * @param array<string, int> $quantities People.
	 * @param string             $name       Name.
	 * @param string             $note       Note.
	 * @return array<string, mixed>
	 */
	private function book( string $event, array $quantities, string $name, string $note = '' ): array {
		global $wpdb;

		$number = SEB_Booking::create(
			array(
				'event'      => $this->events[ $event ],
				'date'       => '2027-01-10',
				'time'       => '11:00',
				'quantities' => $quantities,
				'fields'     => array(
					'name'      => $name,
					'name_kana' => 'Test Kana',
					'email'     => 'customer@example.com',
					'phone'     => '090-0000-1111',
					'note'      => $note,
					'agree'     => '1',
				),
			),
			new DateTimeImmutable( '2027-01-06 12:00', wp_timezone() )
		);
		$this->assertIsString( $number );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test lookup.
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE booking_number = %s', SEB_Install::table_name( 'bookings' ), $number ) );

		return SEB_Booking::get( $id );
	}

	/**
	 * Categories with the same name share a column; every form answer has its own column.
	 */
	public function test_rows() {
		$tour  = $this->book(
			'tour',
			array(
				'adult' => 2,
				'child' => 1,
			),
			'Test User',
			'=SUM(A1)'
		);
		$night = $this->book(
			'night',
			array(
				'grown'  => 1,
				'senior' => 1,
			),
			'Other User'
		);
		SEB_Booking::change_status( $night['id'], 'approved', '', 0, new DateTimeImmutable( '2027-01-07 09:30', wp_timezone() ) );
		$night = SEB_Booking::get( $night['id'] );

		// A category removed from the event, and a field removed from the form.
		$night['quantities']['gone'] = 1;
		$night['extra_fields'][]     = array(
			'key'   => 'custom_old',
			'label' => 'Old question',
			'value' => 'Web',
		);

		$fields   = SEB_Form_Fields::get_fields();
		$statuses = SEB_Booking_Query::status_labels();
		$rows     = SEB_Bookings_Export::rows( array( $tour, $night ) );

		$this->assertSame(
			array(
				'Booking number',
				'Status',
				'Event',
				'Date',
				'Start time',
				'Adult',
				'Child',
				'Senior',
				'gone',
				'Total people',
				'People counted toward capacity',
				'Price',
				$fields['name']['label'],
				$fields['name_kana']['label'],
				$fields['email']['label'],
				$fields['phone']['label'],
				$fields['note']['label'],
				$fields['agree']['label'],
				'Old question',
				'Received',
				'Approved at',
			),
			$rows[0]
		);
		$this->assertSame(
			array( $tour['booking_number'], $statuses['pending'], 'Test tour', '2027-01-10', '11:00', 2, 1, '', '', 3, 2, 2500, 'Test User', 'Test Kana', 'customer@example.com', '090-0000-1111', '=SUM(A1)', 'Yes', '', '2027-01-06 12:00:00', '' ),
			$rows[1]
		);
		$this->assertSame(
			array( $night['booking_number'], $statuses['approved'], 'Night walk', '2027-01-10', '11:00', 1, '', 1, 1, 2, 2, 3500, 'Other User', 'Test Kana', 'customer@example.com', '090-0000-1111', '', 'Yes', 'Web', '2027-01-06 12:00:00', '2027-01-07 09:30:00' ),
			$rows[2]
		);

		$this->assertCount( 1, SEB_Bookings_Export::rows( array() ), 'Only the header without bookings.' );
	}

	/**
	 * The file opens in spreadsheets without broken characters or formulas.
	 */
	public function test_csv() {
		$csv = SEB_Bookings_Export::csv(
			array(
				array( 'Name', 'a,b', 'say "hi"', '予約' ),
				array( 12, '=1+2', '-x', '@y', "+1\nz", "line\r\nbreak", '' ),
			)
		);

		$this->assertSame(
			"\xEF\xBB\xBF" . 'Name,"a,b","say ""hi""",予約' . "\r\n12,'=1+2,'-x,'@y,\"'+1\nz\",\"line\r\nbreak\",\r\n",
			$csv
		);
		$this->assertSame( 'bookings-20270106-0905.csv', SEB_Bookings_Export::filename( new DateTimeImmutable( '2027-01-06 09:05', wp_timezone() ) ) );
	}

	/**
	 * All matching bookings are exported, in the list's order, from a link with a nonce.
	 */
	public function test_find_all_and_url() {
		$first  = $this->book( 'tour', array( 'adult' => 1 ), 'Test User' );
		$second = $this->book( 'night', array( 'grown' => 1 ), 'Other User' );
		SEB_Booking::change_status( $second['id'], 'declined' );

		$all = SEB_Booking_Query::find_all( SEB_Booking_Query::sanitize_filters( array() ), 'created_at', 'asc' );
		$this->assertSame( array( $first['id'], $second['id'] ), array_column( $all, 'id' ) );
		$this->assertSame(
			array(
				'adult' => 1,
				'child' => 0,
			),
			$all[0]['quantities']
		);

		$pending = SEB_Booking_Query::find_all( SEB_Booking_Query::sanitize_filters( array( 'status' => 'pending' ) ) );
		$this->assertSame( array( $first['id'] ), array_column( $pending, 'id' ) );

		$url = SEB_Bookings_Export::url(
			array(
				'status' => 'pending',
				's'      => 'Test User',
				'paged'  => 3,
			)
		);
		$this->assertStringContainsString( 'wp-admin/admin-post.php?action=seb_export_bookings&status=pending&s=Test+User&_wpnonce=', $url );
		$this->assertStringNotContainsString( 'paged', $url );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'Test User', $query['s'] );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'], SEB_Bookings_Export::ACTION ) );
	}

	/**
	 * Counts, the list and the CSV agree, also for search words with symbols, spaces and Japanese.
	 */
	public function test_counts_and_search_words() {
		$names = array( '山田 花子', 'A&B #1', '100% Tour', 'C+D', 'Plain Name' );
		$ids   = array();
		foreach ( $names as $name ) {
			$ids[ $name ] = $this->book( 'tour', array( 'adult' => 1 ), $name )['id'];
		}
		$night = $this->book( 'night', array( 'grown' => 1 ), 'Night Guest' )['id'];
		SEB_Booking::change_status( $ids['C+D'], 'declined' );

		$none = SEB_Booking_Query::sanitize_filters( array() );
		$this->assertSame( 6, SEB_Booking_Query::find( $none )['total'] );
		$this->assertSame( 6, SEB_Booking_Query::count_by_status( $none )['all'] );

		$many = SEB_Booking_Query::sanitize_filters(
			array(
				'status' => 'pending',
				'event'  => $this->events['tour'],
				'from'   => '2027-01-10',
				'to'     => '2027-01-10',
				'time'   => '11:00',
			)
		);
		$this->assertSame( 4, SEB_Booking_Query::find( $many )['total'] );
		$this->assertSame( 5, SEB_Booking_Query::count_by_status( $many )['all'], 'The status counts ignore the status filter.' );
		$this->assertNotContains( $night, array_column( SEB_Booking_Query::find_all( $many ), 'id' ) );

		$words = array(
			'山田 花子'  => array( $ids['山田 花子'] ),
			'A&B #1' => array( $ids['A&B #1'] ),
			'100%'   => array( $ids['100% Tour'] ),
			'C+D'    => array( $ids['C+D'] ),
			'_'      => array(),
		);
		foreach ( $words as $word => $expected ) {
			$url = SEB_Bookings_Export::url( array( 's' => $word ) );
			wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$this->assertSame( $word, $query['s'], 'The link keeps the search word.' );

			$filters = SEB_Booking_Query::sanitize_filters( $query );
			$list    = SEB_Booking_Query::find( $filters, 1, 20, 'created_at', 'asc' );
			$this->assertSame( $expected, array_map( 'intval', array_column( $list['items'], 'id' ) ), $word );
			$this->assertSame( count( $expected ), $list['total'], $word );
			$this->assertSame( $expected, array_column( SEB_Booking_Query::find_all( $filters, 'created_at', 'asc' ), 'id' ), $word );
			$this->assertCount( count( $expected ) + 1, SEB_Bookings_Export::rows( SEB_Booking_Query::find_all( $filters ) ), $word );
		}

		foreach ( array( array( 'created_at', 'desc' ), array( 'event_date', 'asc' ) ) as $sort ) {
			$list = SEB_Booking_Query::find( $none, 1, 20, $sort[0], $sort[1] );
			$this->assertSame( array_map( 'intval', array_column( $list['items'], 'id' ) ), array_column( SEB_Booking_Query::find_all( $none, $sort[0], $sort[1] ), 'id' ), implode( ' ', $sort ) );
		}
	}

	/**
	 * One item of extra_fields.
	 *
	 * @param string      $key   Field key.
	 * @param string      $label Label when the booking was made.
	 * @param string|null $type  Type when the booking was made, or null for answers saved before types were.
	 * @param string      $value Answer.
	 * @return array<string, string>
	 */
	private function extra( string $key, string $label, ?string $type, string $value ): array {
		$extra = array(
			'key'   => $key,
			'label' => $label,
		);
		if ( null !== $type ) {
			$extra['type'] = $type;
		}
		$extra['value'] = $value;

		return $extra;
	}

	/**
	 * Answers keep the meaning they had when the booking was made, in the CSV, the details and emails.
	 */
	public function test_answers_keep_their_type() {
		$booking = $this->book( 'tour', array( 'adult' => 1 ), 'Test User' );
		$agree   = array_values( array_filter( $booking['extra_fields'], static fn( $extra ) => 'agree' === $extra['key'] ) );
		$this->assertSame( 'checkbox', $agree[0]['type'], 'The type is saved with the answer.' );

		// Later, the text field "custom_text" becomes a checkbox, and "custom_news" is deleted.
		$saved   = array_values( SEB_Form_Fields::get_fields() );
		$saved[] = array(
			'key'      => 'custom_text',
			'type'     => 'checkbox',
			'label'    => 'Comment',
			'required' => false,
			'visible'  => true,
			'options'  => array(),
		);
		update_option( SEB_Form_Fields::OPTION, $saved );

		$booking['extra_fields'] = array(
			$this->extra( 'agree', 'Agree', null, '1' ),
			$this->extra( 'custom_text', 'Comment', 'text', '1' ),
			$this->extra( 'custom_news', 'News', 'checkbox', '' ),
			$this->extra( 'custom_flag', 'Flag', 'checkbox', '1' ),
			$this->extra( 'custom_old', 'Old', null, '1' ),
		);

		$rows = SEB_Bookings_Export::rows( array( $booking ) );
		$csv  = array_combine( $rows[0], $rows[1] );

		$this->assertSame( 'Yes', $csv[ SEB_Form_Fields::get_fields()['agree']['label'] ], 'Built-in checkbox saved without a type.' );
		$this->assertSame( '1', $csv['Comment'], 'Text then, so not turned into "Yes".' );
		$this->assertSame( 'No', $csv['News'], 'A deleted checkbox.' );
		$this->assertSame( 'Yes', $csv['Flag'] );
		$this->assertSame( '1', $csv['Old'], 'No type saved: the value as it is.' );

		$details = array_column( SEB_Booking::detail_rows( $booking ), 1, 0 );
		$this->assertSame( 'Yes', $details['Agree'] );
		$this->assertSame( '1', $details['Comment'] );
		$this->assertSame( 'No', $details['News'] );
		$this->assertSame( 'Yes', $details['Flag'] );
		$this->assertSame( '1', $details['Old'] );
	}

	/**
	 * The file written row by row is the same as the rows built at once.
	 */
	public function test_output_row_by_row() {
		$this->book( 'tour', array( 'adult' => 2 ), 'Test User', 'Comma, "quote"' );
		$plus          = $this->book( 'night', array( 'grown' => 1 ), 'Other User' );
		$filters       = SEB_Booking_Query::sanitize_filters( array() );
		$plus['phone'] = '+81-90-0000-1111';

		ob_start();
		SEB_Bookings_Export::output( $filters, 'event_date', 'asc' );
		$written = ob_get_clean();
		$this->assertSame( SEB_Bookings_Export::csv( SEB_Bookings_Export::rows( SEB_Booking_Query::find_all( $filters, 'event_date', 'asc' ) ) ), $written );
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $written );
		$this->assertSame( 3, substr_count( $written, "\r\n" ) );

		$this->assertStringContainsString( ",'+81-90-0000-1111,", SEB_Bookings_Export::csv( SEB_Bookings_Export::rows( array( $plus ) ) ), 'Phone numbers starting with + get an apostrophe too.' );
	}

	/**
	 * 3,000 bookings with long answers are written within 128 MB, each once, in order.
	 */
	public function test_large_export() {
		global $wpdb;

		$extra = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$extra[] = array(
				'key'   => 'custom_' . $i,
				'label' => 'Question ' . $i,
				'type'  => 'textarea',
				'value' => str_repeat( 'あ', 333 ),
			);
		}
		$json = wp_json_encode( $extra, JSON_UNESCAPED_UNICODE );
		for ( $i = 0; $i < 3000; $i++ ) {
			// Every booking received at the same time, so the order depends on the ID across batches.
			$wpdb->insert(
				SEB_Install::table_name( 'bookings' ),
				array(
					'booking_number' => sprintf( 'T%05d', $i ),
					'event_id'       => $this->events['tour'],
					'event_date'     => '2027-01-10',
					'start_time'     => '11:00:00',
					'quantities'     => '{"adult":1}',
					'total_people'   => 1,
					'counted_people' => 1,
					'name'           => 'Test User',
					'name_kana'      => 'Test Kana',
					'email'          => 'customer@example.com',
					'phone'          => '090-0000-1111',
					'note'           => '',
					'extra_fields'   => $json,
					'status'         => 'pending',
					'token'          => 'test',
					'created_at'     => '2027-01-06 12:00:00',
				)
			);
		}

		if ( memory_get_usage() > 80 * MB_IN_BYTES ) {
			$this->markTestSkipped( 'The test run already uses too much memory to check the limit.' );
		}
		$limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '128M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The limit is what this test checks.

		$numbers = array();
		$rest    = '';
		ob_start(
			static function ( $buffer ) use ( &$numbers, &$rest ) {
				$lines = explode( "\r\n", $rest . $buffer );
				$rest  = array_pop( $lines );
				foreach ( $lines as $line ) {
					$numbers[] = strstr( $line, ',', true );
				}
				return '';
			},
			65536
		);
		SEB_Bookings_Export::output( SEB_Booking_Query::sanitize_filters( array() ), 'created_at', 'asc' );
		ob_end_flush();
		ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the limit.

		$this->assertSame( '', $rest );
		$this->assertSame( "\xEF\xBB\xBFBooking number", array_shift( $numbers ) );
		$this->assertCount( 3000, $numbers );
		$this->assertCount( 3000, array_unique( $numbers ), 'No booking twice.' );
		$this->assertSame( 'T00000', $numbers[0] );
		$this->assertSame( 'T02999', $numbers[2999] );
	}

	/**
	 * People who cannot see bookings, and links without a valid nonce, get no file.
	 */
	public function test_permissions() {
		$this->assertSame( 10, has_action( 'admin_post_' . SEB_Bookings_Export::ACTION, array( 'SEB_Bookings_Export', 'handle' ) ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_' . SEB_Bookings_Export::ACTION ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			SEB_Bookings_Export::handle();
			$this->fail( 'Subscribers cannot download.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Sorry, you are not allowed to see bookings.', $e->getMessage() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$_REQUEST['_wpnonce'] = 'wrong';
		$this->expectException( WPDieException::class );
		SEB_Bookings_Export::handle();
	}
}
