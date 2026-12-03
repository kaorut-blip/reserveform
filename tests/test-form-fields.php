<?php
/**
 * Tests for the booking form fields and their settings screen.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Form_Fields and SEB_Form_Fields_Page.
 */
class SEB_Form_Fields_Test extends WP_UnitTestCase {

	/**
	 * Rows as the settings screen posts them, without changes.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function get_rows(): array {
		$rows = array();
		foreach ( SEB_Form_Fields::get_fields() as $field ) {
			$row = array(
				'key'     => $field['key'],
				'type'    => $field['type'],
				'label'   => $field['label'],
				'options' => implode( "\r\n", $field['options'] ),
			);
			foreach ( array( 'required', 'visible' ) as $flag ) {
				if ( $field[ $flag ] ) {
					$row[ $flag ] = '1';
				}
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * A new list field.
	 *
	 * @param string $label   Label.
	 * @param string $options Choices.
	 * @return array<string, string>
	 */
	private function new_list( string $label, string $options ): array {
		return array(
			'key'     => '',
			'type'    => 'select',
			'label'   => $label,
			'options' => $options,
			'visible' => '1',
		);
	}

	/**
	 * Before anything is saved, the built-in fields are used; only the note is optional.
	 */
	public function test_defaults() {
		$fields = SEB_Form_Fields::get_visible_fields();

		$this->assertSame( array( 'name', 'name_kana', 'email', 'phone', 'note', 'agree' ), array_keys( $fields ) );
		$this->assertSame( array( 'note' ), array_keys( array_filter( $fields, static fn( $field ) => ! $field['required'] ) ) );
	}

	/**
	 * Saving without changes keeps every field as it is.
	 */
	public function test_save_without_changes() {
		$before = SEB_Form_Fields::get_fields();
		$this->assertSame( array( 'seb_message' => 'saved' ), SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $this->get_rows() ) ) );

		$this->assertSame( $before, SEB_Form_Fields::get_fields() );
		$this->assertSame( '', get_option( SEB_Form_Fields::OPTION )[0]['label'], 'Default labels follow the site language.' );
	}

	/**
	 * Fields can be renamed, hidden and moved.
	 */
	public function test_edit_built_in_fields() {
		$rows             = $this->get_rows();
		$rows[0]['label'] = 'Your name';
		unset( $rows[1]['visible'], $rows[3]['required'] );
		SEB_Form_Fields_Page::process_save( array( 'seb_fields' => array_reverse( $rows ) ) );
		$fields = SEB_Form_Fields::get_fields();

		$this->assertSame( array( 'agree', 'note', 'phone', 'email', 'name_kana', 'name' ), array_keys( $fields ) );
		$this->assertSame( 'Your name', $fields['name']['label'] );
		$this->assertFalse( $fields['phone']['required'] );
		$this->assertArrayNotHasKey( 'name_kana', SEB_Form_Fields::get_visible_fields() );
	}

	/**
	 * The name and email address stay shown and required, and built-in fields cannot be deleted.
	 */
	public function test_locked_fields() {
		SEB_Form_Fields_Page::process_save( array( 'seb_fields' => array( array( 'key' => 'email' ) ) ) );
		$fields = SEB_Form_Fields::get_fields();

		$this->assertTrue( $fields['email']['required'] );
		$this->assertTrue( $fields['email']['visible'] );
		$this->assertSame( 'email', $fields['email']['type'] );
		$this->assertCount( 6, $fields );
	}

	/**
	 * Added fields keep their key when edited, and disappear when removed.
	 */
	public function test_custom_fields() {
		$rows   = $this->get_rows();
		$rows[] = $this->new_list( 'How did you hear about us?', "Web\r\n\r\nFriend\r\nWeb" );
		SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $rows ) );
		$added = array_slice( SEB_Form_Fields::get_fields(), -1 );
		$key   = (string) key( $added );

		$this->assertStringStartsWith( 'custom_', $key );
		$this->assertSame( array( 'Web', 'Friend' ), $added[ $key ]['options'] );

		$rows             = $this->get_rows();
		$rows[6]['label'] = 'Source';
		SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $rows ) );
		$this->assertSame( 'Source', SEB_Form_Fields::get_fields()[ $key ]['label'] );

		unset( $rows[6] );
		SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $rows ) );
		$this->assertArrayNotHasKey( $key, SEB_Form_Fields::get_fields() );
	}

	/**
	 * Mistakes are reported by row. A saved field keeps its settings; empty new rows are ignored.
	 */
	public function test_errors() {
		$rows   = $this->get_rows();
		$rows[] = $this->new_list( 'Source', 'Web' );
		SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $rows ) );

		$rows               = $this->get_rows();
		$rows[6]['options'] = '';
		$rows[]             = $this->new_list( '', 'A' );
		$rows[]             = $this->new_list( '', '' );
		$args               = SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $rows ) );

		$this->assertSame( '7-options,8-label', $args['seb_errors'] );
		$this->assertCount( 7, SEB_Form_Fields::get_fields() );
		$this->assertSame( array( 'Web' ), array_values( SEB_Form_Fields::get_fields() )[6]['options'] );
		$this->assertSame( array( 'Row 7: Enter at least one choice.' ), SEB_Form_Fields_Page::error_messages( '7-options,x-label,8-<b>' ) );
	}

	/**
	 * The number of fields is limited.
	 */
	public function test_field_limit() {
		$rows = $this->get_rows();
		for ( $i = 0; $i < 25; $i++ ) {
			$rows[] = $this->new_list( 'List ' . $i, 'A' );
		}
		$args = SEB_Form_Fields_Page::process_save( array( 'seb_fields' => $rows ) );

		$this->assertSame( '31-too_many', $args['seb_errors'] );
		$this->assertCount( SEB_Form_Fields::MAX_FIELDS, SEB_Form_Fields::get_fields() );
	}

	/**
	 * Only administrators can open and save the screen.
	 */
	public function test_permissions() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		SEB_Form_Fields_Page::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'value="[seb_booking_form]"', $html );
		$this->assertStringContainsString( 'seb-copy-button', $html );
		$this->assertStringContainsString( 'name="seb_fields[0][key]" value="name"', $html );
		$this->assertStringContainsString( 'name="seb_fields[__INDEX__][label]"', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => SEB_Install::STAFF_ROLE ) ) );
		ob_start();
		SEB_Form_Fields_Page::render();
		$this->assertSame( '', ob_get_clean() );

		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Form_Fields_Page::SAVE_ACTION );
		$this->expectException( WPDieException::class );
		SEB_Form_Fields_Page::verify_request();
	}
}
