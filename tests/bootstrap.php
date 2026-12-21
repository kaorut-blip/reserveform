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

/**
 * Adds a booking like staff do on the screen: when a warning is shown and $confirmed is true, the
 * warning that was shown is confirmed (its key is sent back).
 *
 * @param array<string, mixed>   $input     Input.
 * @param int                    $user_id   Staff member.
 * @param bool                   $confirmed Whether a warning is confirmed.
 * @param DateTimeImmutable|null $now       Current time.
 * @return array<string, mixed>|WP_Error
 */
function seb_test_create_manual( array $input, int $user_id, bool $confirmed = false, ?DateTimeImmutable $now = null ) {
	return seb_test_confirm( static fn( string $key ) => SEB_Booking::create_manual( $input, $user_id, $key, $now ), $confirmed );
}

/**
 * Changes a booking like staff do on the screen (see seb_test_create_manual()).
 *
 * @param int                    $id        Booking ID.
 * @param array<string, mixed>   $input     Input.
 * @param string                 $version   Version of the booking.
 * @param int                    $user_id   Staff member.
 * @param bool                   $confirmed Whether a warning is confirmed.
 * @param DateTimeImmutable|null $now       Current time.
 * @return array<string, mixed>|WP_Error
 */
function seb_test_update( int $id, array $input, string $version, int $user_id, bool $confirmed = false, ?DateTimeImmutable $now = null ) {
	return seb_test_confirm( static fn( string $key ) => SEB_Booking::update( $id, $input, $version, $user_id, $key, $now ), $confirmed );
}

/**
 * Saves without a confirmation; after a warning, saves again with the key of that warning.
 *
 * @param callable $save      Takes the key of the confirmed warning.
 * @param bool     $confirmed Whether a warning is confirmed.
 * @return mixed
 */
function seb_test_confirm( callable $save, bool $confirmed ) {
	$result = $save( '' );
	if ( $confirmed && is_wp_error( $result ) && 'seb_warning' === $result->get_error_code() ) {
		$result = $save( (string) ( $result->get_error_data()['confirm'] ?? '' ) );
	}

	return $result;
}
