<?php
/**
 * Tests for SEB_Rules and SEB_Schedule_Meta_Box (registering rules and overrides).
 *
 * Calendar used below: 2027-01-08 Fri, 01-09 Sat, 01-10 Sun.
 *
 * @package Simple_Event_Booking
 */

/**
 * Validation, saving, cleanup and the schedule meta box.
 */
class SEB_Rules_Test extends WP_UnitTestCase {

	/**
	 * Event under test.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Creates a configured event.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->event_id = $this->create_event();
	}

	/**
	 * Clears request state.
	 */
	public function tear_down() {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Creates a bookable event (capacity 8, deadline 3 days).
	 *
	 * @return int
	 */
	private function create_event(): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		SEB_Event_Type::save_settings(
			$post_id,
			array(
				'capacity'        => 8,
				'deadline_days'   => 3,
				'max_per_booking' => 8,
				'categories'      => array(
					array(
						'key'    => 'adult',
						'label'  => 'Adult',
						'price'  => 2000,
						'counts' => true,
					),
				),
			)
		);

		return $post_id;
	}

	/**
	 * A valid rule row as typed in the form.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 * @return array<string, mixed>
	 */
	private function rule_row( array $changes = array() ): array {
		return array_merge(
			array(
				'id'          => '',
				'start_date'  => '',
				'end_date'    => '',
				'weekdays'    => array( '6', '7', '8' ),
				'start_times' => '11:00, 14:00',
				'capacity'    => '',
			),
			$changes
		);
	}

	/**
	 * A valid override row as typed in the form.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 * @return array<string, mixed>
	 */
	private function override_row( array $changes = array() ): array {
		return array_merge(
			array(
				'id'         => '',
				'event_date' => '2027-01-09',
				'start_time' => '16:00',
				'status'     => 'add',
				'capacity'   => '',
			),
			$changes
		);
	}

	/**
	 * Start times of the test event on a date.
	 *
	 * @param string $date Date.
	 * @return string[]
	 */
	private function times( string $date ): array {
		$now = new DateTimeImmutable( '2026-12-01 09:00:00', wp_timezone() );

		return wp_list_pluck( SEB_Schedule::get_sessions( $this->event_id, $date, $date, $now )[ $date ] ?? array(), 'time' );
	}

	/**
	 * Inserts an override directly.
	 *
	 * @param string $date   Date.
	 * @param string $time   Time.
	 * @param string $status add or stop.
	 * @return int ID.
	 */
	private function insert_override( string $date, string $time, string $status ): int {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'overrides' ),
			array(
				'event_id'   => $this->event_id,
				'event_date' => $date,
				'start_time' => $time,
				'status'     => $status,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Valid rows are normalized.
	 */
	public function test_sanitize_rule_normalizes_input() {
		$rule = SEB_Rules::sanitize_rule(
			$this->rule_row(
				array(
					'start_date'  => '2027-07-01',
					'end_date'    => '2027-08-31',
					'weekdays'    => array( '8', '1', '9', 'x', array( '2' ) ),
					'start_times' => '14:00、9:30 , 11:00 11:00',
					'capacity'    => '６',
				)
			)
		);

		$this->assertSame(
			array(
				'start_date'  => '2027-07-01',
				'end_date'    => '2027-08-31',
				'weekdays'    => '1,8',
				'start_times' => '["09:30","11:00","14:00"]',
				'capacity'    => 6,
			),
			$rule
		);
	}

	/**
	 * Empty dates and capacity mean "no limit" and "standard capacity".
	 */
	public function test_sanitize_rule_optional_fields() {
		$rule = SEB_Rules::sanitize_rule( $this->rule_row() );

		$this->assertNull( $rule['start_date'] );
		$this->assertNull( $rule['end_date'] );
		$this->assertNull( $rule['capacity'] );
		$this->assertSame( '6,7,8', $rule['weekdays'] );
	}

	/**
	 * Times typed with full-width characters are accepted.
	 */
	public function test_parse_time_list_accepts_full_width() {
		$this->assertSame( array( '11:00', '14:00' ), SEB_Rules::parse_time_list( '１１：００　１４：００' ) );
		$this->assertNull( SEB_Rules::parse_time_list( '11:00, 25:00' ) );
		$this->assertNull( SEB_Rules::parse_time_list( '  ' ) );
	}

	/**
	 * Invalid rule rows return an error code; empty rows return null.
	 */
	public function test_sanitize_rule_errors() {
		$cases = array(
			'weekdays' => array( 'weekdays' => array() ),
			'times'    => array( 'start_times' => '11:00, noon' ),
			'dates'    => array(
				'start_date' => '2027-08-31',
				'end_date'   => '2027-07-01',
			),
			'capacity' => array( 'capacity' => '0' ),
		);
		foreach ( $cases as $code => $changes ) {
			$result = SEB_Rules::sanitize_rule( $this->rule_row( $changes ) );
			$this->assertWPError( $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}

		$this->assertSame( 'times', SEB_Rules::sanitize_rule( $this->rule_row( array( 'start_times' => '' ) ) )->get_error_code() );
		$this->assertSame( 'dates', SEB_Rules::sanitize_rule( $this->rule_row( array( 'end_date' => '2027-02-30' ) ) )->get_error_code() );
		$this->assertNull(
			SEB_Rules::sanitize_rule(
				array(
					'id'          => '3',
					'start_times' => ' ',
				)
			)
		);
	}

	/**
	 * Saved rules feed the availability calculation.
	 */
	public function test_saved_rules_are_used_for_availability() {
		$errors = SEB_Rules::save_rules(
			$this->event_id,
			array(
				$this->rule_row(
					array(
						'weekdays'    => array( '1', '2', '3', '4', '5' ),
						'start_times' => '11:00',
					)
				),
				$this->rule_row(),
			)
		);

		$this->assertSame( array(), $errors );
		$this->assertSame( array( '11:00' ), $this->times( '2027-01-08' ) );
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-01-09' ) );
	}

	/**
	 * Saving keeps rule IDs, inserts new rows and deletes rows that were removed.
	 */
	public function test_save_rules_updates_inserts_and_deletes() {
		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row( array( 'start_times' => '10:00' ) ), $this->rule_row( array( 'start_times' => '12:00' ) ) ) );
		$before = SEB_Rules::get_rules( $this->event_id );
		$first  = (int) $before[0]['id'];

		SEB_Rules::save_rules(
			$this->event_id,
			array(
				$this->rule_row(
					array(
						'id'          => (string) $first,
						'start_times' => '10:30',
					)
				),
				$this->rule_row( array( 'start_times' => '15:00' ) ),
			)
		);
		$after = SEB_Rules::get_rules( $this->event_id );

		$this->assertCount( 2, $after );
		$this->assertSame( $first, (int) $after[0]['id'] );
		$this->assertSame( '["10:30"]', $after[0]['start_times'] );
		$this->assertSame( '["15:00"]', $after[1]['start_times'] );
		$this->assertNotSame( (int) $before[1]['id'], (int) $after[1]['id'] );
	}

	/**
	 * An invalid row is reported with its row number; an existing rule keeps its old values.
	 */
	public function test_invalid_row_keeps_existing_rule() {
		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row() ) );
		$id = (int) SEB_Rules::get_rules( $this->event_id )[0]['id'];

		$errors = SEB_Rules::save_rules(
			$this->event_id,
			array(
				$this->rule_row(
					array(
						'id'       => (string) $id,
						'weekdays' => array(),
					)
				),
				$this->rule_row( array( 'start_times' => 'bad' ) ),
			)
		);

		$this->assertSame(
			array(
				array(
					'row'  => 1,
					'code' => 'weekdays',
				),
				array(
					'row'  => 2,
					'code' => 'times',
				),
			),
			$errors
		);
		$rules = SEB_Rules::get_rules( $this->event_id );
		$this->assertCount( 1, $rules );
		$this->assertSame( '6,7,8', $rules[0]['weekdays'] );
	}

	/**
	 * Clearing every field of an existing row deletes it; submitting no rows deletes all.
	 */
	public function test_empty_rows_delete_rules() {
		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row(), $this->rule_row( array( 'start_times' => '9:00' ) ) ) );
		$id = (int) SEB_Rules::get_rules( $this->event_id )[0]['id'];

		SEB_Rules::save_rules( $this->event_id, array( array( 'id' => (string) $id ), $this->rule_row( array( 'start_times' => '9:00' ) ) ) );
		$this->assertSame( array( '["09:00"]' ), wp_list_pluck( SEB_Rules::get_rules( $this->event_id ), 'start_times' ) );

		SEB_Rules::save_rules( $this->event_id, array() );
		$this->assertSame( array(), SEB_Rules::get_rules( $this->event_id ) );
	}

	/**
	 * A rule ID of another event is never updated or deleted from this event's form.
	 */
	public function test_other_events_rules_are_untouched() {
		$other = $this->create_event();
		SEB_Rules::save_rules( $other, array( $this->rule_row( array( 'start_times' => '08:00' ) ) ) );
		$other_id = (int) SEB_Rules::get_rules( $other )[0]['id'];

		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row( array( 'id' => (string) $other_id ) ) ) );

		$this->assertSame( '["08:00"]', SEB_Rules::get_rules( $other )[0]['start_times'] );
		$this->assertCount( 1, SEB_Rules::get_rules( $this->event_id ) );
		$this->assertNotSame( $other_id, (int) SEB_Rules::get_rules( $this->event_id )[0]['id'] );
	}

	/**
	 * Override rows are validated.
	 */
	public function test_sanitize_override() {
		$this->assertSame(
			array(
				'event_date' => '2027-01-09',
				'start_time' => '16:00',
				'status'     => 'add',
				'capacity'   => 4,
			),
			SEB_Rules::sanitize_override( $this->override_row( array( 'capacity' => '4' ) ) )
		);

		$stop = SEB_Rules::sanitize_override(
			$this->override_row(
				array(
					'status'   => 'stop',
					'capacity' => 'ignored',
				)
			)
		);
		$this->assertNull( $stop['capacity'] );

		$this->assertSame( 'date', SEB_Rules::sanitize_override( $this->override_row( array( 'event_date' => '2027-13-01' ) ) )->get_error_code() );
		$this->assertSame( 'time', SEB_Rules::sanitize_override( $this->override_row( array( 'start_time' => '' ) ) )->get_error_code() );
		$this->assertSame( 'status', SEB_Rules::sanitize_override( $this->override_row( array( 'status' => 'delete' ) ) )->get_error_code() );
		$this->assertSame( 'capacity', SEB_Rules::sanitize_override( $this->override_row( array( 'capacity' => '-1' ) ) )->get_error_code() );
		$this->assertNull(
			SEB_Rules::sanitize_override(
				array(
					'event_date' => '',
					'start_time' => '',
					'status'     => 'add',
				)
			)
		);
	}

	/**
	 * Saved overrides change the sessions of their date.
	 */
	public function test_saved_overrides_are_used_for_availability() {
		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row() ) );
		$errors = SEB_Rules::save_overrides(
			$this->event_id,
			array(
				$this->override_row(),
				$this->override_row(
					array(
						'start_time' => '14:00',
						'status'     => 'stop',
					)
				),
			),
			'2026-12-01'
		);

		$this->assertSame( array(), $errors );
		$this->assertSame( array( '11:00', '16:00' ), $this->times( '2027-01-09' ) );
		$this->assertSame( array( '11:00', '14:00' ), $this->times( '2027-01-10' ) );
	}

	/**
	 * Past overrides are not shown, so saving never changes or deletes them.
	 */
	public function test_past_overrides_are_kept() {
		$past   = $this->insert_override( '2026-11-20', '11:00', 'stop' );
		$future = $this->insert_override( '2027-01-09', '16:00', 'add' );

		SEB_Rules::save_overrides(
			$this->event_id,
			array(
				$this->override_row(
					array(
						'id'         => (string) $past,
						'event_date' => '2027-01-10',
					)
				),
			),
			'2026-12-01'
		);

		$all = SEB_Rules::get_overrides( $this->event_id, '2000-01-01' );
		$ids = array_map( 'intval', wp_list_pluck( $all, 'id' ) );

		$this->assertContains( $past, $ids );
		$this->assertNotContains( $future, $ids );
		$this->assertSame( array( '2026-11-20', '2027-01-10' ), wp_list_pluck( $all, 'event_date' ) );
	}

	/**
	 * Deleting an event deletes its rules, overrides and closures, but not bookings or other events' data.
	 */
	public function test_deleting_event_removes_schedule_data() {
		global $wpdb;

		$other = $this->create_event();
		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row() ) );
		SEB_Rules::save_rules( $other, array( $this->rule_row() ) );
		$this->insert_override( '2027-01-09', '16:00', 'add' );
		$wpdb->insert(
			SEB_Install::table_name( 'closures' ),
			array(
				'closure_date' => '2027-01-09',
				'event_id'     => $this->event_id,
			)
		);
		$wpdb->insert(
			SEB_Install::table_name( 'closures' ),
			array( 'closure_date' => '2027-01-10' )
		);
		$wpdb->insert(
			SEB_Install::table_name( 'bookings' ),
			array(
				'booking_number' => 'TEST-DEL-1',
				'event_id'       => $this->event_id,
				'event_date'     => '2027-01-09',
				'start_time'     => '11:00',
				'quantities'     => '{"adult":1}',
				'note'           => '',
				'created_at'     => '2026-12-01 10:00:00',
			)
		);

		wp_delete_post( $this->event_id, true );

		$this->assertSame( array(), SEB_Rules::get_rules( $this->event_id ) );
		$this->assertSame( array(), SEB_Rules::get_overrides( $this->event_id, '2000-01-01' ) );
		$this->assertCount( 1, SEB_Rules::get_rules( $other ) );

		$closures = $wpdb->get_col( $wpdb->prepare( 'SELECT closure_date FROM %i', SEB_Install::table_name( 'closures' ) ) );
		$this->assertSame( array( '2027-01-10' ), $closures );

		$bookings = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %d', SEB_Install::table_name( 'bookings' ), $this->event_id ) );
		$this->assertSame( 1, $bookings );
	}

	/**
	 * The meta box saves rules and overrides for administrators and reports invalid rows.
	 */
	public function test_meta_box_save() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$_POST = wp_slash(
			array(
				SEB_Schedule_Meta_Box::NONCE_NAME => wp_create_nonce( SEB_Schedule_Meta_Box::NONCE_ACTION ),
				'seb_rules'                       => array(
					$this->rule_row(),
					$this->rule_row( array( 'weekdays' => array() ) ),
				),
				'seb_overrides'                   => array(
					$this->override_row( array( 'event_date' => '2099-01-03' ) ),
					$this->override_row( array( 'start_time' => 'x' ) ),
				),
			)
		);
		SEB_Schedule_Meta_Box::save( $this->event_id );

		$this->assertCount( 1, SEB_Rules::get_rules( $this->event_id ) );
		$this->assertCount( 1, SEB_Rules::get_overrides( $this->event_id, '2000-01-01' ) );

		$errors = get_transient( SEB_Schedule_Meta_Box::errors_transient_key() );
		$this->assertSame( array( 'rule', 'override' ), wp_list_pluck( $errors, 'type' ) );
		$this->assertSame( array( 2, 2 ), wp_list_pluck( $errors, 'row' ) );
		$this->assertSame( 'Rule row 2: Choose at least one day.', SEB_Schedule_Meta_Box::error_message( $errors[0] ) );
	}

	/**
	 * Without a nonce or permission, nothing is saved.
	 */
	public function test_meta_box_save_requires_nonce_and_permission() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $editor );
		$_POST = array(
			SEB_Schedule_Meta_Box::NONCE_NAME => wp_create_nonce( SEB_Schedule_Meta_Box::NONCE_ACTION ),
			'seb_rules'                       => array( $this->rule_row() ),
		);
		SEB_Schedule_Meta_Box::save( $this->event_id );
		$this->assertSame( array(), SEB_Rules::get_rules( $this->event_id ) );

		wp_set_current_user( $admin );
		$_POST = array( 'seb_rules' => array( $this->rule_row() ) );
		SEB_Schedule_Meta_Box::save( $this->event_id );
		$this->assertSame( array(), SEB_Rules::get_rules( $this->event_id ) );
	}

	/**
	 * The meta box shows saved rules and upcoming overrides only.
	 */
	public function test_meta_box_render() {
		SEB_Rules::save_rules( $this->event_id, array( $this->rule_row( array( 'start_date' => '2027-04-01' ) ) ) );
		$this->insert_override( '2000-01-01', '09:00', 'stop' );
		$this->insert_override( '2099-01-03', '16:00', 'add' );

		ob_start();
		SEB_Schedule_Meta_Box::render( get_post( $this->event_id ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'value="11:00, 14:00"', $html );
		$this->assertStringContainsString( 'value="2027-04-01"', $html );
		$this->assertMatchesRegularExpression( '/name="seb_rules\[0\]\[weekdays\]\[\]" value="6"\s+checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="seb_rules\[0\]\[weekdays\]\[\]" value="1"\s+checked/', $html );
		$this->assertStringContainsString( 'value="2099-01-03"', $html );
		$this->assertStringNotContainsString( 'value="2000-01-01"', $html );
		$this->assertStringContainsString( 'id="seb-rule-template"', $html );
		$this->assertStringContainsString( 'id="seb-override-template"', $html );
		$this->assertCount( 8, SEB_Schedule_Meta_Box::day_labels() );
	}
}
