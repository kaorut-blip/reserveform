<?php
/**
 * Tests for the bookings list, status changes and their REST endpoints.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Booking::change_status(), SEB_Booking_Query, SEB_Bookings_Page and the REST endpoints.
 */
class SEB_Bookings_Admin_Test extends WP_UnitTestCase {

	/**
	 * Event with a daily 11:00 session.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Booking staff member.
	 *
	 * @var int
	 */
	private $staff_id;

	/**
	 * Creates the event and a staff member.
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
		SEB_Settings::save( array( 'shop_phone' => '000-1111-2222' ) );
		$this->staff_id = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );
		reset_phpmailer_instance();
	}

	/**
	 * Empties the mailbox and the request.
	 */
	public function tear_down() {
		reset_phpmailer_instance();
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	/**
	 * Makes a booking and returns its ID.
	 *
	 * @param string $name  Customer name.
	 * @param string $date  Session date.
	 * @param string $phone Phone number.
	 * @return int
	 */
	private function book( string $name = 'Test User', string $date = '2027-01-10', string $phone = '090-0000-1111' ): int {
		global $wpdb;

		$number = SEB_Booking::create(
			array(
				'event'      => $this->event_id,
				'date'       => $date,
				'time'       => '11:00',
				'quantities' => array( 'adult' => 2 ),
				'fields'     => array(
					'name'      => $name,
					'name_kana' => 'Test Kana',
					'email'     => 'customer@example.com',
					'phone'     => $phone,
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
	 * Types of the emails in the mail log for a booking.
	 *
	 * @param int $id Booking ID.
	 * @return string[]
	 */
	private function get_mail_types( int $id ): array {
		global $wpdb;

		$table = SEB_Install::table_name( 'mail_log' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test table name.
		return $wpdb->get_col( $wpdb->prepare( "SELECT mail_type FROM {$table} WHERE booking_id = %d ORDER BY id", $id ) );
	}

	/**
	 * Approving records who and when, and sends the confirmation with the message.
	 */
	public function test_approve() {
		$id = $this->book();
		reset_phpmailer_instance();

		$result = SEB_Booking::change_status( $id, 'approved', 'Please arrive 10 minutes early.', $this->staff_id, new DateTimeImmutable( '2027-01-06 09:30', wp_timezone() ) );

		$this->assertSame(
			array(
				'status'    => 'approved',
				'mail_sent' => true,
			),
			$result
		);
		$booking = SEB_Booking::get( $id );
		$this->assertSame( 'approved', $booking['status'] );
		$this->assertSame( (string) $this->staff_id, $booking['approved_by'] );
		$this->assertSame( '2027-01-06 09:30:00', $booking['approved_at'] );
		$this->assertSame( '2027-01-06 09:30:00', $booking['updated_at'] );

		$mail = tests_retrieve_phpmailer_instance()->get_sent( 0 );
		$this->assertStringContainsString( 'confirmed', $mail->subject );
		$this->assertStringContainsString( 'Please arrive 10 minutes early.', $mail->body );
		$this->assertStringContainsString( '000-1111-2222', $mail->body );
		$this->assertSame( array( 'received', 'notify', 'approved' ), $this->get_mail_types( $id ) );
	}

	/**
	 * Only the allowed status changes are made, each once.
	 */
	public function test_status_transitions() {
		$this->assertTrue( SEB_Booking::can_change_status( 'pending', 'approved' ) );
		$this->assertTrue( SEB_Booking::can_change_status( 'pending', 'declined' ) );
		$this->assertTrue( SEB_Booking::can_change_status( 'approved', 'cancelled' ) );
		$this->assertFalse( SEB_Booking::can_change_status( 'pending', 'cancelled' ) );
		$this->assertFalse( SEB_Booking::can_change_status( 'approved', 'declined' ) );
		$this->assertFalse( SEB_Booking::can_change_status( 'declined', 'approved' ) );
		$this->assertFalse( SEB_Booking::can_change_status( 'cancelled', 'approved' ) );
		$this->assertFalse( SEB_Booking::can_change_status( 'pending', 'pending' ) );

		$id = $this->book();
		$this->assertWPError( SEB_Booking::change_status( $id, 'cancelled' ) );
		$this->assertIsArray( SEB_Booking::change_status( $id, 'approved' ) );

		// A second click (or another staff member) does not approve or email again.
		$again = SEB_Booking::change_status( $id, 'approved' );
		$this->assertWPError( $again );
		$this->assertSame( 'seb_status', $again->get_error_code() );

		$this->assertIsArray( SEB_Booking::change_status( $id, 'cancelled', '', $this->staff_id ) );
		$this->assertSame( 'cancelled', SEB_Booking::get( $id )['status'] );
		$this->assertSame( array( 'received', 'notify', 'approved', 'cancelled' ), $this->get_mail_types( $id ) );

		$this->assertSame( 'seb_not_found', SEB_Booking::change_status( $id + 1000, 'approved' )->get_error_code() );
	}

	/**
	 * Declined and cancelled bookings free their seats.
	 */
	public function test_declined_booking_frees_seats() {
		$id = $this->book();
		$this->assertSame( 2, SEB_Schedule::count_booked( $this->event_id, '2027-01-10', '11:00' ) );

		SEB_Booking::change_status( $id, 'declined' );
		$this->assertSame( 0, SEB_Schedule::count_booked( $this->event_id, '2027-01-10', '11:00' ) );
	}

	/**
	 * A failed email does not undo the status change.
	 */
	public function test_failed_email_keeps_status() {
		$id = $this->book();
		add_filter( 'pre_wp_mail', '__return_false' );
		$result = SEB_Booking::change_status( $id, 'declined', '', $this->staff_id );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( $result['mail_sent'] );
		$this->assertSame( 'declined', SEB_Booking::get( $id )['status'] );
		$this->assertNull( SEB_Booking::get( $id )['approved_at'] );
		$this->assertSame( (string) $this->staff_id, SEB_Booking::get( $id )['updated_by'] );
	}

	/**
	 * The confirmation form result is turned into redirect arguments.
	 */
	public function test_process_operation() {
		$id = $this->book();

		$this->assertSame(
			array(
				'view'       => 'booking',
				'id'         => $id,
				'seb_result' => 'approve',
				'seb_mail'   => 'sent',
			),
			SEB_Bookings_Page::process_operation( $id, 'approve', '' )
		);
		$this->assertSame( 'not_changed', SEB_Bookings_Page::process_operation( $id, 'decline', '' )['seb_result'] );
		$this->assertSame( 'invalid', SEB_Bookings_Page::process_operation( $id, 'delete', '' )['seb_result'] );
	}

	/**
	 * Bulk approval approves pending bookings only.
	 */
	public function test_bulk_approve() {
		$first  = $this->book( 'First' );
		$second = $this->book( 'Second' );
		$third  = $this->book( 'Third' );
		SEB_Booking::change_status( $third, 'declined' );

		$this->assertSame(
			array(
				'seb_approved'    => 2,
				'seb_skipped'     => 1,
				'seb_mail_failed' => 0,
			),
			SEB_Bookings_Page::process_bulk( array( $first, $second, $third, $first, 0 ) )
		);
		$this->assertSame( 'approved', SEB_Booking::get( $first )['status'] );
		$this->assertSame( 'approved', SEB_Booking::get( $second )['status'] );
		$this->assertSame( 'declined', SEB_Booking::get( $third )['status'] );
	}

	/**
	 * Bookings are found by status, event, date and text; phone numbers with or without hyphens.
	 */
	public function test_find_bookings() {
		$first  = $this->book( 'Hanako Test', '2027-01-10', '090-1234-5678' );
		$second = $this->book( 'Taro Sample', '2027-01-12', '03 9876 5432' );
		SEB_Booking::change_status( $second, 'approved' );

		$find = function ( array $raw ) {
			return array_map( 'intval', array_column( SEB_Booking_Query::find( SEB_Booking_Query::sanitize_filters( $raw ) )['items'], 'id' ) );
		};

		$this->assertSame( array( $second, $first ), $find( array() ) );
		$this->assertSame( array( $first ), $find( array( 'status' => 'pending' ) ) );
		$this->assertSame( array( $second, $first ), $find( array( 'status' => 'unknown' ) ) );
		$this->assertSame( array( $second ), $find( array( 'from' => '2027-01-11' ) ) );
		$this->assertSame( array( $first ), $find( array( 'to' => '2027-01-10' ) ) );
		$this->assertSame( array( $first ), $find( array( 's' => 'hanako' ) ) );
		$this->assertSame( array( $first ), $find( array( 's' => '09012345678' ) ) );
		$this->assertSame( array( $second ), $find( array( 's' => '9876-5432' ) ) );
		$this->assertSame( array(), $find( array( 's' => '100%' ) ) );
		$this->assertSame( array(), $find( array( 'event' => $this->event_id + 1 ) ) );

		$sorted = SEB_Booking_Query::find( SEB_Booking_Query::sanitize_filters( array() ), 1, 20, 'event_date', 'asc' );
		$this->assertSame( array( $first, $second ), array_map( 'intval', array_column( $sorted['items'], 'id' ) ) );
		$this->assertSame( 2, $sorted['total'] );

		$page = SEB_Booking_Query::find( SEB_Booking_Query::sanitize_filters( array() ), 2, 1 );
		$this->assertSame( array( $first ), array_map( 'intval', array_column( $page['items'], 'id' ) ) );

		$this->assertSame(
			array(
				'all'       => 2,
				'pending'   => 1,
				'approved'  => 1,
				'declined'  => 0,
				'cancelled' => 0,
			),
			SEB_Booking_Query::count_by_status( SEB_Booking_Query::sanitize_filters( array( 'status' => 'approved' ) ) )
		);
	}

	/**
	 * Invalid filters are ignored.
	 */
	public function test_sanitize_filters() {
		$this->assertSame(
			array(
				'status' => '',
				'event'  => 0,
				'from'   => '',
				'to'     => '2027-01-31',
				'time'   => '',
				'search' => 'abc',
			),
			SEB_Booking_Query::sanitize_filters(
				array(
					'status' => 'deleted',
					'event'  => 'x',
					'from'   => '2027-02-30',
					'to'     => '2027-01-31',
					's'      => ' <b>abc</b> ',
				)
			)
		);
	}

	/**
	 * The details include every answer.
	 */
	public function test_detail_rows() {
		$rows = SEB_Booking::detail_rows( SEB_Booking::get( $this->book() ) );

		$this->assertContains( array( 'Full name', 'Test User' ), $rows );
		$this->assertContains( array( 'Price', '2,000 yen' ), $rows );
		$this->assertContains( array( 'I agree to the notes and the privacy policy.', 'Yes' ), $rows );
		$this->assertNotContains( 'Remarks', array_column( $rows, 0 ), 'Empty answers are left out.' );
	}

	/**
	 * The REST endpoints need the booking capability.
	 */
	public function test_rest_endpoints() {
		$id     = $this->book();
		$server = rest_get_server();

		$request = new WP_REST_Request( 'POST', '/seb/v1/bookings/' . $id . '/approve' );
		$request->set_param( 'message', 'See you soon.' );
		$this->assertSame( 401, $server->dispatch( $request )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $server->dispatch( $request )->get_status() );

		wp_set_current_user( $this->staff_id );
		$response = $server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'id'        => $id,
				'status'    => 'approved',
				'mail_sent' => true,
			),
			$response->get_data()
		);

		$this->assertSame( 409, $server->dispatch( new WP_REST_Request( 'POST', '/seb/v1/bookings/' . $id . '/decline' ) )->get_status() );
		$this->assertSame( 200, $server->dispatch( new WP_REST_Request( 'POST', '/seb/v1/bookings/' . $id . '/cancel' ) )->get_status() );
		$this->assertSame( 404, $server->dispatch( new WP_REST_Request( 'POST', '/seb/v1/bookings/' . $id . '/delete' ) )->get_status() );
	}

	/**
	 * Without the shop phone number, nothing can be approved; declining still works.
	 */
	public function test_approval_needs_shop_phone() {
		$first  = $this->book( 'First' );
		$second = $this->book( 'Second' );
		SEB_Settings::save( array( 'shop_phone' => '' ) );
		reset_phpmailer_instance();

		$this->assertSame( 'seb_no_shop_phone', SEB_Booking::change_status( $first, 'approved' )->get_error_code() );
		$this->assertSame( 'no_phone', SEB_Bookings_Page::process_operation( $first, 'approve', '' )['seb_result'] );
		$this->assertSame( array( 'seb_no_phone' => 1 ), SEB_Bookings_Page::process_bulk( array( $first, $second ) ) );
		$this->assertSame( 'pending', SEB_Booking::get( $first )['status'] );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ), 'No email is sent.' );

		$this->assertIsArray( SEB_Booking::change_status( $second, 'declined' ) );
	}

	/**
	 * The bulk action and the confirmation form check the nonce.
	 */
	public function test_handle_load_checks_nonce() {
		wp_set_current_user( $this->staff_id );
		$post                      = array(
			'action'  => SEB_Bookings_Page::BULK_APPROVE,
			'booking' => array( '1' ),
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $post;
		$_REQUEST                  = $post;

		$this->expectException( WPDieException::class );
		SEB_Bookings_Page::handle_load();
	}

	/**
	 * Sends a bulk action of the list as the form does: by POST, with the filters in the address.
	 *
	 * @param array<string, mixed>  $post  Form fields.
	 * @param array<string, string> $query Address parameters.
	 * @return array<string, string|int>|null
	 */
	private function post_bulk( array $post, array $query = array() ): ?array {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET                      = $query;
		$_POST                     = $post;
		$_REQUEST                  = array_merge( $query, $post );

		return SEB_Bookings_Page::process_bulk_request();
	}

	/**
	 * A bulk action is taken only by POST, and the list comes back with the same filters, sorting and page.
	 */
	public function test_bulk_action_by_post_keeps_filters() {
		$first  = $this->book( 'First' );
		$second = $this->book( 'Second' );
		wp_set_current_user( $this->staff_id );
		$query = array(
			'page'    => SEB_Bookings_Page::SLUG,
			'status'  => 'pending',
			'event'   => (string) $this->event_id,
			'from'    => '2027-01-01',
			'to'      => '2027-01-31',
			's'       => 'First',
			'orderby' => 'event_date',
			'order'   => 'asc',
			'paged'   => '2',
		);

		$args = $this->post_bulk(
			array(
				'action'   => SEB_Bookings_Page::BULK_APPROVE,
				'action2'  => '-1',
				'booking'  => array( (string) $first ),
				'_wpnonce' => wp_create_nonce( 'bulk-seb_bookings' ),
				'event'    => '999',
			),
			$query
		);

		$this->assertSame( 'approved', SEB_Booking::get( $first )['status'] );
		$this->assertSame( 'pending', SEB_Booking::get( $second )['status'] );
		$this->assertSame( 1, $args['seb_approved'] );
		foreach ( array( 'status', 'from', 'to', 's', 'orderby', 'order', 'paged' ) as $key ) {
			$this->assertSame( $query[ $key ], (string) $args[ $key ], $key );
		}
		$this->assertSame( (string) $this->event_id, (string) $args['event'], 'The filters of the address are kept, not the unapplied form fields.' );
	}

	/**
	 * A bulk action in the address (GET), such as filtering with a bulk action chosen, changes nothing.
	 */
	public function test_bulk_action_by_get_is_ignored() {
		$id = $this->book();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( SEB_Bookings_Page::BULK_APPROVE, SEB_Bookings_Page::BULK_DELETE ) as $action ) {
			$query                     = array(
				'action'   => $action,
				'booking'  => array( (string) $id ),
				'_wpnonce' => wp_create_nonce( 'bulk-seb_bookings' ),
			);
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET                      = $query;
			$_REQUEST                  = $query;

			$this->assertNull( SEB_Bookings_Page::process_bulk_request(), $action );
			$this->assertSame( 'pending', SEB_Booking::get( $id )['status'], $action );
		}
	}

	/**
	 * A bulk action by POST needs the nonce of the list and the capability of the action.
	 */
	public function test_bulk_action_checks_nonce_and_capability() {
		$id = $this->book();

		$cases = array(
			'no nonce'          => array( $this->staff_id, SEB_Bookings_Page::BULK_APPROVE, '' ),
			'other nonce'       => array( $this->staff_id, SEB_Bookings_Page::BULK_APPROVE, 'seb_delete_booking_' . $id ),
			'subscriber'        => array( self::factory()->user->create( array( 'role' => 'subscriber' ) ), SEB_Bookings_Page::BULK_APPROVE, 'bulk-seb_bookings' ),
			'staff delete'      => array( $this->staff_id, SEB_Bookings_Page::BULK_DELETE, 'bulk-seb_bookings' ),
			'subscriber delete' => array( self::factory()->user->create( array( 'role' => 'subscriber' ) ), SEB_Bookings_Page::BULK_DELETE, 'bulk-seb_bookings' ),
		);
		foreach ( $cases as $label => list( $user, $action, $nonce ) ) {
			wp_set_current_user( $user );
			$post = array(
				'action'  => $action,
				'booking' => array( (string) $id ),
			);
			if ( '' !== $nonce ) {
				$post['_wpnonce'] = wp_create_nonce( $nonce );
			}
			try {
				$this->post_bulk( $post );
				$this->fail( $label . ' must be stopped.' );
			} catch ( WPDieException $e ) {
				$this->assertNotNull( SEB_Booking::get( $id ), $label );
				$this->assertSame( 'pending', SEB_Booking::get( $id )['status'], $label );
			}
		}

		// Administrators can delete in bulk.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$args = $this->post_bulk(
			array(
				'action'   => SEB_Bookings_Page::BULK_DELETE,
				'booking'  => array( (string) $id ),
				'_wpnonce' => wp_create_nonce( 'bulk-seb_bookings' ),
			),
			array( 'status' => 'pending' )
		);
		$this->assertNull( SEB_Booking::get( $id ) );
		$this->assertSame( 1, $args['seb_deleted'] );
		$this->assertSame( 'pending', $args['status'] );
	}

	/**
	 * The Apply buttons send the list by POST to the filtered list; the form itself (filtering) stays GET.
	 */
	public function test_bulk_buttons_post_to_the_filtered_list() {
		$this->book();
		require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-list-table.php';
		set_current_screen( 'seb_event_page_seb-bookings' );
		wp_set_current_user( $this->staff_id );
		$_GET = array(
			'page'   => SEB_Bookings_Page::SLUG,
			'status' => 'pending',
			'from'   => '2027-01-01',
		);

		ob_start();
		SEB_Bookings_Page::render();
		$html = (string) ob_get_clean();
		set_current_screen( 'front' );

		$this->assertMatchesRegularExpression( '/<form method="get"[^>]*data-seb-bulk-confirm/', $html );
		$this->assertSame( 2, preg_match_all( '/id="doaction2?" formmethod="post" formaction="([^"]+)"/', $html, $m ) );
		foreach ( $m[1] as $url ) {
			$url = html_entity_decode( $url );
			$this->assertStringContainsString( 'page=' . SEB_Bookings_Page::SLUG, $url );
			$this->assertStringContainsString( 'status=pending', $url );
			$this->assertStringContainsString( 'from=2027-01-01', $url );
		}
	}

	/**
	 * Deleting removes the booking and its mail log, frees the seats and sends no email.
	 */
	public function test_delete() {
		$first  = $this->book( 'First' );
		$second = $this->book( 'Second' );
		SEB_Booking::change_status( $first, 'approved' );
		$this->assertNotSame( array(), $this->get_mail_types( $first ) );
		$this->assertSame( 4, SEB_Schedule::count_booked( $this->event_id, '2027-01-10', '11:00' ) );
		reset_phpmailer_instance();

		$this->assertTrue( SEB_Booking::delete( $first ) );
		$this->assertNull( SEB_Booking::get( $first ) );
		$this->assertSame( array(), $this->get_mail_types( $first ) );
		$this->assertSame( 'pending', SEB_Booking::get( $second )['status'] );
		$this->assertSame( 2, SEB_Schedule::count_booked( $this->event_id, '2027-01-10', '11:00' ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ), 'No email is sent.' );

		$this->assertFalse( SEB_Booking::delete( $first ) );
	}

	/**
	 * Bookings of every status are deleted; repeated, empty and missing IDs are not counted.
	 */
	public function test_process_delete() {
		$pending   = $this->book( 'Pending' );
		$approved  = $this->book( 'Approved' );
		$declined  = $this->book( 'Declined' );
		$cancelled = $this->book( 'Cancelled' );
		SEB_Booking::change_status( $approved, 'approved' );
		SEB_Booking::change_status( $declined, 'declined' );
		SEB_Booking::change_status( $cancelled, 'approved' );
		SEB_Booking::change_status( $cancelled, 'cancelled' );
		reset_phpmailer_instance();

		$this->assertSame(
			array( 'seb_deleted' => 4 ),
			SEB_Bookings_Page::process_delete( array( $pending, $approved, $declined, $cancelled, $pending, 0, $cancelled + 1000 ) )
		);
		foreach ( array( $pending, $approved, $declined, $cancelled ) as $id ) {
			$this->assertNull( SEB_Booking::get( $id ) );
		}
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 0 ), 'No email is sent.' );
	}

	/**
	 * Only administrators can delete, with the right nonce; booking staff cannot.
	 */
	public function test_delete_permission_and_nonce() {
		$id    = $this->book();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		try {
			// The delete button of the booking details.
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_GET                      = array(
				'view' => 'booking',
				'id'   => (string) $id,
			);
			$_POST                     = array( 'seb_delete' => '1' );

			wp_set_current_user( $this->staff_id );
			$_REQUEST = array( '_wpnonce' => wp_create_nonce( SEB_Bookings_Page::delete_nonce_action( $id ) ) );
			try {
				SEB_Bookings_Page::handle_load();
				$this->fail( 'Booking staff must not delete bookings.' );
			} catch ( WPDieException $e ) {
				$this->assertNotNull( SEB_Booking::get( $id ) );
			}

			wp_set_current_user( $admin );
			$_REQUEST = array( '_wpnonce' => wp_create_nonce( SEB_Bookings_Page::delete_nonce_action( $id + 1 ) ) );
			try {
				SEB_Bookings_Page::handle_load();
				$this->fail( 'The nonce of another booking must stop the request.' );
			} catch ( WPDieException $e ) {
				$this->assertNotNull( SEB_Booking::get( $id ) );
			}

			// The bulk action of the list.
			$_GET = array();

			wp_set_current_user( $this->staff_id );
			$post     = array(
				'action'   => SEB_Bookings_Page::BULK_DELETE,
				'booking'  => array( (string) $id ),
				'_wpnonce' => wp_create_nonce( 'bulk-seb_bookings' ),
			);
			$_POST    = $post;
			$_REQUEST = $post;
			try {
				SEB_Bookings_Page::handle_load();
				$this->fail( 'Booking staff must not delete bookings in bulk.' );
			} catch ( WPDieException $e ) {
				$this->assertNotNull( SEB_Booking::get( $id ) );
			}

			// Different actions above and below the table: nothing is done.
			wp_set_current_user( $admin );
			$post     = array(
				'action'   => SEB_Bookings_Page::BULK_APPROVE,
				'action2'  => SEB_Bookings_Page::BULK_DELETE,
				'booking'  => array( (string) $id ),
				'_wpnonce' => wp_create_nonce( 'bulk-seb_bookings' ),
			);
			$_POST    = $post;
			$_REQUEST = $post;
			SEB_Bookings_Page::handle_load();
			$this->assertSame( 'pending', SEB_Booking::get( $id )['status'] );
		} finally {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_POST                     = array();
			$_REQUEST                  = array();
		}
	}

	/**
	 * Administrators get the delete controls for bookings of any status; booking staff do not.
	 */
	public function test_delete_controls() {
		$pending  = $this->book( 'Pending' );
		$approved = $this->book( 'Approved' );
		SEB_Booking::change_status( $approved, 'approved' );

		require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-list-table.php';
		set_current_screen( 'seb_event_page_seb-bookings' );
		$bulk_actions = new ReflectionMethod( SEB_Bookings_List_Table::class, 'get_bulk_actions' );
		$checkbox     = new ReflectionMethod( SEB_Bookings_List_Table::class, 'column_cb' );
		$_GET         = array(
			'view' => 'booking',
			'id'   => (string) $approved,
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$table = new SEB_Bookings_List_Table( SEB_Booking_Query::sanitize_filters( array() ) );
		$this->assertArrayHasKey( SEB_Bookings_Page::BULK_DELETE, $bulk_actions->invoke( $table ) );
		$this->assertStringContainsString( 'name="booking[]"', $checkbox->invoke( $table, SEB_Booking::get( $approved ) ) );

		ob_start();
		SEB_Bookings_Page::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Delete this booking', $html );
		$this->assertStringContainsString( 'name="seb_delete"', $html );
		$this->assertStringContainsString( 'data-seb-confirm="Delete 1 booking? No email will be sent. This cannot be undone."', $html );

		wp_set_current_user( $this->staff_id );
		$table = new SEB_Bookings_List_Table( SEB_Booking_Query::sanitize_filters( array() ) );
		$this->assertArrayNotHasKey( SEB_Bookings_Page::BULK_DELETE, $bulk_actions->invoke( $table ) );
		$this->assertSame( '', $checkbox->invoke( $table, SEB_Booking::get( $approved ) ) );
		$this->assertStringContainsString( 'name="booking[]"', $checkbox->invoke( $table, SEB_Booking::get( $pending ) ) );

		ob_start();
		SEB_Bookings_Page::render();
		$this->assertStringNotContainsString( 'seb_delete', (string) ob_get_clean() );

		set_current_screen( 'front' );
	}

	/**
	 * The list reports how many bookings were deleted.
	 */
	public function test_delete_notice() {
		$notice = new ReflectionMethod( SEB_Bookings_Page::class, 'render_delete_notice' );
		$_GET   = array( 'seb_deleted' => '2' );

		ob_start();
		$notice->invoke( null );
		$this->assertStringContainsString( 'Deleted 2 bookings. No emails were sent.', (string) ob_get_clean() );

		$_GET = array();
		ob_start();
		$notice->invoke( null );
		$this->assertSame( '', (string) ob_get_clean() );
	}
}
