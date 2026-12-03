<?php
/**
 * Tests for the Japanese translation.
 *
 * @package Simple_Event_Booking
 */

/**
 * Loads languages/simple-event-booking-ja.mo and checks a few strings.
 */
class SEB_I18n_Test extends WP_UnitTestCase {

	/**
	 * Loads the Japanese translation.
	 */
	public function set_up() {
		parent::set_up();
		$this->assertTrue( load_textdomain( 'simple-event-booking', SEB_PLUGIN_DIR . 'languages/simple-event-booking-ja.mo' ) );
	}

	/**
	 * Removes the translation again.
	 */
	public function tear_down() {
		unload_textdomain( 'simple-event-booking' );
		parent::tear_down();
	}

	/**
	 * Menu and screen strings are translated.
	 */
	public function test_strings_are_translated() {
		$this->assertSame( '休日設定', __( 'Closures', 'simple-event-booking' ) );
		$this->assertSame( '祝日', __( 'Holidays', 'simple-event-booking' ) );
		$this->assertSame( '予約イベント', _x( 'Booking Events', 'admin menu', 'simple-event-booking' ) );
	}

	/**
	 * Plural strings use the single Japanese form, and placeholders still work.
	 */
	public function test_plural_strings() {
		foreach ( array( 1, 3 ) as $count ) {
			/* translators: %d: number of days. */
			$format = _n( 'Closed %d day.', 'Closed %d days.', $count, 'simple-event-booking' );

			$this->assertSame( $count . '日を休日にしました。', sprintf( $format, $count ) );
		}
	}

	/**
	 * The month heading format is translated to a Japanese date format.
	 */
	public function test_month_format() {
		$this->assertSame( 'Y年n月', _x( 'F Y', 'closures calendar month', 'simple-event-booking' ) );
	}

	/**
	 * Email placeholders have Japanese names, and the Japanese templates use them.
	 */
	public function test_mail_placeholders() {
		$this->assertSame( '{店舗電話番号}', SEB_Mailer::tag( 'shop_phone' ) );
		$this->assertSame( '山田 様 / 山田', SEB_Mailer::merge( '{氏名} 様 / {name}', array( 'name' => '山田' ) ) );

		$templates = SEB_Mailer::default_templates();
		$this->assertStringContainsString( '{店舗電話番号}', $templates['approved']['body'] );
		$this->assertSame( array(), SEB_Mailer::sanitize_templates( $templates )['errors'] );
		foreach ( $templates as $template ) {
			$this->assertDoesNotMatchRegularExpression( '/\{[a-z_]+\}/', $template['subject'] . $template['body'], 'Japanese templates use Japanese placeholders.' );
		}
	}

	/**
	 * The staff role is stored in English and shown in Japanese on the users screen.
	 */
	public function test_staff_role_name() {
		$role_names = wp_roles()->get_names();

		$this->assertSame( SEB_Install::STAFF_ROLE_NAME, $role_names[ SEB_Install::STAFF_ROLE ] );
		$this->assertSame( '予約スタッフ', translate_user_role( $role_names[ SEB_Install::STAFF_ROLE ] ) );
	}

	/**
	 * Other role names are left to WordPress.
	 */
	public function test_other_role_names_are_not_changed() {
		$this->assertSame( 'Editor', translate_user_role( 'Editor' ) );
	}
}
