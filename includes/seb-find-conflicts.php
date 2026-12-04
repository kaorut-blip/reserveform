<?php
/**
 * Checks, before the plugin is loaded, whether another plugin already uses its names.
 *
 * Returns a function instead of declaring one, so that this file adds no global name that could
 * itself be in use: `$conflicts = ( require 'seb-find-conflicts.php' )( $plugin_dir );`
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Names already in use: classes of the plugin's class-seb-*.php files (SEB_ followed by the rest of
 * the file name, such as SEB_Booking_Query), and the plugin's constants.
 *
 * @param string $plugin_dir Plugin directory, with or without a trailing slash.
 * @return string[] Names in use, sorted.
 */
return static function ( string $plugin_dir ): array {
	$used = array();

	foreach ( array( 'includes', 'admin', 'public' ) as $folder ) {
		$files = glob( rtrim( $plugin_dir, '/\\' ) . '/' . $folder . '/class-seb-*.php' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$words = explode( '-', substr( basename( $file, '.php' ), strlen( 'class-seb-' ) ) );
			$class = 'SEB_' . implode( '_', array_map( 'ucfirst', $words ) );
			// Without autoloading: another plugin's autoloader must not be started by this check.
			if ( class_exists( $class, false ) ) {
				$used[] = $class;
			}
		}
	}

	foreach ( array( 'SEB_VERSION', 'SEB_DB_VERSION', 'SEB_PLUGIN_FILE', 'SEB_PLUGIN_DIR' ) as $constant ) {
		if ( defined( $constant ) ) {
			$used[] = $constant;
		}
	}

	sort( $used );

	return array_values( array_unique( $used ) );
};
