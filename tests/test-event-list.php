<?php
/**
 * Tests for the events list.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Event_List: the shortcode column and the help tab.
 */
class SEB_Event_List_Test extends WP_UnitTestCase {

	/**
	 * The column comes right after the title and shows the event's calendar shortcode.
	 */
	public function test_column() {
		$columns = SEB_Event_List::add_column(
			array(
				'cb'    => '<input type="checkbox">',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', SEB_Event_List::COLUMN, 'date' ), array_keys( $columns ) );
		$this->assertArrayHasKey( SEB_Event_List::COLUMN, SEB_Event_List::add_column( array() ) );

		$event_id = self::factory()->post->create( array( 'post_type' => SEB_Event_Type::POST_TYPE ) );
		ob_start();
		SEB_Event_List::render_column( SEB_Event_List::COLUMN, $event_id );
		SEB_Event_List::render_column( 'date', $event_id );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<code class="seb-shortcode"', $html );
		$this->assertStringContainsString( '[seb_calendar events=&quot;' . $event_id . '&quot;]', $html );
		$this->assertSame( 1, substr_count( $html, '<code' ), 'Other columns are left alone.' );
		$this->assertSame( 10, has_filter( 'manage_' . SEB_Event_Type::POST_TYPE . '_posts_columns', array( 'SEB_Event_List', 'add_column' ) ) );
	}

	/**
	 * The events list gets the help tab; other lists do not.
	 */
	public function test_help_tab() {
		set_current_screen( 'edit-post' );
		SEB_Event_List::load();
		$this->assertNull( get_current_screen()->get_help_tab( SEB_Event_List::HELP_TAB ) );

		set_current_screen( 'edit-' . SEB_Event_Type::POST_TYPE );
		SEB_Event_List::load();
		$tab = get_current_screen()->get_help_tab( SEB_Event_List::HELP_TAB );
		$this->assertIsArray( $tab );
		$this->assertStringContainsString( '[seb_calendar events=&quot;12,15&quot;]', $tab['content'] );
		$this->assertStringContainsString( '[seb_booking_form]', $tab['content'] );
		$this->assertStringContainsString( 'form=&quot;34&quot;', $tab['content'] );

		set_current_screen( 'front' );
	}
}
