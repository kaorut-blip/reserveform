<?php
/**
 * Tests for the events list.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Event_List: the main calendar shortcode and the help tab.
 */
class SEB_Event_List_Test extends WP_UnitTestCase {

	/**
	 * The events list shows one shared shortcode without an event shortcode column.
	 */
	public function test_main_calendar_shortcode() {
		ob_start();
		SEB_Event_List::render_main_calendar();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $html, '[seb_calendar]' ) );
		$this->assertStringNotContainsString( 'events=', $html );

		$this->assertStringNotContainsString( '<code', $html, 'Text copied from <code> could be pasted as inline code.' );
		$this->assertStringContainsString( 'value="[seb_calendar]"', $html );
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringContainsString( 'class="button button-small seb-copy-button"', $html );

		$columns = apply_filters( 'manage_' . SEB_Event_Type::POST_TYPE . '_posts_columns', array( 'title' => 'Title' ) );
		$this->assertArrayNotHasKey( 'seb_shortcode', $columns );
	}

	/**
	 * Only the events list shows the main calendar instructions.
	 */
	public function test_help_tab() {
		$notice = array( 'SEB_Event_List', 'render_main_calendar' );
		set_current_screen( 'edit-post' );
		SEB_Event_List::load();
		$this->assertNull( get_current_screen()->get_help_tab( SEB_Event_List::HELP_TAB ) );
		$this->assertFalse( has_action( 'admin_notices', $notice ) );

		set_current_screen( 'edit-' . SEB_Event_Type::POST_TYPE );
		SEB_Event_List::load();
		$tab = get_current_screen()->get_help_tab( SEB_Event_List::HELP_TAB );
		$this->assertIsArray( $tab );
		$this->assertSame( 10, has_action( 'admin_notices', $notice ) );
		$this->assertStringContainsString( '[seb_calendar]', $tab['content'] );
		$this->assertStringContainsString( '[seb_calendar events=&quot;12,15&quot;]', $tab['content'] );
		$this->assertStringContainsString( '[seb_booking_form]', $tab['content'] );
		$this->assertStringContainsString( 'form=&quot;34&quot;', $tab['content'] );
		$this->assertStringNotContainsString( 'events=&quot;12&quot;', $tab['content'] );
		$this->assertStringNotContainsString( '<code', $tab['content'] );
		$this->assertSame( 4, substr_count( $tab['content'], 'seb-copy-button' ) );

		remove_action( 'admin_notices', $notice );
		set_current_screen( 'front' );
	}
}
