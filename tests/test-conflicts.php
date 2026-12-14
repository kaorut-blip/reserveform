<?php
/**
 * Tests for the check of names used by other plugins.
 *
 * @package Simple_Event_Booking
 */

/**
 * The check in includes/seb-find-conflicts.php and the stop in simple-event-booking.php.
 */
class SEB_Conflicts_Test extends WP_UnitTestCase {

	/**
	 * The plugin's constants, sorted.
	 */
	const CONSTANTS = array( 'SEB_DB_VERSION', 'SEB_PLUGIN_DIR', 'SEB_PLUGIN_FILE', 'SEB_VERSION' );

	/**
	 * Temporary plugin folder of a test.
	 *
	 * @var string
	 */
	private $dir = '';

	/**
	 * Removes the temporary folder.
	 */
	public function tear_down() {
		if ( '' !== $this->dir ) {
			foreach ( array( 'includes', 'admin', 'public' ) as $folder ) {
				foreach ( (array) glob( $this->dir . '/' . $folder . '/*.php' ) as $file ) {
					wp_delete_file( $file );
				}
				rmdir( $this->dir . '/' . $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test folder.
			}
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test folder.
		}
		parent::tear_down();
	}

	/**
	 * The check, as the plugin file uses it.
	 *
	 * @param string $dir Plugin folder.
	 * @return string[]
	 */
	private function find( string $dir ): array {
		$find = require SEB_PLUGIN_DIR . 'includes/seb-find-conflicts.php';

		return $find( $dir );
	}

	/**
	 * In the tests the plugin is loaded, so the class of every class-seb-*.php file is found: the
	 * class names follow the file names.
	 */
	public function test_finds_every_class_of_the_plugin() {
		// Loaded only when needed by the plugin.
		require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-list-table.php';
		require_once SEB_PLUGIN_DIR . 'includes/class-seb-uninstall.php';

		$files = array_merge( glob( SEB_PLUGIN_DIR . 'includes/class-seb-*.php' ), glob( SEB_PLUGIN_DIR . 'admin/class-seb-*.php' ), glob( SEB_PLUGIN_DIR . 'public/class-seb-*.php' ) );
		$found = $this->find( SEB_PLUGIN_DIR );

		$this->assertCount( count( $files ) + count( self::CONSTANTS ), $found, implode( ', ', $found ) );
		foreach ( array( 'SEB_Booking_Query', 'SEB_Bookings_List_Table', 'SEB_I18n', 'SEB_Data_Registry', 'SEB_Shortcodes', 'SEB_VERSION' ) as $name ) {
			$this->assertContains( $name, $found );
		}
	}

	/**
	 * Names that no plugin uses are not reported.
	 */
	public function test_free_names_are_not_reported() {
		$this->dir = get_temp_dir() . 'seb-conflicts-' . wp_generate_password( 8, false );
		foreach ( array( 'includes', 'admin', 'public' ) as $folder ) {
			wp_mkdir_p( $this->dir . '/' . $folder );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test files.
		file_put_contents( $this->dir . '/includes/class-seb-settings.php', '' );
		file_put_contents( $this->dir . '/public/class-seb-not-a-real-class.php', '' );
		file_put_contents( $this->dir . '/admin/other-file.php', '' );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->assertSame( array( 'SEB_DB_VERSION', 'SEB_PLUGIN_DIR', 'SEB_PLUGIN_FILE', 'SEB_Settings', 'SEB_VERSION' ), $this->find( $this->dir . '/' ) );
	}

	/**
	 * Loading a second copy while the names are in use stops without a fatal error, shows the names
	 * on the admin screens and refuses to be activated.
	 */
	public function test_second_copy_stops_with_a_notice() {
		$hook = 'activate_' . plugin_basename( SEB_PLUGIN_FILE );
		// The real activation would create the tables again.
		remove_all_actions( $hook );

		include SEB_PLUGIN_DIR . 'simple-event-booking.php';

		// On multisite only network (super) administrators can activate plugins by default.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		ob_start();
		do_action( 'admin_notices' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'another plugin already uses these names', $html );
		$this->assertStringContainsString( 'SEB_Settings', $html );
		$this->assertStringContainsString( 'SEB_VERSION', $html );

		if ( is_multisite() ) {
			ob_start();
			do_action( 'network_admin_notices' );
			$this->assertStringContainsString( 'another plugin already uses these names', (string) ob_get_clean(), 'Also in the network admin.' );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			ob_start();
			do_action( 'admin_notices' );
			$this->assertStringNotContainsString( 'another plugin already uses these names', (string) ob_get_clean(), 'A site administrator cannot activate plugins on multisite by default.' );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		do_action( 'admin_notices' );
		$this->assertStringNotContainsString( 'another plugin already uses these names', (string) ob_get_clean(), 'Only for users who can change plugins.' );

		try {
			do_action( $hook );
			$this->fail( 'Activation must stop.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'SEB_Settings', $e->getMessage() );
		}
	}
}
