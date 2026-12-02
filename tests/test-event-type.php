<?php
/**
 * Tests for the event post type, its settings and the settings meta box.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Event_Type and SEB_Event_Meta_Box.
 */
class SEB_Event_Type_Test extends WP_UnitTestCase {

	/**
	 * Clears request state between tests.
	 */
	public function tear_down() {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Valid raw input for an event like "adults 2,000 yen, children free and not counted".
	 *
	 * @return array<string, mixed>
	 */
	private function valid_input(): array {
		return array(
			'color'           => '#8b1e3f',
			'capacity'        => '8',
			'deadline_days'   => '3',
			'max_per_booking' => '8',
			'categories'      => array(
				array(
					'key'    => 'adult',
					'label'  => '大人',
					'price'  => '2000',
					'counts' => '1',
				),
				array(
					'key'   => 'child',
					'label' => '小学生以下',
					'price' => '0',
				),
			),
			'duration'        => '約60分',
			'notes'           => 'Test notes',
			'inquiry_url'     => 'https://example.com/contact/',
			'approval_mode'   => 'approval',
		);
	}

	/**
	 * Creates an event post.
	 *
	 * @return int
	 */
	private function create_event(): int {
		return self::factory()->post->create( array( 'post_type' => SEB_Event_Type::POST_TYPE ) );
	}

	/**
	 * Simulates submitting the edit screen as the given user.
	 *
	 * @param int                  $user_id User ID.
	 * @param int                  $post_id Event post ID.
	 * @param array<string, mixed> $input   Raw (unslashed) meta box input.
	 * @param bool                 $nonce   Whether to include a valid nonce.
	 */
	private function submit( int $user_id, int $post_id, array $input, bool $nonce = true ) {
		wp_set_current_user( $user_id );
		$_POST = array( 'seb' => wp_slash( $input ) );
		if ( $nonce ) {
			$_POST[ SEB_Event_Meta_Box::NONCE_NAME ] = wp_create_nonce( SEB_Event_Meta_Box::NONCE_ACTION );
		}
		SEB_Event_Meta_Box::save( $post_id );
	}

	/**
	 * The post type is registered for the admin screens only.
	 */
	public function test_post_type_is_registered_and_not_public() {
		$this->assertTrue( post_type_exists( SEB_Event_Type::POST_TYPE ) );

		$object = get_post_type_object( SEB_Event_Type::POST_TYPE );
		$this->assertFalse( $object->public );
		$this->assertTrue( $object->show_ui );
		$this->assertTrue( post_type_supports( SEB_Event_Type::POST_TYPE, 'title' ) );
		$this->assertTrue( post_type_supports( SEB_Event_Type::POST_TYPE, 'editor' ) );
		$this->assertTrue( post_type_supports( SEB_Event_Type::POST_TYPE, 'thumbnail' ) );
	}

	/**
	 * Only administrators can create and edit events.
	 */
	public function test_only_administrators_can_edit_events() {
		$post_id = $this->create_event();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$staff   = self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) );
		$cap     = get_post_type_object( SEB_Event_Type::POST_TYPE )->cap->create_posts;

		$this->assertTrue( user_can( $admin, 'edit_post', $post_id ) );
		$this->assertTrue( user_can( $admin, $cap ) );

		foreach ( array( $editor, $staff ) as $user_id ) {
			$this->assertFalse( user_can( $user_id, 'edit_post', $post_id ) );
			$this->assertFalse( user_can( $user_id, 'delete_post', $post_id ) );
			$this->assertFalse( user_can( $user_id, $cap ) );
		}
	}

	/**
	 * A new event has defaults and no site-specific values.
	 */
	public function test_new_event_has_defaults() {
		$settings = SEB_Event_Type::get_settings( $this->create_event() );

		$this->assertSame( SEB_Event_Type::DEFAULT_COLOR, $settings['color'] );
		$this->assertSame( 0, $settings['capacity'] );
		$this->assertSame( 0, $settings['max_per_booking'] );
		$this->assertSame( array(), $settings['categories'] );
		$this->assertSame( 'approval', $settings['approval_mode'] );
	}

	/**
	 * Valid input is accepted as typed.
	 */
	public function test_sanitize_accepts_valid_input() {
		$result = SEB_Event_Type::sanitize_settings( $this->valid_input() );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( '#8b1e3f', $result['values']['color'] );
		$this->assertSame( 8, $result['values']['capacity'] );
		$this->assertSame( 3, $result['values']['deadline_days'] );
		$this->assertSame( 8, $result['values']['max_per_booking'] );
		$this->assertSame(
			array(
				array(
					'key'    => 'adult',
					'label'  => '大人',
					'price'  => 2000,
					'counts' => true,
				),
				array(
					'key'    => 'child',
					'label'  => '小学生以下',
					'price'  => 0,
					'counts' => false,
				),
			),
			$result['values']['categories']
		);
		$this->assertSame( 'https://example.com/contact/', $result['values']['inquiry_url'] );
	}

	/**
	 * Numbers typed with commas or full-width digits are understood.
	 */
	public function test_parse_int_handles_typed_numbers() {
		$this->assertSame( 2000, SEB_Event_Type::parse_int( '2,000' ) );
		$this->assertSame( 8, SEB_Event_Type::parse_int( ' ８ ' ) );
		$this->assertSame( 0, SEB_Event_Type::parse_int( '0' ) );
		$this->assertSame( -1, SEB_Event_Type::parse_int( '-1' ) );
		$this->assertNull( SEB_Event_Type::parse_int( '' ) );
		$this->assertNull( SEB_Event_Type::parse_int( '1.5' ) );
		$this->assertNull( SEB_Event_Type::parse_int( 'abc' ) );
		$this->assertNull( SEB_Event_Type::parse_int( array( '1' ) ) );
	}

	/**
	 * Out-of-range numbers are reported and left out.
	 */
	public function test_sanitize_rejects_invalid_numbers() {
		$input                    = $this->valid_input();
		$input['capacity']        = '0';
		$input['deadline_days']   = '-1';
		$input['max_per_booking'] = 'eight';

		$result = SEB_Event_Type::sanitize_settings( $input );

		$this->assertEqualsCanonicalizing( array( 'capacity', 'deadline_days', 'max_per_booking' ), $result['errors'] );
		$this->assertArrayNotHasKey( 'capacity', $result['values'] );
		$this->assertArrayNotHasKey( 'deadline_days', $result['values'] );
		$this->assertArrayNotHasKey( 'max_per_booking', $result['values'] );
	}

	/**
	 * A deadline of 0 days (same day) is allowed.
	 */
	public function test_sanitize_allows_zero_deadline() {
		$input                  = $this->valid_input();
		$input['deadline_days'] = '0';

		$result = SEB_Event_Type::sanitize_settings( $input );

		$this->assertNotContains( 'deadline_days', $result['errors'] );
		$this->assertSame( 0, $result['values']['deadline_days'] );
	}

	/**
	 * Bad color, URL, approval mode and HTML are neutralized.
	 */
	public function test_sanitize_neutralizes_bad_values() {
		$input                  = $this->valid_input();
		$input['color']         = 'red;background:url(x)';
		$input['inquiry_url']   = 'javascript:alert(1)';
		$input['approval_mode'] = 'anything';
		$input['notes']         = "<script>alert(1)</script>Line 1\nLine 2";

		$values = SEB_Event_Type::sanitize_settings( $input )['values'];

		$this->assertSame( SEB_Event_Type::DEFAULT_COLOR, $values['color'] );
		$this->assertSame( '', $values['inquiry_url'] );
		$this->assertSame( 'approval', $values['approval_mode'] );
		$this->assertStringNotContainsString( '<script>', $values['notes'] );
		$this->assertStringContainsString( "\n", $values['notes'] );
	}

	/**
	 * Rows without a name are dropped; missing or duplicate keys get new unique keys.
	 */
	public function test_sanitize_categories_keys_and_empty_rows() {
		$categories = SEB_Event_Type::sanitize_categories(
			array(
				array(
					'key'   => 'adult',
					'label' => 'Adult',
					'price' => '1000',
				),
				array(
					'key'   => 'adult',
					'label' => 'Senior',
					'price' => '800',
				),
				array(
					'key'   => '',
					'label' => 'Student',
					'price' => '-5',
				),
				array(
					'key'   => 'ghost',
					'label' => '   ',
				),
				'not a row',
			)
		);

		$this->assertCount( 3, $categories );
		$this->assertSame( 'adult', $categories[0]['key'] );

		$keys = wp_list_pluck( $categories, 'key' );
		$this->assertSame( $keys, array_unique( $keys ) );
		$this->assertNotSame( '', $categories[2]['key'] );
		$this->assertSame( 0, $categories[2]['price'] );
	}

	/**
	 * At least one named category is required.
	 */
	public function test_sanitize_requires_a_category() {
		$input               = $this->valid_input();
		$input['categories'] = array( array( 'label' => '' ) );

		$result = SEB_Event_Type::sanitize_settings( $input );

		$this->assertContains( 'categories', $result['errors'] );
		$this->assertArrayNotHasKey( 'categories', $result['values'] );
	}

	/**
	 * An administrator's submission is saved and read back.
	 */
	public function test_admin_submission_is_saved() {
		$post_id = $this->create_event();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$input   = $this->valid_input();

		$input['notes'] = 'Path C:\\tours\\ "quoted"';

		$this->submit( $admin, $post_id, $input );
		$settings = SEB_Event_Type::get_settings( $post_id );

		$this->assertSame( 8, $settings['capacity'] );
		$this->assertSame( 3, $settings['deadline_days'] );
		$this->assertSame( '#8b1e3f', $settings['color'] );
		$this->assertCount( 2, $settings['categories'] );
		$this->assertFalse( $settings['categories'][1]['counts'] );
		$this->assertSame( 'Path C:\\tours\\ "quoted"', $settings['notes'] );
		$this->assertFalse( get_transient( SEB_Event_Meta_Box::errors_transient_key() ) );
	}

	/**
	 * Invalid fields keep the previous value and are reported to the user.
	 */
	public function test_invalid_submission_keeps_previous_values() {
		$post_id = $this->create_event();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->submit( $admin, $post_id, $this->valid_input() );

		$input               = $this->valid_input();
		$input['capacity']   = '0';
		$input['duration']   = '90 min';
		$input['categories'] = array();
		$this->submit( $admin, $post_id, $input );

		$settings = SEB_Event_Type::get_settings( $post_id );
		$this->assertSame( 8, $settings['capacity'] );
		$this->assertCount( 2, $settings['categories'] );
		$this->assertSame( '90 min', $settings['duration'] );
		$this->assertEqualsCanonicalizing( array( 'capacity', 'categories' ), get_transient( SEB_Event_Meta_Box::errors_transient_key() ) );
	}

	/**
	 * Submissions without a valid nonce are ignored.
	 */
	public function test_submission_without_nonce_is_ignored() {
		$post_id = $this->create_event();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->submit( $admin, $post_id, $this->valid_input(), false );

		$this->assertSame( 0, SEB_Event_Type::get_settings( $post_id )['capacity'] );
	}

	/**
	 * Users who cannot edit events cannot change their settings.
	 */
	public function test_submission_by_editor_is_ignored() {
		$post_id = $this->create_event();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->submit( $editor, $post_id, $this->valid_input() );

		$this->assertSame( 0, SEB_Event_Type::get_settings( $post_id )['capacity'] );
	}

	/**
	 * The meta box renders saved values, escaped.
	 */
	public function test_meta_box_renders_saved_values() {
		$post_id = $this->create_event();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$input   = $this->valid_input();

		$input['categories'][0]['label'] = 'Adult "A" <b>';
		$this->submit( $admin, $post_id, $input );

		ob_start();
		SEB_Event_Meta_Box::render( get_post( $post_id ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'name="seb[capacity]"', $html );
		$this->assertStringContainsString( 'value="8"', $html );
		$this->assertStringContainsString( 'id="seb-category-template"', $html );
		$this->assertStringContainsString( SEB_Event_Meta_Box::NONCE_NAME, $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}
}
