<?php
/**
 * Loading the plugin translations.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the translations. A class instead of global functions, so that no function name of the
 * plugin can clash with another plugin.
 */
final class SEB_I18n {

	/**
	 * Hooks the loading.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'load' ), 1 );
		add_action( 'change_locale', array( __CLASS__, 'reload' ) );
	}

	/**
	 * Loads the plugin translations.
	 *
	 * @return void
	 */
	public static function load() {
		load_plugin_textdomain( 'simple-event-booking', false, dirname( plugin_basename( SEB_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Loads the plugin translations again after switch_to_locale(), such as when an email is
	 * written in the site language from an admin screen in another language.
	 *
	 * @param string $locale New locale.
	 * @return void
	 */
	public static function reload( $locale ) {
		$file = 'simple-event-booking-' . $locale . '.mo';

		unload_textdomain( 'simple-event-booking', true );
		if ( ! load_textdomain( 'simple-event-booking', WP_LANG_DIR . '/plugins/' . $file, $locale ) ) {
			load_textdomain( 'simple-event-booking', SEB_PLUGIN_DIR . 'languages/' . $file, $locale );
		}
	}
}
