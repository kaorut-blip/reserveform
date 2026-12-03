<?php
/**
 * Tests for the shortcodes in the post content.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Shortcodes::unwrap_code().
 */
class SEB_Shortcodes_Test extends WP_UnitTestCase {

	/**
	 * Clears the request.
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Inline code around the plugin's shortcodes is removed; other code is left alone.
	 */
	public function test_unwrap_code() {
		$this->assertSame( '[seb_booking_form]', SEB_Shortcodes::unwrap_code( '<p class="wp-block-paragraph"><code>[seb_booking_form]</code></p>' ) );
		$this->assertSame( "[seb_calendar events=\"12,15\" form=\"34\"]\n", SEB_Shortcodes::unwrap_code( "<p>\n<code> [seb_calendar events=\"12,15\" form=\"34\"] </code>\n</p>\n" ) );
		$this->assertSame( '<p>Book here: [seb_calendar]</p>', SEB_Shortcodes::unwrap_code( '<p>Book here: <code>[seb_calendar]</code></p>' ) );

		foreach ( array( '<p><code>[gallery]</code></p>', '<p><code>[seb_calendar] and more</code></p>', '<p>[seb_booking_form]</p>', '<pre><code>[seb_calendars]</code></pre>' ) as $content ) {
			$this->assertSame( $content, SEB_Shortcodes::unwrap_code( $content ) );
		}
	}

	/**
	 * In the content, the form is no longer inside `<code>`.
	 */
	public function test_content_filter() {
		$html = apply_filters( 'the_content', "<!-- wp:paragraph -->\n<p class=\"wp-block-paragraph\"><code>[seb_booking_form]</code></p>\n<!-- /wp:paragraph -->" );

		$this->assertStringNotContainsString( '<code', $html );
		$this->assertStringNotContainsString( '[seb_booking_form]', $html );
		$this->assertStringContainsString( 'id="seb-booking"', $html );
	}
}
