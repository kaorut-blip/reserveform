<?php
/**
 * Plugin Name:       Simple Event Booking
 * Description:       Event booking calendar with multiple start times, closures and staff approval.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simple-event-booking
 * Domain Path:       /languages
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

define( 'SEB_VERSION', '0.1.0' );
define( 'SEB_DB_VERSION', '1.3.0' );
define( 'SEB_PLUGIN_FILE', __FILE__ );
define( 'SEB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once SEB_PLUGIN_DIR . 'includes/class-seb-data-registry.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-install.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-event-type.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-schedule.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-rules.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-closures.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-holidays.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-form-fields.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-booking.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-transients.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-settings.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-mailer.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-booking-query.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-rest.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-cron.php';
require_once SEB_PLUGIN_DIR . 'public/class-seb-shortcodes.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-event-meta-box.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-event-list.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-schedule-meta-box.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-closures-page.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-holidays-page.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-form-fields-page.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-settings-page.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-page.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-export.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-calendar-page.php';

register_activation_hook( __FILE__, array( 'SEB_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SEB_Cron', 'unschedule' ) );

SEB_Install::init();
SEB_Event_Type::init();
SEB_Event_Meta_Box::init();
SEB_Event_List::init();
SEB_Rules::init();
SEB_Rest::init();
SEB_Mailer::init();
SEB_Cron::init();
SEB_Shortcodes::init();
SEB_Schedule_Meta_Box::init();
SEB_Closures_Page::init();
SEB_Holidays_Page::init();
SEB_Form_Fields_Page::init();
SEB_Settings_Page::init();
SEB_Bookings_Page::init();
SEB_Bookings_Export::init();
SEB_Calendar_Page::init();

add_action( 'init', 'seb_load_textdomain', 1 );
add_action( 'change_locale', 'seb_reload_textdomain' );
add_action( 'init', array( 'SEB_Install', 'maybe_upgrade' ), 5 );

/**
 * Loads the plugin translations.
 *
 * @return void
 */
function seb_load_textdomain() {
	load_plugin_textdomain( 'simple-event-booking', false, dirname( plugin_basename( SEB_PLUGIN_FILE ) ) . '/languages' );
}

/**
 * Loads the plugin translations again after switch_to_locale(), such as when an email is
 * written in the site language from an admin screen in another language.
 *
 * @param string $locale New locale.
 * @return void
 */
function seb_reload_textdomain( $locale ) {
	$file = 'simple-event-booking-' . $locale . '.mo';

	unload_textdomain( 'simple-event-booking', true );
	if ( ! load_textdomain( 'simple-event-booking', WP_LANG_DIR . '/plugins/' . $file, $locale ) ) {
		load_textdomain( 'simple-event-booking', SEB_PLUGIN_DIR . 'languages/' . $file, $locale );
	}
}
