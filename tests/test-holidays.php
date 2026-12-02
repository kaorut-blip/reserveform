<?php
/**
 * Tests for SEB_Holidays and SEB_Holidays_Page.
 *
 * Calendar used below: 2027-01-11 is a Monday.
 *
 * @package Simple_Event_Booking
 */

/**
 * Holiday CSV import, list, add and delete.
 */
class SEB_Holidays_Test extends WP_UnitTestCase {

	/**
	 * Clears request state.
	 */
	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * A CSV in the layout of the Cabinet Office file (header + Y/n/j dates, CRLF).
	 *
	 * @return string UTF-8 content.
	 */
	private function cabinet_office_csv(): string {
		return "国民の祝日・休日月日,国民の祝日・休日名称\r\n2027/1/1,元日\r\n2027/1/11,成人の日\r\n";
	}

	/**
	 * Inserts a holiday directly.
	 *
	 * @param string $date Date.
	 * @param string $name Name.
	 */
	private function insert_holiday( string $date, string $name ) {
		global $wpdb;

		$wpdb->insert(
			SEB_Install::table_name( 'holidays' ),
			array(
				'holiday_date' => $date,
				'name'         => $name,
			)
		);
	}

	/**
	 * Writes content to a temporary file.
	 *
	 * @param string $content Content.
	 * @return string Path.
	 */
	private function temp_file( string $content ): string {
		$path = tempnam( sys_get_temp_dir(), 'seb' );
		file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		return $path;
	}

	/**
	 * The Cabinet Office layout is read; the header is skipped.
	 */
	public function test_parse_cabinet_office_layout() {
		$parsed = SEB_Holidays::parse_csv( $this->cabinet_office_csv() );

		$this->assertSame(
			array(
				'2027-01-01' => '元日',
				'2027-01-11' => '成人の日',
			),
			$parsed['holidays']
		);
		$this->assertSame( array(), $parsed['errors'] );
	}

	/**
	 * Shift_JIS files (as published) give the same result.
	 */
	public function test_parse_shift_jis() {
		$sjis = mb_convert_encoding( $this->cabinet_office_csv(), 'SJIS-win', 'UTF-8' );
		$this->assertFalse( (bool) preg_match( '//u', $sjis ), 'Fixture must not be valid UTF-8.' );

		$parsed = SEB_Holidays::parse_csv( $sjis );

		$this->assertSame( '成人の日', $parsed['holidays']['2027-01-11'] );
		$this->assertCount( 2, $parsed['holidays'] );
	}

	/**
	 * BOM, other date styles, quotes and LF line endings.
	 */
	public function test_parse_variants() {
		$csv = "\xEF\xBB\xBF2027-02-11,建国記念の日\n2027/02/23,天皇誕生日\n2027/5/3,\"Constitution, Day\"\n\n";

		$parsed = SEB_Holidays::parse_csv( $csv );

		$this->assertSame(
			array(
				'2027-02-11' => '建国記念の日',
				'2027-02-23' => '天皇誕生日',
				'2027-05-03' => 'Constitution, Day',
			),
			$parsed['holidays']
		);
	}

	/**
	 * Impossible dates and missing names are reported by line number.
	 */
	public function test_parse_reports_bad_lines() {
		$csv = "date,name\n2027/2/30,Bad date\n2027/3/20,\n2027/3/21,<b>Vernal Equinox Day</b>\n";

		$parsed = SEB_Holidays::parse_csv( $csv );

		$this->assertSame( array( 2, 3 ), $parsed['errors'] );
		$this->assertSame( array( '2027-03-21' => 'Vernal Equinox Day' ), $parsed['holidays'] );
	}

	/**
	 * Importing replaces the holidays of the years in the file and keeps other years.
	 */
	public function test_import_replaces_years_in_file() {
		$this->insert_holiday( '2026-01-01', 'Old 2026' );
		$this->insert_holiday( '2027-01-01', 'Old name' );
		$this->insert_holiday( '2027-12-31', 'Removed holiday' );
		$this->insert_holiday( '2028-01-01', 'Old 2028' );

		$result = SEB_Holidays::import( SEB_Holidays::parse_csv( $this->cabinet_office_csv() )['holidays'] );

		$this->assertSame(
			array(
				'count'      => 2,
				'first_year' => 2027,
				'last_year'  => 2027,
			),
			$result
		);
		$this->assertSame(
			array(
				'2027-01-01' => '元日',
				'2027-01-11' => '成人の日',
			),
			SEB_Holidays::get_year( 2027 )
		);
		$this->assertSame( array( '2026-01-01' => 'Old 2026' ), SEB_Holidays::get_year( 2026 ) );
		$this->assertSame( array( '2028-01-01' => 'Old 2028' ), SEB_Holidays::get_year( 2028 ) );
		$this->assertSame( array( 2028, 2027, 2026 ), SEB_Holidays::get_years() );
	}

	/**
	 * A file without holidays changes nothing.
	 */
	public function test_import_without_holidays_changes_nothing() {
		$this->insert_holiday( '2027-01-01', 'Keep me' );

		$args = SEB_Holidays_Page::process_import( "date,name\nnot a date,x\n" );

		$this->assertSame( 'error_empty', $args['seb_message'] );
		$this->assertSame( array( '2027-01-01' => 'Keep me' ), SEB_Holidays::get_year( 2027 ) );
	}

	/**
	 * The import result reports counts, years and skipped lines.
	 */
	public function test_process_import_result() {
		$csv  = $this->cabinet_office_csv() . "2028/2/30,Bad\n2028/1/1,元日\n";
		$args = SEB_Holidays_Page::process_import( $csv );

		$this->assertSame( 'imported', $args['seb_message'] );
		$this->assertSame( 3, $args['seb_count'] );
		$this->assertSame( 2027, $args['seb_from'] );
		$this->assertSame( 2028, $args['seb_to'] );
		$this->assertSame( 1, $args['seb_skipped'] );
		$this->assertSame( '4', $args['seb_lines'] );

		$messages = SEB_Holidays_Page::messages(
			'imported',
			array(
				'count'   => 3,
				'from'    => 2027,
				'to'      => 2028,
				'skipped' => 1,
				'lines'   => '4',
			)
		);
		$this->assertSame( 'Imported 3 holidays for 2027-2028.', $messages[0]['text'] );
		$this->assertSame( 'warning', $messages[1]['type'] );
		$this->assertSame( 'Skipped 1 line that could not be read (line 4).', $messages[1]['text'] );
	}

	/**
	 * Imported holidays are used by the availability calculation.
	 */
	public function test_imported_holiday_is_used_by_schedule() {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		SEB_Event_Type::save_settings(
			$event_id,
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
		SEB_Rules::save_rules(
			$event_id,
			array(
				array(
					'weekdays'    => array( '1', '2', '3', '4', '5' ),
					'start_times' => '11:00',
				),
				array(
					'weekdays'    => array( '6', '7', '8' ),
					'start_times' => '11:00, 14:00',
				),
			)
		);
		$now = new DateTimeImmutable( '2026-12-01 09:00:00', wp_timezone() );

		SEB_Holidays_Page::process_import( $this->cabinet_office_csv() );

		$sessions = SEB_Schedule::get_sessions( $event_id, '2027-01-11', '2027-01-12', $now );
		$this->assertSame( array( '11:00', '14:00' ), wp_list_pluck( $sessions['2027-01-11'], 'time' ) );
		$this->assertSame( array( '11:00' ), wp_list_pluck( $sessions['2027-01-12'], 'time' ) );
	}

	/**
	 * Single holidays can be added, renamed and deleted.
	 */
	public function test_add_and_delete() {
		$this->assertTrue( SEB_Holidays::add( '2027-08-11', '山の日' ) );
		$this->assertTrue( SEB_Holidays::add( '2027-08-11', 'Mountain Day' ) );
		$this->assertSame( array( '2027-08-11' => 'Mountain Day' ), SEB_Holidays::get_year( 2027 ) );

		$this->assertSame( 'date', SEB_Holidays::add( '2027-02-30', 'x' )->get_error_code() );
		$this->assertSame( 'name', SEB_Holidays::add( '2027-08-12', '<b></b> ' )->get_error_code() );

		SEB_Holidays::add( '2027-08-13', str_repeat( 'あ', 150 ) );
		$this->assertSame( 100, mb_strlen( SEB_Holidays::get_year( 2027 )['2027-08-13'] ) );

		$this->assertTrue( SEB_Holidays::delete( '2027-08-11' ) );
		$this->assertFalse( SEB_Holidays::delete( '2027-08-11' ) );
	}

	/**
	 * Form processing for add and delete.
	 */
	public function test_process_add_and_delete() {
		$args = SEB_Holidays_Page::process_add(
			array(
				'date' => '2027-08-11',
				'name' => 'Mountain Day',
			)
		);
		$this->assertSame( 'added', $args['seb_message'] );
		$this->assertSame( 2027, $args['year'] );

		$this->assertSame( 'error_name', SEB_Holidays_Page::process_add( array( 'date' => '2027-08-11' ) )['seb_message'] );

		$this->assertSame( 'deleted', SEB_Holidays_Page::process_delete( array( 'date' => '2027-08-11' ) )['seb_message'] );
		$this->assertSame( 'not_found', SEB_Holidays_Page::process_delete( array( 'date' => '2027-08-11' ) )['seb_message'] );
		$this->assertSame( 'not_found', SEB_Holidays_Page::process_delete( array( 'date' => 'bad' ) )['seb_message'] );
	}

	/**
	 * Uploads are checked before they are read.
	 */
	public function test_read_upload() {
		$path = $this->temp_file( $this->cabinet_office_csv() );
		$file = array(
			'name'     => 'syukujitsu.csv',
			'tmp_name' => $path,
			'size'     => filesize( $path ),
			'error'    => UPLOAD_ERR_OK,
		);

		$this->assertSame( $this->cabinet_office_csv(), SEB_Holidays_Page::read_upload( $file, false ) );
		$this->assertSame( 'upload', SEB_Holidays_Page::read_upload( $file )->get_error_code(), 'Files that were not uploaded over HTTP are refused.' );
		$this->assertSame( 'no_file', SEB_Holidays_Page::read_upload( array() )->get_error_code() );
		$this->assertSame( 'type', SEB_Holidays_Page::read_upload( array( 'name' => 'holidays.xlsx' ) + $file, false )->get_error_code() );
		$this->assertSame( 'too_large', SEB_Holidays_Page::read_upload( array( 'size' => SEB_Holidays::MAX_FILE_BYTES + 1 ) + $file, false )->get_error_code() );
		$this->assertSame( 'too_large', SEB_Holidays_Page::read_upload( array( 'error' => UPLOAD_ERR_INI_SIZE ) + $file, false )->get_error_code() );
		$this->assertSame( 'upload', SEB_Holidays_Page::read_upload( array( 'error' => UPLOAD_ERR_PARTIAL ) + $file, false )->get_error_code() );

		wp_delete_file( $path );
	}

	/**
	 * Only administrators can change holidays.
	 */
	public function test_verify_request_requires_administrator() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Holidays_Page::IMPORT_ACTION );
		SEB_Holidays_Page::verify_request( SEB_Holidays_Page::IMPORT_ACTION );
		$this->assertTrue( true, 'Administrator with a valid nonce passes.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Holidays_Page::IMPORT_ACTION );
		$this->expectException( WPDieException::class );
		SEB_Holidays_Page::verify_request( SEB_Holidays_Page::IMPORT_ACTION );
	}

	/**
	 * The screen lists the holidays of the selected year for administrators only.
	 */
	public function test_render() {
		$this->insert_holiday( '2027-01-11', '成人の日' );
		$this->insert_holiday( '2026-01-01', '元日' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'year'        => '2027',
			'seb_message' => 'deleted',
			'seb_date'    => '2027-02-11',
		);
		ob_start();
		SEB_Holidays_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( '成人の日', $html );
		$this->assertStringNotContainsString( '元日', $html );
		$this->assertStringContainsString( 'value="2027-01-11"', $html );
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $html );
		$this->assertStringContainsString( 'was deleted', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		ob_start();
		SEB_Holidays_Page::render();
		$this->assertSame( '', ob_get_clean() );
	}
}
