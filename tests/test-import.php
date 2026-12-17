<?php
/**
 * Tests for importing the bookings of Appointment Hour Booking.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_AHB_Source, SEB_Importer, SEB_Booking::create_imported() and SEB_Import_Page.
 */
class SEB_Import_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session: capacity 8, deadline 3 days, 4 seats per booking,
	 * adults (counted) and small children (not counted).
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Creates the tables of the other plugin. Creating a table ends a transaction, so this is done once,
	 * before the tests start theirs.
	 */
	public static function set_up_before_class() {
		global $wpdb;

		parent::set_up_before_class();
		self::drop_source_tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- Tables of the other plugin, for the tests only.
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int(10) NOT NULL AUTO_INCREMENT, formid INT NOT NULL, time datetime NOT NULL, ipaddr VARCHAR(250) NOT NULL DEFAULT "", notifyto VARCHAR(250) NOT NULL DEFAULT "", data mediumtext, posted_data mediumtext, whoadded VARCHAR(250) NOT NULL DEFAULT "", UNIQUE KEY id (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $wpdb->prefix . 'cpappbk_messages' ) );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id mediumint(9) NOT NULL AUTO_INCREMENT, form_name VARCHAR(250) NOT NULL DEFAULT "", form_structure mediumtext, UNIQUE KEY id (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $wpdb->prefix . 'cpappbk_forms' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * Removes the tables of the other plugin.
	 */
	public static function tear_down_after_class() {
		self::drop_source_tables();
		parent::tear_down_after_class();
	}

	/**
	 * Drops the tables of the other plugin.
	 */
	private static function drop_source_tables() {
		global $wpdb;

		foreach ( array( 'cpappbk_messages', 'cpappbk_forms' ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Tables of the other plugin, for the tests only.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $name ) );
		}
	}

	/**
	 * Creates a form of the other plugin, the event and an administrator.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->create_form();

		$this->event_id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Winery tour',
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
						'key'    => 'child',
						'label'  => 'Child',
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
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox, the request and the menu.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test menu.
		parent::tear_down();
	}

	/**
	 * Adds the form to the other plugin.
	 */
	private function create_form() {
		global $wpdb;

		$structure = array(
			array(
				array(
					'name'  => 'fieldname1',
					'ftype' => 'fapp',
					'title' => 'Calendar',
				),
				array(
					'name'  => 'fieldname2',
					'ftype' => 'ftext',
					'title' => 'Full name',
				),
				array(
					'name'  => 'fieldname3',
					'ftype' => 'ftext',
					'title' => 'Phone number',
				),
				array(
					'name'  => 'fieldname4',
					'ftype' => 'ftext',
					'title' => 'Children',
				),
				array(
					'name'  => 'fieldname5',
					'ftype' => 'ftext',
					'title' => 'Allergies',
				),
			),
			array(),
		);
		$wpdb->insert(
			$wpdb->prefix . 'cpappbk_forms',
			array(
				'id'             => 1,
				'form_name'      => 'Tour form',
				'form_structure' => wp_json_encode( $structure ),
			)
		);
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
	 * An appointment as the other plugin saves it.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 * @return array<string, mixed>
	 */
	private function app( array $changes = array() ): array {
		return array_merge(
			array(
				'id'        => 1,
				'cancelled' => '',
				'service'   => 'Winery tour',
				'date'      => '2027-01-20',
				'slot'      => '11:00/12:00',
				'quant'     => 2,
			),
			$changes
		);
	}

	/**
	 * Saves a submission in the other plugin.
	 *
	 * @param array<int, array<string, mixed>> $apps    Appointments.
	 * @param array<string, mixed>             $answers Answers to change.
	 * @param string                           $email   Address.
	 * @return int ID.
	 */
	private function submit( array $apps, array $answers = array(), string $email = 'taro@example.com' ): int {
		global $wpdb;

		$data = array(
			'final_price' => '2000.00',
			'apps'        => $apps,
			'referrer'    => 'https://example.com/',
			'fieldname1'  => 'text of the appointment',
			'fieldname2'  => 'Taro Test',
			'fieldname3'  => '090-0000-0000',
		);
		$wpdb->insert(
			$wpdb->prefix . 'cpappbk_messages',
			array(
				'formid'      => 1,
				'time'        => '2026-12-01 09:30:00',
				'notifyto'    => $email,
				'posted_data' => serialize( array_merge( $data, $answers ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Format of the other plugin.
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Mapping used by most tests: adults from the quantity, children from a field.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 * @return array<string, mixed>
	 */
	private function mapping( array $changes = array() ): array {
		return array_merge(
			array(
				'services' => array(
					SEB_Importer::service_key( 1, 'Winery tour' ) => array(
						'event'  => $this->event_id,
						'people' => array(
							'adult' => 'quantity',
							'child' => 'field:fieldname4',
						),
					),
				),
				'forms'    => array(
					1 => array(
						'name'  => 'fieldname2',
						'phone' => 'fieldname3',
						'email' => SEB_Importer::EMAIL,
					),
				),
				'rest'     => true,
			),
			$changes
		);
	}

	/**
	 * Plans the import of everything in the other plugin.
	 *
	 * @param array<string, mixed> $mapping Values of the mapping to change.
	 * @return array<int, array<string, mixed>>
	 */
	private function plan( array $mapping = array() ): array {
		return SEB_Importer::plan( SEB_AHB_Source::read( '2027-01-05' )['orders'], $this->mapping( $mapping ), SEB_AHB_Source::forms(), $this->now() );
	}

	/**
	 * Imports everything.
	 *
	 * @param bool $warnings Whether bookings with a warning are imported too.
	 * @return array{saved: int, failed: int}
	 */
	private function import( bool $warnings = false ): array {
		return SEB_Importer::run( $this->plan(), get_current_user_id(), $warnings, $this->now() );
	}

	/**
	 * All saved bookings, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function bookings(): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', SEB_Install::table_name( 'bookings' ) ), ARRAY_A );
	}

	/**
	 * Only appointments from today on that are not cancelled are read; the rest is counted.
	 */
	public function test_reads_only_active_bookings_from_today_on() {
		global $wpdb;

		$today = $this->submit( array( $this->app( array( 'date' => '2027-01-05' ) ) ) );
		$this->submit( array( $this->app( array( 'date' => '2027-01-04' ) ) ) );
		$this->submit( array( $this->app( array( 'cancelled' => 'Cancelled' ) ) ) );
		$this->submit( array( $this->app( array( 'cancelled' => 'Cancelled by customer' ) ) ) );
		$this->submit( array( $this->app( array( 'cancelled' => 'Rejected' ) ) ) );
		$this->submit( array( $this->app() ), array(), SEB_AHB_Source::BLOCKED );
		$this->submit( array( $this->app() ), array( 'gdpr_anonymized' => '2027-01-01 00:00:00' ), '' );
		$wpdb->insert(
			$wpdb->prefix . 'cpappbk_messages',
			array(
				'formid'      => 1,
				'time'        => '2026-12-01 09:30:00',
				'posted_data' => 'a:1:{damaged',
			)
		);

		$read = SEB_AHB_Source::read( '2027-01-05' );

		$this->assertSame( array( $today ), array_column( $read['orders'], 'id' ) );
		$this->assertSame(
			array(
				'cancelled'  => 3,
				'blocked'    => 1,
				'anonymized' => 1,
				'unreadable' => 1,
			),
			$read['skipped']
		);
		$this->assertSame(
			array(
				'fieldname2' => 'Taro Test',
				'fieldname3' => '090-0000-0000',
			),
			$read['orders'][0]['answers'],
			'The price, the page and the calendar text are not answers.'
		);
	}

	/**
	 * Objects in the saved data are never created.
	 */
	public function test_objects_are_not_created() {
		$this->submit( array( $this->app() ), array( 'fieldname2' => new ArrayObject( array( 'x' ) ) ) );

		$this->assertSame( '', SEB_AHB_Source::read( '2027-01-05' )['orders'][0]['answers']['fieldname2'] );
	}

	/**
	 * An approved booking becomes confirmed, with the people, the answers and the date it was
	 * received. The limit per booking does not apply and no email is sent.
	 */
	public function test_imports_an_approved_booking() {
		$created = did_action( 'seb_booking_created' );
		$id      = $this->submit(
			array( $this->app( array( 'quant' => 6 ) ) ),
			array(
				'fieldname4' => '２名',
				'fieldname5' => 'Eggs &amp; milk',
			)
		);

		$this->assertSame(
			array(
				'saved'  => 1,
				'failed' => 0,
			),
			$this->import()
		);

		$booking = $this->bookings()[0];
		$this->assertSame( 'approved', $booking['status'] );
		$this->assertSame( '2027-01-20', $booking['event_date'] );
		$this->assertSame( '11:00:00', $booking['start_time'] );
		$this->assertSame(
			array(
				'adult' => 6,
				'child' => 2,
			),
			json_decode( $booking['quantities'], true )
		);
		$this->assertSame( '8', $booking['total_people'] );
		$this->assertSame( '6', $booking['counted_people'], 'Children use no seats.' );
		$this->assertSame( 'Taro Test', $booking['name'] );
		$this->assertSame( 'taro@example.com', $booking['email'] );
		$this->assertSame( '090-0000-0000', $booking['phone'] );
		$this->assertSame( 'Allergies: Eggs & milk', $booking['note'] );
		$this->assertSame( '2026-12-01 09:30:00', $booking['created_at'] );
		$this->assertSame( '2027-01-05 10:00:00', $booking['approved_at'] );
		$this->assertSame( (string) get_current_user_id(), $booking['created_by'] );
		$this->assertSame( sprintf( 'ahb:%d:2027-01-20:11:00:%d', $id, $this->event_id ), $booking['source_key'] );
		$this->assertSame( $created, did_action( 'seb_booking_created' ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * A pending booking stays pending and has not been approved by anyone.
	 */
	public function test_pending_stays_pending() {
		$this->submit( array( $this->app( array( 'cancelled' => 'Pending' ) ) ) );
		$this->import();

		$booking = $this->bookings()[0];
		$this->assertSame( 'pending', $booking['status'] );
		foreach ( array( 'approved_by', 'approved_at', 'updated_by', 'updated_at' ) as $column ) {
			$this->assertNull( $booking[ $column ], $column );
		}
	}

	/**
	 * Importing again adds only what is new, also when the plan is old.
	 */
	public function test_never_imports_twice() {
		$this->submit( array( $this->app() ) );
		$old = $this->plan();
		$this->import();

		$this->assertSame( array( 'done' ), array_column( $this->plan(), 'result' ) );
		$this->assertSame(
			array(
				'saved'  => 0,
				'failed' => 1,
			),
			SEB_Importer::run( $old, get_current_user_id(), true, $this->now() )
		);

		$this->submit( array( $this->app( array( 'date' => '2027-01-21' ) ) ) );
		$this->assertSame( 1, $this->import()['saved'] );
		$this->assertCount( 2, $this->bookings() );
	}

	/**
	 * One submission with two dates becomes two bookings. Services for adults and children at the same
	 * time become one booking, and a field is counted once.
	 */
	public function test_groups_the_appointments_of_a_submission() {
		$this->submit(
			array(
				$this->app( array( 'service' => 'Adult ticket' ) ),
				$this->app(
					array(
						'service'   => 'Child ticket',
						'quant'     => 1,
						'cancelled' => 'Pending',
					)
				),
				$this->app(
					array(
						'service' => 'Adult ticket',
						'date'    => '2027-01-21',
						'quant'   => 3,
					)
				),
			),
			array( 'fieldname4' => '1' )
		);
		$adult   = array(
			'event'  => $this->event_id,
			'people' => array(
				'adult' => 'quantity',
				'child' => 'field:fieldname4',
			),
		);
		$child   = array(
			'event'  => $this->event_id,
			'people' => array(
				'adult' => '',
				'child' => 'field:fieldname4',
			),
		);
		$entries = $this->plan(
			array(
				'services' => array(
					SEB_Importer::service_key( 1, 'Adult ticket' ) => $adult,
					SEB_Importer::service_key( 1, 'Child ticket' ) => $child,
				),
			)
		);

		$this->assertSame( array( 'ready', 'ready' ), array_column( $entries, 'result' ) );
		$this->assertSame( array( '2027-01-20', '2027-01-21' ), array_column( array_column( $entries, 'input' ), 'date' ) );
		$this->assertSame( array( 'Adult: 2 / Child: 1', 'Adult: 3 / Child: 1' ), array_column( $entries, 'people' ) );
		$this->assertSame( array( 'pending', 'approved' ), array_column( $entries, 'status' ) );
	}

	/**
	 * Services without an event are left out.
	 */
	public function test_service_without_event_is_left_out() {
		$this->submit( array( $this->app( array( 'service' => 'Lunch' ) ) ) );

		$this->assertSame( array(), $this->plan() );
	}

	/**
	 * Reads numbers of people without guessing.
	 *
	 * @dataProvider data_numbers
	 * @param string   $text     Answer.
	 * @param int|null $expected Number.
	 */
	public function test_read_number( string $text, ?int $expected ) {
		$this->assertSame( $expected, SEB_Importer::read_number( $text ) );
	}

	/**
	 * Answers and numbers.
	 *
	 * @return array<int, array{0: string, 1: int|null}>
	 */
	public static function data_numbers(): array {
		return array(
			array( '', 0 ),
			array( ' ', 0 ),
			array( '0', 0 ),
			array( '3', 3 ),
			array( '３名', 3 ),
			array( 'none', null ),
			array( '大人2・子ども1', null ),
			array( '1.5', null ),
			array( '-1', null ),
		);
	}

	/**
	 * Problems are shown instead of being saved.
	 */
	public function test_errors() {
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$this->submit( array( $this->app( array( 'slot' => '' ) ) ) );
		$this->submit( array( $this->app() ), array( 'fieldname4' => 'two and 1 or 2' ) );
		$this->submit( array( $this->app() ), array( 'fieldname2' => '' ) );

		$entries = $this->plan();

		$this->assertSame( array( 'error', 'error', 'error', 'error' ), array_column( $entries, 'result' ) );
		$this->assertSame( 'There is no session at this date and time.', $entries[0]['message'] );
		$this->assertSame( 'The start time could not be read.', $entries[1]['message'] );
		$this->assertStringContainsString( 'two and 1 or 2', $entries[2]['message'] );
		$this->assertSame( 'Taro Test', $entries[2]['input']['fields']['name'], 'The customer is shown, so staff can add the booking manually.' );
		$this->assertStringContainsString( 'Full name', $entries[3]['message'] );
		$this->assertSame( 0, $this->import( true )['saved'] );
		$this->assertSame( array(), $this->bookings() );
	}

	/**
	 * A telephone number that is not accepted goes to the remarks.
	 */
	public function test_unaccepted_answers_go_to_the_remarks() {
		$this->submit( array( $this->app() ), array( 'fieldname3' => 'call the hotel' ) );

		$this->assertSame( array( 'Phone number' ), $this->plan()[0]['moved'] );
		$this->import();

		$booking = $this->bookings()[0];
		$this->assertSame( '', $booking['phone'] );
		$this->assertSame( 'Phone number: call the hotel', $booking['note'] );
	}

	/**
	 * The seats of the bookings imported together are added up: with 8 seats, 5 and 3 fit, and one
	 * more does not. It is only saved after the administrator agrees.
	 */
	public function test_capacity_across_imported_bookings() {
		$this->submit( array( $this->app( array( 'quant' => 5 ) ) ) );
		$this->submit( array( $this->app( array( 'quant' => 3 ) ) ) );
		$this->submit( array( $this->app( array( 'quant' => 1 ) ) ) );

		$entries = $this->plan();
		$this->assertSame( array( 'ready', 'ready', 'warning' ), array_column( $entries, 'result' ) );
		$this->assertStringContainsString( 'Only 0 seats are left (capacity 8)', $entries[2]['message'] );

		$this->assertSame( 2, $this->import()['saved'] );
		$this->assertSame( array( 'done', 'done', 'warning' ), array_column( $this->plan(), 'result' ) );
		$this->assertSame( 1, $this->import( true )['saved'] );
		$this->assertSame( 9, SEB_Schedule::count_booked( $this->event_id, '2027-01-20', '11:00' ) );
	}

	/**
	 * A seat taken after the check is noticed when saving.
	 */
	public function test_seats_are_checked_again_when_saving() {
		$this->submit( array( $this->app( array( 'quant' => 8 ) ) ) );
		$old = $this->plan();
		$this->assertSame( 'ready', $old[0]['result'] );

		SEB_Booking::create_manual(
			array(
				'event'      => $this->event_id,
				'date'       => '2027-01-20',
				'time'       => '11:00',
				'quantities' => array( 'adult' => 1 ),
				'fields'     => array( 'name' => 'Phone Customer' ),
			),
			get_current_user_id(),
			false,
			$this->now()
		);

		$this->assertSame(
			array(
				'saved'  => 0,
				'failed' => 1,
			),
			SEB_Importer::run( $old, get_current_user_id(), false, $this->now() )
		);
	}

	/**
	 * A passed deadline does not matter, a closed day does.
	 */
	public function test_deadline_and_closure() {
		global $wpdb;

		$this->submit( array( $this->app( array( 'date' => '2027-01-06' ) ) ) );
		$this->submit( array( $this->app( array( 'date' => '2027-01-22' ) ) ) );
		$wpdb->insert( SEB_Install::table_name( 'closures' ), array( 'closure_date' => '2027-01-22' ) );

		$entries = $this->plan();

		$this->assertSame( array( 'ready', 'warning' ), array_column( $entries, 'result' ) );
		$this->assertSame( 'This day is a closed day.', $entries[1]['message'] );
	}

	/**
	 * Importing does not change the data of the other plugin.
	 */
	public function test_source_is_not_changed() {
		global $wpdb;

		$this->submit( array( $this->app() ) );
		$sql    = $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . 'cpappbk_messages' );
		$before = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$this->import();

		$this->assertSame( $before, $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
	}

	/**
	 * The menu is there for administrators, and only while there is data of the other plugin.
	 */
	public function test_menu() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$slugs = static function () {
			$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test menu.
			SEB_Import_Page::add_menu();
			return array_column( $GLOBALS['submenu'][ SEB_Event_Type::MENU_SLUG ] ?? array(), 2 );
		};

		$this->assertSame( array( SEB_Import_Page::SLUG ), $slugs() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$this->assertSame( array(), $slugs() );
		$this->assertSame( '', get_echo( array( 'SEB_Import_Page', 'render' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$prefix = $wpdb->prefix;
		// No table has this prefix.
		$wpdb->prefix = 'none_';
		$without      = $slugs();
		$wpdb->prefix = $prefix;
		$this->assertSame( array(), $without );
	}

	/**
	 * A step without a valid nonce is refused.
	 */
	public function test_nonce_is_required() {
		$this->submit( array( $this->app() ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array( 'seb_step' => 'import' );

		ob_start();
		try {
			SEB_Import_Page::render();
			$this->fail( 'The request should stop.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), $this->bookings() );
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * Goes through the screen: suggestions, the check without saving, and the import.
	 */
	public function test_screen() {
		$this->submit( array( $this->app() ), array( 'fieldname4' => '1' ) );
		$service = SEB_Importer::service_key( 1, 'Winery tour' );
		$show    = fn( array $post ) => get_echo( array( 'SEB_Import_Page', 'render_step' ), array( $post, $this->now() ) );

		$html = $show( array() );
		$this->assertStringContainsString( 'Step 1 of 3', $html );
		$this->assertMatchesRegularExpression( '/value="' . $this->event_id . '"\s+selected/', $html, 'The event is suggested.' );

		$post = array(
			'seb_step'  => 'sources',
			'seb_event' => array( $service => (string) $this->event_id ),
		);
		$html = $show( $post );
		$this->assertStringContainsString( 'Step 2 of 3', $html );
		$this->assertStringContainsString( 'Form field: Children', $html );
		$this->assertMatchesRegularExpression( '/value="fieldname2"\s+selected/', $html, 'The field with the same name is suggested.' );

		$post = array(
			'seb_step'   => 'check',
			'seb_event'  => $post['seb_event'],
			'seb_people' => array(
				$service => array(
					'adult' => 'quantity',
					'child' => 'field:fieldname4',
				),
			),
			'seb_field'  => array( 1 => array( 'name' => 'fieldname2' ) ),
		);
		$html = $show( $post );
		$this->assertStringContainsString( 'Step 3 of 3', $html );
		$this->assertStringContainsString( 'Can be imported: 1 booking<', $html );
		$this->assertStringContainsString( 'Adult: 2 / Child: 1', $html );
		$this->assertSame( array(), $this->bookings(), 'Checking saves nothing.' );

		$html = $show( array( 'seb_step' => 'import' ) + $post );
		$this->assertStringContainsString( 'Imported 1 booking.', $html );
		$this->assertStringContainsString( 'Already imported: 1 booking<', $html );
		$this->assertCount( 1, $this->bookings() );
	}

	/**
	 * Events and fields that cannot be chosen are ignored.
	 */
	public function test_unknown_choices_are_ignored() {
		$this->submit( array( $this->app() ) );
		$orders   = SEB_AHB_Source::read( '2027-01-05' )['orders'];
		$services = SEB_Importer::services( $orders );
		$service  = (string) array_key_first( $services );

		$mapping = SEB_Import_Page::read_mapping(
			array(
				'seb_event'  => array( $service => (string) $this->event_id ),
				'seb_people' => array( $service => array( 'adult' => 'field:final_price' ) ),
				'seb_field'  => array(
					1 => array(
						'name'  => 'final_price',
						'phone' => array( 'fieldname3' ),
					),
				),
			),
			$services,
			array( $this->event_id ),
			$orders,
			SEB_AHB_Source::forms()
		);

		$this->assertSame( '', $mapping['services'][ $service ]['people']['adult'] );
		$this->assertSame( '', $mapping['forms'][1]['name'] );
		$this->assertSame( '', $mapping['forms'][1]['phone'] );
	}
}
