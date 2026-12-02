<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite and this plugin.
 *
 * Install the test suite first with bin/install-wp-tests.sh.
 *
 * @package Simple_Event_Booking
 */

$seb_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $seb_tests_dir ) {
	$seb_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $seb_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find {$seb_tests_dir}/includes/functions.php. Run bin/install-wp-tests.sh first." . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Name required by the WP test suite.

require_once $seb_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/simple-event-booking.php';
	}
);

require $seb_tests_dir . '/includes/bootstrap.php';
