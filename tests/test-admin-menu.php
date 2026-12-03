<?php
/**
 * Tests for the admin menu.
 *
 * @package Simple_Event_Booking
 */

/**
 * The settings screens share the "Booking Events" menu and are for administrators only.
 */
class SEB_Admin_Menu_Test extends WP_UnitTestCase {

	/**
	 * Loads the menu functions and starts with an empty menu.
	 */
	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->reset_menu();
	}

	/**
	 * Clears the menu again.
	 */
	public function tear_down() {
		$this->reset_menu();
		parent::tear_down();
	}

	/**
	 * Administrators see the settings screens under "Booking Events".
	 */
	public function test_administrator_menu() {
		$this->assertSame( array( 'seb-closures', 'seb-holidays', 'seb-form-fields', 'seb-settings' ), $this->get_submenu_slugs( 'administrator' ) );
		$this->assertSame( array(), $GLOBALS['menu'], 'No separate top-level menu is added.' );
	}

	/**
	 * Booking staff see none of them.
	 */
	public function test_staff_menu() {
		$this->assertSame( array(), $this->get_submenu_slugs( SEB_Install::STAFF_ROLE ) );
		$this->assertSame( array(), $GLOBALS['menu'] );
	}

	/**
	 * Adds the menu as a user with the given role.
	 *
	 * @param string $role Role name.
	 * @return string[] Slugs under the "Booking Events" menu.
	 */
	private function get_submenu_slugs( string $role ): array {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		SEB_Closures_Page::add_menu();
		SEB_Holidays_Page::add_menu();
		SEB_Form_Fields_Page::add_menu();
		SEB_Settings_Page::add_menu();

		return array_column( $GLOBALS['submenu'][ SEB_Event_Type::MENU_SLUG ] ?? array(), 2 );
	}

	/**
	 * Empties the menu globals.
	 */
	private function reset_menu() {
		$GLOBALS['menu']    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test menu.
		$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test menu.
	}
}
