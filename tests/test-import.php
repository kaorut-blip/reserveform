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
				'id'           => 1,
				'cancelled'    => '',
				'serviceindex' => 0,
				'service'      => 'Winery tour',
				'date'         => '2027-01-20',
				'slot'         => '11:00/12:00',
				'field'        => 'fieldname1',
				'quant'        => 2,
				'sid'          => crc32( $changes['service'] ?? 'Winery tour' ),
			),
			$changes
		);
	}

	/**
	 * Key of a service in the mapping.
	 *
	 * @param string                $service Name.
	 * @param array<string, string> $changes Values to change.
	 * @return string
	 */
	private function key( string $service = 'Winery tour', array $changes = array() ): string {
		$app = array(
			'service' => $service,
			'field'   => 'fieldname1',
			'sid'     => (string) crc32( $service ),
			'index'   => '0',
		);

		return SEB_Importer::service_key( 1, array_merge( $app, $changes ) );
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
					$this->key() => array(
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
	 * @param array<string, mixed> $mapping  Values of the mapping to change.
	 * @param bool                 $warnings Whether bookings with a warning are imported too.
	 * @return array<int, array<string, mixed>>
	 */
	private function plan( array $mapping = array(), bool $warnings = false ): array {
		return SEB_Importer::plan( SEB_AHB_Source::read( '2027-01-05' )['orders'], $this->mapping( $mapping ), SEB_AHB_Source::forms(), $warnings, $this->now() );
	}

	/**
	 * Imports everything.
	 *
	 * @param bool                 $warnings Whether bookings with a warning are imported too.
	 * @param array<string, mixed> $mapping  Values of the mapping to change.
	 * @return array{saved: int, failed: array<int, array<string, mixed>>}
	 */
	private function import( bool $warnings = false, array $mapping = array() ): array {
		return $this->save_batch( $this->plan( $mapping, $warnings ), $warnings );
	}

	/**
	 * Saves the next batch of a plan.
	 *
	 * @param array<int, array<string, mixed>> $entries  Plan.
	 * @param bool                             $warnings Whether bookings with a warning are imported too.
	 * @return array{saved: int, failed: array<int, array<string, mixed>>}
	 */
	private function save_batch( array $entries, bool $warnings = false ): array {
		return SEB_Importer::run( SEB_Importer::batch( $entries, $warnings ), get_current_user_id(), $this->now() );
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
				'failed' => array(),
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
		$this->assertSame( '2026-12-01 09:30:00', $booking['approved_at'], 'Not the time of the import.' );
		$this->assertNull( $booking['approved_by'] );
		$this->assertSame( '2027-01-05 10:00:00', $booking['updated_at'] );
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
	 * Bookings for tomorrow get their reminder, also if they are imported after the reminder hour (10:00)
	 * of today. As for other bookings, one that was made after that hour does not.
	 */
	public function test_reminder_for_imported_bookings() {
		global $wpdb;

		$tomorrow = array( $this->app( array( 'date' => '2027-01-06' ) ) );
		$times    = array(
			'long ago'     => '2026-12-01 09:30:00',
			'just before'  => '2027-01-05 09:59:59',
			'at that hour' => '2027-01-05 10:00:00',
		);
		$reminded = array();
		foreach ( $times as $name => $time ) {
			$wpdb->update( $wpdb->prefix . 'cpappbk_messages', array( 'time' => $time ), array( 'id' => $this->submit( $tomorrow, array( 'fieldname2' => $name ) ) ) );
		}
		$this->submit( array( $this->app( array( 'date' => '2027-01-07' ) ) ), array( 'fieldname2' => 'the day after' ) );
		$this->submit( array( $this->app( array( 'date' => '2027-01-06', 'cancelled' => 'Pending' ) ) ), array( 'fieldname2' => 'pending' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
		$evening = new DateTimeImmutable( '2027-01-05 18:30', wp_timezone() );

		$entries = SEB_Importer::batch( $this->plan( array(), true ), true );
		$this->assertSame( 5, SEB_Importer::run( $entries, get_current_user_id(), $evening )['saved'] );

		$names = array_column( $this->bookings(), 'name', 'id' );
		foreach ( SEB_Cron::reminders_to_send( $evening ) as $id ) {
			$reminded[] = $names[ $id ];
		}
		$this->assertSame( array( 'long ago', 'just before' ), $reminded );
	}

	/**
	 * The details tell that the booking was confirmed before the import, until staff approve one here.
	 */
	public function test_details_of_the_approval() {
		$this->submit( array( $this->app() ) );
		$this->submit( array( $this->app( array( 'cancelled' => 'Pending' ) ) ) );
		$this->import();
		list( $approved, $pending ) = array_column( $this->bookings(), 'id' );

		$method = new ReflectionMethod( 'SEB_Bookings_Page', 'render_details' );
		$method->setAccessible( true );
		$show = static fn( $id ) => get_echo( static fn() => $method->invoke( null, SEB_Booking::get( (int) $id ) ) );

		$this->assertStringContainsString( 'Before the import (time and person are not known)', $show( $approved ) );
		$this->assertStringNotContainsString( 'Unknown user', $show( $approved ) );
		$this->assertStringNotContainsString( 'Before the import', $show( $pending ) );

		// Confirmation emails need the phone number of the shop.
		SEB_Settings::save( array( 'shop_phone' => '000-1111-2222' ) + SEB_Settings::get() );
		SEB_Booking::change_status( (int) $pending, 'approved', '', get_current_user_id(), $this->now() );
		$this->assertSame( 'approved', SEB_Booking::get( (int) $pending )['status'] );
		$this->assertStringNotContainsString( 'Before the import', $show( $pending ) );
	}

	/**
	 * Importing again adds only what is new, also when the plan is old.
	 */
	public function test_never_imports_twice() {
		$this->submit( array( $this->app() ) );
		$old = $this->plan();
		$this->import();

		$this->assertSame( array( 'done' ), array_column( $this->plan(), 'result' ) );
		$result = $this->save_batch( $old );
		$this->assertSame( 0, $result['saved'] );
		$this->assertSame( array( 'This booking was already imported.' ), array_column( $result['failed'], 'message' ) );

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
					$this->key( 'Adult ticket' ) => $adult,
					$this->key( 'Child ticket' ) => $child,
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
		$this->assertStringStartsWith( 'There is no session at this date and time. To import it, choose', $entries[0]['message'] );
		$this->assertTrue( $entries[0]['missing'] );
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

		// Accepting warnings in general does not accept one that was not in the list.
		$result = $this->save_batch( $old, true );
		$this->assertSame( 0, $result['saved'] );
		$this->assertStringContainsString( 'Only 7 seats are left', $result['failed'][0]['message'] );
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
		$service = $this->key();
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

		$html = $show( $this->press_import( $html ) );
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
		$services = SEB_Importer::services( $orders, SEB_AHB_Source::forms() );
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

	/**
	 * Changes the form of the other plugin.
	 *
	 * @param array<int, array<string, mixed>> $fields Fields.
	 */
	private function change_form( array $fields ) {
		global $wpdb;

		$wpdb->update( $wpdb->prefix . 'cpappbk_forms', array( 'form_structure' => wp_json_encode( array( $fields, array() ) ) ), array( 'id' => 1 ) );
	}

	/**
	 * A calendar of the other plugin with services called "Tour".
	 *
	 * @param string $name Field name.
	 * @param int[]  $ids  IDs of the services.
	 * @return array<string, mixed>
	 */
	private function calendar( string $name, array $ids ): array {
		return array(
			'name'     => $name,
			'ftype'    => 'fapp',
			'title'    => 'Calendar',
			'services' => array_map(
				static fn( $id ) => array(
					'name' => 'Tour',
					'idx'  => $id,
				),
				$ids
			),
		);
	}

	/**
	 * A second event like the first one.
	 *
	 * @return int ID.
	 */
	private function second_event(): int {
		global $wpdb;

		$id = self::factory()->post->create(
			array(
				'post_type'  => SEB_Event_Type::POST_TYPE,
				'post_title' => 'Vineyard walk',
			)
		);
		SEB_Event_Type::save_settings( $id, SEB_Event_Type::get_settings( $this->event_id ) );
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
	 * Mapping of a service to an event, adults from the quantity.
	 *
	 * @param int $event Event.
	 * @return array<string, mixed>
	 */
	private function to_event( int $event ): array {
		return array(
			'event'  => $event,
			'people' => array( 'adult' => 'quantity' ),
		);
	}

	/**
	 * Adds a checkbox to the booking form.
	 *
	 * @param bool $note Whether the remarks field is shown.
	 */
	private function add_checkbox( bool $note = true ) {
		$fields = array_values( SEB_Form_Fields::get_fields() );
		foreach ( $fields as $i => $field ) {
			if ( 'note' === $field['key'] ) {
				$fields[ $i ]['visible'] = $note;
			}
		}
		$fields[] = array(
			'key'      => 'custom_bus',
			'type'     => 'checkbox',
			'label'    => 'Bus',
			'visible'  => true,
			'required' => false,
			'options'  => array(),
		);
		SEB_Form_Fields::save( $fields );
	}

	/**
	 * What the screen shows for a step.
	 *
	 * @param array<string, mixed> $post Form data.
	 * @return string HTML.
	 */
	private function show( array $post ): string {
		return get_echo( array( 'SEB_Import_Page', 'render_step' ), array( $post, $this->now() ) );
	}

	/**
	 * Form data of the check step for the usual mapping.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 * @return array<string, mixed>
	 */
	private function check_post( array $changes = array() ): array {
		return array_merge(
			array(
				'seb_step'   => 'check',
				'seb_event'  => array( $this->key() => (string) $this->event_id ),
				'seb_people' => array(
					$this->key() => array(
						'adult' => 'quantity',
						'child' => '',
					),
				),
				'seb_field'  => array( 1 => array( 'name' => 'fieldname2' ) ),
			),
			$changes
		);
	}

	/**
	 * What the "Import" button of a shown list sends.
	 *
	 * @param string $html Screen.
	 * @return array<string, mixed>
	 */
	private function press_import( string $html ): array {
		$form = '';
		foreach ( explode( '<form', $html ) as $part ) {
			if ( str_contains( $part, 'name="seb_step" value="import"' ) ) {
				$form = explode( '</form>', $part )[0];
			}
		}
		$this->assertNotSame( '', $form, 'There is something to import.' );

		preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $form, $inputs, PREG_SET_ORDER );
		$query = array();
		foreach ( $inputs as $input ) {
			$query[] = rawurlencode( html_entity_decode( $input[1] ) ) . '=' . rawurlencode( html_entity_decode( $input[2] ) );
		}
		parse_str( implode( '&', $query ), $post );

		return $post;
	}

	/**
	 * Submission numbers in the list of bookings to import now.
	 *
	 * @param string $html Screen.
	 * @return int[]
	 */
	private function listed( string $html ): array {
		$list = explode( 'Bookings that are not imported now', explode( 'Bookings to import now', $html )[1] )[0];
		preg_match_all( '/<td>#(\d+)<\/td>/', $list, $numbers );

		return array_map( 'intval', $numbers[1] );
	}

	/**
	 * Services with the same name on one form go to different events.
	 */
	public function test_services_with_the_same_name() {
		$second = $this->second_event();
		$this->change_form( array( $this->calendar( 'fieldname1', array( 1, 2 ) ), $this->calendar( 'fieldname9', array( 1 ) ) ) );
		foreach ( array( array( 'fieldname1', 1 ), array( 'fieldname1', 2 ), array( 'fieldname9', 1 ) ) as list( $field, $sid ) ) {
			$this->submit(
				array(
					$this->app(
						array(
							'service' => 'Tour',
							'field'   => $field,
							'sid'     => $sid,
						)
					),
				)
			);
		}

		$services = SEB_Importer::services( SEB_AHB_Source::read( '2027-01-05' )['orders'], SEB_AHB_Source::forms() );
		$this->assertSame(
			array(
				'Tour (calendar: Calendar fieldname1, service ID: 1)',
				'Tour (calendar: Calendar fieldname1, service ID: 2)',
				'Tour (calendar: Calendar fieldname9, service ID: 1)',
			),
			array_column( $services, 'label' )
		);
		$this->assertSame( array( false, false, false ), array_column( $services, 'unclear' ) );

		$keys    = array_keys( $services );
		$mapping = array(
			'services' => array(
				$keys[0] => $this->to_event( $this->event_id ),
				$keys[1] => $this->to_event( $second ),
			),
		);
		$this->import( false, $mapping );
		$this->assertSame( array( (string) $this->event_id, (string) $second ), array_column( $this->bookings(), 'event_id' ) );
		$this->assertSame( 0, $this->import( false, $mapping )['saved'], 'Importing again saves nothing.' );
	}

	/**
	 * A renamed service is one service. A position is only used together with the name, because it
	 * changes when the services are sorted.
	 */
	public function test_renamed_and_old_services() {
		$this->submit( array( $this->app( array( 'sid' => 7 ) ) ) );
		$this->submit(
			array(
				$this->app(
					array(
						'sid'     => 7,
						'service' => 'Cellar tour',
					)
				),
			)
		);
		$old = $this->app( array( 'service' => 'Old tour' ) );
		unset( $old['sid'] );
		$this->submit( array( $old ) );
		$this->submit( array( array_merge( $old, array( 'service' => 'Old lunch' ) ) ) );

		$services = array_values( SEB_Importer::services( SEB_AHB_Source::read( '2027-01-05' )['orders'], SEB_AHB_Source::forms() ) );

		$this->assertSame( array( 'Cellar tour', 'Old tour', 'Old lunch' ), array_column( $services, 'label' ) );
		$this->assertSame( array( 2, 1, 1 ), array_column( $services, 'count' ) );
		$this->assertSame( array( 'Winery tour' ), $services[0]['names'] );
		$this->assertSame( array( false, false, false ), array_column( $services, 'unclear' ) );
	}

	/**
	 * If only the name is left and several services have it, the administrator must check.
	 */
	public function test_service_that_cannot_be_told_apart() {
		$this->change_form( array( $this->calendar( 'fieldname1', array( 1, 2 ) ) ) );
		$app = $this->app( array( 'service' => 'Tour' ) );
		unset( $app['sid'], $app['serviceindex'], $app['field'] );
		$this->submit( array( $app ) );
		$key = $this->key(
			'Tour',
			array(
				'field' => '',
				'sid'   => '',
				'index' => '',
			)
		);

		$html = $this->show( array() );
		$this->assertStringContainsString( 'Several services have this name', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="' . $this->event_id . '"\s+selected/', $html, 'No event is suggested.' );

		$mapping = array( 'services' => array( $key => $this->to_event( $this->event_id ) ) );
		$entry   = $this->plan( $mapping )[0];
		$this->assertSame( 'warning', $entry['result'] );
		$this->assertStringContainsString( 'Several services are called "Tour"', $entry['message'] );
		$this->assertSame( 1, $this->import( true, $mapping )['saved'] );

		// With one service of that name there is nothing to mix up.
		$this->change_form( array( $this->calendar( 'fieldname1', array( 1 ) ) ) );
		$services = SEB_Importer::services( SEB_AHB_Source::read( '2027-01-05' )['orders'], SEB_AHB_Source::forms() );
		$this->assertFalse( $services[ $key ]['unclear'] );
	}

	/**
	 * All bookings of the next run are listed, also with many errors, and exactly those are saved.
	 */
	public function test_list_and_saved_bookings_are_the_same() {
		SEB_Event_Type::save_settings( $this->event_id, array( 'capacity' => 999 ) + SEB_Event_Type::get_settings( $this->event_id ) );
		for ( $i = 0; $i < 201; $i++ ) {
			$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		}
		$good = array();
		for ( $i = 0; $i < 201; $i++ ) {
			$good[] = $this->submit( array( $this->app( array( 'quant' => 1 ) ) ) );
		}

		$html = $this->show( $this->check_post() );
		$this->assertSame( array_slice( $good, 0, 200 ), $this->listed( $html ) );
		$this->assertStringContainsString( 'Showing 200 of 202 bookings', $html );
		$this->assertSame( array(), $this->bookings(), 'Checking saves nothing.' );

		$html  = $this->show( $this->press_import( $html ) );
		$saved = array_map( static fn( $booking ) => (int) explode( ':', $booking['source_key'] )[1], $this->bookings() );
		$this->assertSame( array_slice( $good, 0, 200 ), $saved, 'In the order of the list.' );
		$this->assertStringContainsString( 'Imported 200 bookings.', $html );
		$this->assertSame( array( $good[200] ), $this->listed( $html ), 'The next list has the rest, also with 200 imported ones.' );

		$this->show( $this->press_import( $html ) );
		$this->assertCount( 201, $this->bookings() );
	}

	/**
	 * Nothing is saved if the bookings changed after the list was shown, or if the button was pressed twice.
	 */
	public function test_changed_bookings_must_be_checked_again() {
		global $wpdb;

		$id   = $this->submit( array( $this->app() ) );
		$post = $this->press_import( $this->show( $this->check_post() ) );
		$data = array(
			'apps'       => array( $this->app( array( 'quant' => 3 ) ) ),
			'fieldname2' => 'Hanako Test',
		);
		$wpdb->update(
			$wpdb->prefix . 'cpappbk_messages',
			array( 'posted_data' => serialize( $data ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Format of the other plugin.
			array( 'id' => $id )
		);

		$html = $this->show( $post );
		$this->assertStringContainsString( 'Nothing was imported now', $html );
		$this->assertStringContainsString( 'Hanako Test', $html );
		$this->assertSame( array(), $this->bookings() );

		// Another mapping gives another list too.
		$post = $this->press_import( $html );

		$post['seb_people'][ $this->key() ]['child'] = 'quantity';
		$this->assertStringContainsString( 'Nothing was imported now', $this->show( $post ) );

		$post = $this->press_import( $html );
		$this->assertStringContainsString( 'Imported 1 booking.', $this->show( $post ) );
		$this->assertStringContainsString( 'Nothing was imported now', $this->show( $post ) );
		$this->assertSame( array( 'Hanako Test' ), array_column( $this->bookings(), 'name' ) );
	}

	/**
	 * The list shows bookings that need checking before they are imported, and counts their seats.
	 */
	public function test_warnings_are_listed_before_the_import() {
		$first  = $this->submit( array( $this->app( array( 'quant' => 7 ) ) ) );
		$second = $this->submit( array( $this->app( array( 'quant' => 2 ) ) ) );
		$third  = $this->submit( array( $this->app( array( 'quant' => 1 ) ) ) );

		$html = $this->show( $this->check_post() );
		$this->assertSame( array( $first, $third ), $this->listed( $html ) );

		$html = $this->show( $this->check_post( array( 'seb_warnings' => '1' ) ) );
		$this->assertSame( array( $first, $second, $third ), $this->listed( $html ) );
		$this->assertStringContainsString( 'Only 0 seats are left', $html, 'The second booking took the last seat.' );

		$this->assertStringContainsString( 'Imported 3 bookings.', $this->show( $this->press_import( $html ) ) );
	}

	/**
	 * Personal data is shown, but not put into the form.
	 */
	public function test_form_has_no_personal_data() {
		$this->add_checkbox();
		$this->submit( array( $this->app() ), array( 'fieldname5' => 'Eggs and milk' ) );
		$fields = array(
			'name'       => 'fieldname2',
			'phone'      => 'fieldname3',
			'custom_bus' => 'fieldname5',
		);
		$html   = $this->show( $this->check_post( array( 'seb_field' => array( 1 => $fields ) ) ) );

		$this->assertStringContainsString( 'Taro Test', $html );
		$this->assertStringContainsString( '090-0000-0000', $html );
		preg_match_all( '/<(?:input|option)[^>]*>/', $html, $inputs );
		foreach ( array( 'Taro', '090-', 'taro@', 'Eggs' ) as $text ) {
			$this->assertStringNotContainsString( $text, implode( '', $inputs[0] ) );
		}
	}

	/**
	 * A database error shows the submission, and leaves no personal data in the log.
	 */
	public function test_database_error() {
		global $wpdb;

		$this->submit( array( $this->app() ) );
		$failing = $this->submit( array( $this->app( array( 'date' => '2027-01-21' ) ) ), array( 'fieldname5' => 'Eggs and milk' ) );
		$html    = $this->show( $this->check_post() );
		$log     = wp_tempnam( 'seb-import-log' );
		$failed  = 0;
		$break   = static function ( $query ) use ( $failing, &$failed ) {
			if ( ! str_starts_with( $query, 'INSERT INTO' ) || ! str_contains( $query, "ahb:{$failing}:" ) ) {
				return $query;
			}
			++$failed;
			return str_replace( '`booking_number`', '`no_such_column`', $query );
		};

		// phpcs:disable WordPress.PHP.IniSet -- Catches the error log of this test.
		$old_log      = ini_set( 'error_log', $log );
		$old_suppress = $wpdb->suppress_errors( false );
		$old_show     = $wpdb->hide_errors();
		add_filter( 'query', $break );
		try {
			$html  = $this->show( $this->press_import( $html ) );
			$after = $wpdb->suppress_errors;
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $old_suppress );
			$wpdb->show_errors( $old_show );
			ini_set( 'error_log', (string) $old_log );
		}
		// phpcs:enable WordPress.PHP.IniSet
		$logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		wp_delete_file( $log );

		$this->assertSame( 1, $failed );
		$this->assertStringEndsWith( 'Simple Event Booking: database error 1054 (booking_insert). The query is left out because it contains personal data.', trim( $logged ) );
		$this->assertSame( 1, substr_count( $logged, 'database error' ), 'Nothing else is logged.' );
		foreach ( array( 'INSERT', 'Taro', '090-', 'taro@', 'Eggs' ) as $text ) {
			$this->assertStringNotContainsString( $text, $logged );
		}
		$this->assertFalse( $after, 'The setting is the same as before.' );
		$this->assertStringContainsString( 'Imported 1 booking.', $html );
		$this->assertStringContainsString( "Submission #{$failing}: Error while writing to the database.", $html );
		$this->assertStringNotContainsString( 'no_such_column', $html );
		$this->assertSame( array( $failing ), $this->listed( $html ) );

		$this->assertStringContainsString( 'Imported 1 booking.', $this->show( $this->press_import( $html ) ) );
		$this->assertCount( 2, $this->bookings() );
	}

	/**
	 * Answers of fields that were deleted from the form are still read, with their old names.
	 */
	public function test_deleted_fields() {
		global $wpdb;

		$id = $this->submit(
			array( $this->app() ),
			array(
				'fieldname7'        => 'Vegetarian',
				'fieldname8'        => array( 'Red', 'White' ),
				'fieldname9'        => 'text of the appointment',
				'username'          => 'guest',
				'request_timestamp' => '2026-12-01 09:30:00',
			)
		);
		$wpdb->update(
			$wpdb->prefix . 'cpappbk_messages',
			array( 'data' => "Appointments:\ntext of the appointment\n\nFull name: Taro Test\n\nPhone number: 090-0000-0000\n\nMeal: Vegetarian\n\n" ),
			array( 'id' => $id )
		);

		$order = SEB_AHB_Source::read( '2027-01-05' )['orders'][0];
		$this->assertSame( array( 'fieldname2', 'fieldname3', 'fieldname7', 'fieldname8' ), array_keys( $order['answers'] ) );
		$this->assertSame( 'Meal', $order['labels']['fieldname7'] );
		$this->assertSame( 'fieldname8', $order['labels']['fieldname8'], 'The name is unknown.' );

		// They can be chosen like other fields.
		$html = $this->show( array( 'seb_step' => 'sources' ) + $this->check_post() );
		$this->assertStringContainsString( 'Meal (deleted from the form, fieldname7)', $html );
		$html = $this->show( $this->check_post( array( 'seb_field' => array( 1 => array( 'name' => 'fieldname7' ) ) ) ) );
		$this->assertStringContainsString( '<td>Vegetarian</td>', $html );

		// Otherwise they go to the remarks.
		$this->import();
		$this->assertSame( "Meal: Vegetarian\nfieldname8: Red, White", $this->bookings()[0]['note'] );
	}

	/**
	 * If two fields have the same answer, the name of the deleted one is found by leaving out the others.
	 */
	public function test_deleted_field_with_the_same_answer_as_another() {
		global $wpdb;

		$id    = $this->submit( array( $this->app() ), array( 'fieldname7' => 'Taro Test' ) );
		$texts = array(
			'Guide'      => "Guide: Taro Test\n\n",
			'fieldname7' => "Guide: Taro Test\n\nDriver: Taro Test\n\n",
		);
		foreach ( $texts as $label => $text ) {
			$wpdb->update( $wpdb->prefix . 'cpappbk_messages', array( 'data' => "Appointments:\nx\n\nFull name: Taro Test\n\n" . $text ), array( 'id' => $id ) );
			$this->assertSame( $label, SEB_AHB_Source::read( '2027-01-05' )['orders'][0]['labels']['fieldname7'] );
		}
	}

	/**
	 * What an old answer means for a checkbox is chosen, never guessed. The list, the details and the
	 * export agree.
	 */
	public function test_checkbox_answers() {
		$this->add_checkbox();
		foreach ( array( '1', 'いいえ', '0', '', 'maybe' ) as $i => $answer ) {
			$this->submit( array( $this->app( array( 'date' => '2027-01-2' . $i ) ) ), '' === $answer ? array() : array( 'fieldname5' => $answer ) );
		}
		$fields = array(
			'name'       => 'fieldname2',
			'custom_bus' => 'fieldname5',
		);
		$post   = $this->check_post( array( 'seb_field' => array( 1 => $fields ) ) );

		// Nothing was chosen yet: only the empty answer is "No".
		$html = $this->show( $post );
		$this->assertStringContainsString( 'Answers for checkboxes', $html );
		$this->assertSame( 4, substr_count( $html, 'it is not decided whether the answer means' ) );
		$this->assertStringNotContainsString( 'Bus: Yes', $html );
		$this->assertSame( 1, substr_count( $html, 'Bus: No' ) );

		$chosen = array();
		foreach ( array( '1' => 'yes', 'いいえ' => 'no', '0' => 'no', '' => 'yes' ) as $answer => $meaning ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short list.
			$chosen[ SEB_Importer::value_key( 'fieldname5', (string) $answer ) ] = $meaning;
		}
		$post['seb_check'] = array( 1 => array( 'custom_bus' => $chosen ) );

		$html = $this->show( $post );
		$this->assertSame( 1, substr_count( $html, 'Bus: Yes' ), 'An empty answer is never "Yes".' );
		$this->assertSame( 2, substr_count( $html, 'Bus: No' ) );
		$this->assertStringContainsString( 'Bus: maybe', $html );
		$this->show( $this->press_import( $html ) );

		$saved = array();
		foreach ( $this->bookings() as $row ) {
			$booking = SEB_Booking::get( (int) $row['id'] );
			$details = array_column( SEB_Booking::detail_rows( $booking ), 1, 0 );
			$saved[] = array( $details['Bus'] ?? null, $booking['note'] );
		}
		$this->assertSame(
			array(
				array( 'Yes', '' ),
				array( 'No', '' ),
				array( 'No', '' ),
				array( null, '' ),
				array( null, 'Bus: maybe' ),
			),
			$saved
		);
	}

	/**
	 * Without a remarks field an undecided answer would be lost, so the booking needs checking. A
	 * checkbox without an old field has no answer.
	 */
	public function test_undecided_checkbox_without_remarks() {
		$this->add_checkbox( false );
		$this->submit( array( $this->app() ), array( 'fieldname5' => 'maybe' ) );
		$this->assertSame( 'ready', $this->plan()[0]['result'] );

		$fields  = array(
			'name'       => 'fieldname2',
			'custom_bus' => 'fieldname5',
		);
		$mapping = array( 'forms' => array( 1 => $fields ) );
		$entry   = $this->plan( $mapping )[0];
		$this->assertSame( 'warning', $entry['result'] );
		$this->assertStringContainsString( 'These answers will be lost', $entry['message'] );
		$this->assertStringContainsString( 'Bus', $entry['message'] );

		$this->assertSame( 0, $this->import( false, $mapping )['saved'] );
		$this->assertSame( 1, $this->import( true, $mapping )['saved'] );
		$this->assertSame( '[]', $this->bookings()[0]['extra_fields'] );
	}

	/**
	 * A field with many different answers is not a checkbox.
	 */
	public function test_checkbox_from_a_field_with_many_answers() {
		$this->add_checkbox();
		for ( $i = 0; $i <= SEB_Importer::MAX_VALUES; $i++ ) {
			$this->submit( array( $this->app( array( 'quant' => 1 ) ) ), array( 'fieldname5' => "Answer $i" ) );
		}
		$fields = array(
			'name'       => 'fieldname2',
			'custom_bus' => 'fieldname5',
		);

		$html = $this->show( $this->check_post( array( 'seb_field' => array( 1 => $fields ) ) ) );
		$this->assertStringContainsString( 'more than 20 different answers', $html );
		$this->assertStringNotContainsString( 'seb_check[', $html );
		$this->assertStringNotContainsString( 'Bus: Yes', $html );
	}

	/**
	 * All per-date overrides, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function overrides(): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT event_date, start_time, status, capacity FROM %i ORDER BY id', SEB_Install::table_name( 'overrides' ) ), ARRAY_A );
	}

	/**
	 * A booking at a time without a session is only imported when the administrator chooses to add the
	 * session. The session gets an "add" override without a capacity, so the rule or the event decides.
	 */
	public function test_adds_a_session_when_chosen() {
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );

		$entries = $this->plan();
		$this->assertSame( 'error', $entries[0]['result'] );
		$this->assertFalse( $entries[0]['added'] );
		$this->assertSame( 0, $this->import( true )['saved'] );
		$this->assertSame( array(), $this->overrides() );

		$entries = $this->plan( array( 'add' => true ) );
		$this->assertSame( 'ready', $entries[0]['result'], 'Adding a session that was chosen is no reason to check again.' );
		$this->assertSame( '', $entries[0]['message'] );
		$this->assertTrue( $entries[0]['added'] );
		$this->assertSame( 8, $entries[0]['capacity'] );
		$this->assertSame( array(), $this->overrides(), 'Checking saves nothing.' );

		$this->assertSame( 1, $this->import( false, array( 'add' => true ) )['saved'] );
		$this->assertSame(
			array(
				array(
					'event_date' => '2027-01-20',
					'start_time' => '15:00:00',
					'status'     => 'add',
					'capacity'   => null,
				),
			),
			$this->overrides()
		);
		$session = SEB_Schedule::get_session( $this->event_id, '2027-01-20', '15:00', $this->now() );
		$this->assertSame( 8, $session['capacity'] );
		$this->assertSame( 2, $session['booked'] );
		$this->assertSame( SEB_Schedule::STATUS_AVAILABLE, $session['status'], 'Customers can book the rest.' );
		$this->assertSame( array( 'done' ), array_column( $this->plan( array( 'add' => true ) ), 'result' ) );
	}

	/**
	 * Bookings for the same new session add one session and share its seats, which come from the rule.
	 */
	public function test_one_session_for_several_bookings() {
		global $wpdb;

		$wpdb->update( SEB_Install::table_name( 'rules' ), array( 'capacity' => 6 ), array( 'event_id' => $this->event_id ) );
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );

		$entries = $this->plan( array( 'add' => true ) );
		$this->assertSame( array( 'ready', 'ready', 'ready', 'warning' ), array_column( $entries, 'result' ) );
		$this->assertSame( array( true, true, true, true ), array_column( $entries, 'added' ) );
		$this->assertSame( array( 6, 6, 6, 6 ), array_column( $entries, 'capacity' ) );
		$this->assertStringContainsString( 'Only 0 seats are left (capacity 6)', $entries[3]['message'] );

		$this->assertSame( 3, $this->import( false, array( 'add' => true ) )['saved'] );
		$this->assertCount( 1, $this->overrides() );
		$this->assertSame( 1, $this->import( true, array( 'add' => true ) )['saved'] );
		$this->assertCount( 1, $this->overrides() );
		$this->assertSame( 8, SEB_Schedule::count_booked( $this->event_id, '2027-01-20', '15:00' ) );
	}

	/**
	 * A session that was stopped on purpose is never opened again, whether adding is chosen or not.
	 */
	public function test_stopped_session_is_not_added() {
		global $wpdb;

		$this->submit( array( $this->app() ) );
		SEB_Rules::save_session_stops( $this->event_id, '2027-01-20', array( '11:00' ), array( '11:00' ) );
		// A stop for a time that no rule creates any more still counts.
		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$wpdb->insert(
			SEB_Install::table_name( 'overrides' ),
			array(
				'event_id'   => $this->event_id,
				'event_date' => '2027-01-20',
				'start_time' => '15:00',
				'status'     => 'stop',
			)
		);

		foreach ( array( false, true ) as $add ) {
			$entries = $this->plan( array( 'add' => $add ) );
			$this->assertSame( array( 'error', 'error' ), array_column( $entries, 'result' ) );
			$this->assertStringStartsWith( 'This session is stopped on this day', $entries[0]['message'] );
			$this->assertStringStartsWith( 'This session is stopped on this day', $entries[1]['message'] );
			$this->assertSame( array( false, false ), array_column( $entries, 'missing' ) );
		}
		$this->assertSame( 0, $this->import( true, array( 'add' => true ) )['saved'] );
		$this->assertSame( array( 'stop', 'stop' ), array_column( $this->overrides(), 'status' ) );
	}

	/**
	 * On a closed day the added session is closed too: the booking needs checking, and the session is
	 * only added when the booking is imported.
	 */
	public function test_added_session_on_a_closed_day() {
		global $wpdb;

		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$wpdb->insert( SEB_Install::table_name( 'closures' ), array( 'closure_date' => '2027-01-20' ) );

		$entries = $this->plan( array( 'add' => true ) );
		$this->assertSame( 'warning', $entries[0]['result'] );
		$this->assertSame( 'This day is a closed day.', $entries[0]['message'] );
		$this->assertTrue( $entries[0]['added'] );

		$this->assertSame( 0, $this->import( false, array( 'add' => true ) )['saved'] );
		$this->assertSame( array(), $this->overrides() );
		$this->assertSame( 1, $this->import( true, array( 'add' => true ) )['saved'] );
		$this->assertCount( 1, $this->overrides() );
	}

	/**
	 * Only bookings listed with "Adds a session" add one. A session that disappears after the list was
	 * made is not added back.
	 */
	public function test_session_that_disappears_is_not_added() {
		global $wpdb;

		$this->submit( array( $this->app() ) );
		$old = $this->plan( array( 'add' => true ) );
		$this->assertFalse( $old[0]['added'] );

		$wpdb->delete( SEB_Install::table_name( 'rules' ), array( 'event_id' => $this->event_id ) );
		$result = $this->save_batch( $old );

		$this->assertSame( 0, $result['saved'] );
		$this->assertSame( 'There is no session at this date and time.', $result['failed'][0]['message'] );
		$this->assertSame( array(), $this->overrides() );
		$this->assertSame( array(), $this->bookings() );
	}

	/**
	 * When the booking cannot be written, the session added for it is removed again, and the booking can
	 * be imported again.
	 */
	public function test_added_session_is_removed_when_saving_fails() {
		global $wpdb;

		$this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$break = static function ( $query ) {
			return str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, 'ahb:' ) ? str_replace( '`booking_number`', '`no_such_column`', $query ) : $query;
		};

		$log = wp_tempnam( 'seb-import-log' );
		// phpcs:ignore WordPress.PHP.IniSet -- Keeps the error log of this test out of the output.
		$old_log      = ini_set( 'error_log', $log );
		$old_suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$result = $this->import( false, array( 'add' => true ) );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $old_suppress );
			ini_set( 'error_log', (string) $old_log ); // phpcs:ignore WordPress.PHP.IniSet -- See above.
			wp_delete_file( $log );
		}

		$this->assertSame( 0, $result['saved'] );
		$this->assertStringStartsWith( 'Error while writing to the database.', $result['failed'][0]['message'] );
		$this->assertSame( array(), $this->overrides() );
		$this->assertNull( SEB_Schedule::get_session( $this->event_id, '2027-01-20', '15:00', $this->now() ) );

		$this->assertSame( 1, $this->import( false, array( 'add' => true ) )['saved'] );
		$this->assertCount( 1, $this->overrides() );
	}

	/**
	 * The screen offers the choice only when it helps, keeps it until the import, and lists what is added.
	 */
	public function test_screen_adds_sessions() {
		$first = $this->submit( array( $this->app() ) );
		$html  = $this->show( $this->check_post() );
		$this->assertStringNotContainsString( 'name="seb_add"', $html, 'Every booking has a session.' );

		$second = $this->submit( array( $this->app( array( 'slot' => '15:00/16:00' ) ) ) );
		$html   = $this->show( $this->check_post() );
		$this->assertStringContainsString( '<input type="checkbox" name="seb_add" value="1" >', $html );
		$this->assertStringContainsString( 'To import it, choose &quot;Add a session on that day only&quot; above.', $html );
		$this->assertSame( array( $first ), $this->listed( $html ) );

		$html = $this->show( $this->check_post( array( 'seb_add' => '1' ) ) );
		$this->assertStringContainsString( "name=\"seb_add\" value=\"1\"  checked='checked'", $html );
		$options = (string) current( array_filter( explode( '<form', $html ), static fn( $part ) => str_contains( $part, 'name="seb_update"' ) ) );
		$this->assertStringNotContainsString( '<input type="hidden" name="seb_add"', $options, 'Unchecking it must work.' );
		$this->assertStringContainsString( 'Adds a session on that day only (capacity 8).', $html );
		$this->assertSame( array( $first, $second ), $this->listed( $html ) );

		$post = $this->press_import( $html );
		$this->assertSame( '1', $post['seb_add'] );
		$html = $this->show( $post );
		$this->assertStringContainsString( 'Imported 2 bookings.', $html );
		$this->assertCount( 1, $this->overrides() );
	}
}
