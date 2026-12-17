<?php
/**
 * Plugin Name:       Simple Event Booking
 * Description:       Event booking calendar with multiple start times, closures and staff approval.
 * Version:           0.1.5
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simple-event-booking
 * Domain Path:       /languages
 * Update URI:        false
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

// If another plugin (or a second copy of this one) already uses this plugin's class or constant
// names, loading would stop the site with a fatal error. Stop here instead and say why.
$seb_conflicts = ( require __DIR__ . '/includes/seb-find-conflicts.php' )( __DIR__ );
if ( array() !== $seb_conflicts ) {
	$seb_conflict_message = static function () use ( $seb_conflicts ): string {
		load_plugin_textdomain( 'simple-event-booking', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

		return sprintf(
			/* translators: %s: names such as "SEB_Settings, SEB_VERSION". */
			__( 'Simple Event Booking is not running, because another plugin already uses these names: %s. Deactivate one of the two plugins.', 'simple-event-booking' ),
			implode( ', ', $seb_conflicts )
		);
	};

	$seb_conflict_notice = static function () use ( $seb_conflict_message ) {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $seb_conflict_message() ) . '</p></div>';
		}
	};
	// Activating fails with the message, so the plugin is not marked active.
	register_activation_hook( __FILE__, static fn() => wp_die( esc_html( $seb_conflict_message() ), '', array( 'back_link' => true ) ) );
	add_action( 'admin_notices', $seb_conflict_notice );
	add_action( 'network_admin_notices', $seb_conflict_notice );
	return;
}

define( 'SEB_VERSION', '0.1.5' );
define( 'SEB_DB_VERSION', '1.7.0' );
define( 'SEB_PLUGIN_FILE', __FILE__ );
define( 'SEB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once SEB_PLUGIN_DIR . 'includes/class-seb-data-registry.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-i18n.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-install.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-db.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-event-type.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-schedule.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-rules.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-closures.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-booking-window.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-holidays.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-form-fields.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-booking.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-transients.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-settings.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-mailer.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-booking-query.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-ahb-source.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-importer.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-rest.php';
require_once SEB_PLUGIN_DIR . 'includes/class-seb-privacy.php';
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
require_once SEB_PLUGIN_DIR . 'admin/class-seb-manual-booking.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-booking-edit.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-export.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-calendar-page.php';
require_once SEB_PLUGIN_DIR . 'admin/class-seb-import-page.php';

register_activation_hook( __FILE__, array( 'SEB_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SEB_Cron', 'unschedule' ) );

SEB_I18n::init();
SEB_Install::init();
SEB_Event_Type::init();
SEB_Event_Meta_Box::init();
SEB_Event_List::init();
SEB_Rules::init();
SEB_Rest::init();
SEB_Mailer::init();
SEB_Cron::init();
SEB_Privacy::init();
SEB_Shortcodes::init();
SEB_Schedule_Meta_Box::init();
SEB_Closures_Page::init();
SEB_Holidays_Page::init();
SEB_Form_Fields_Page::init();
SEB_Settings_Page::init();
SEB_Bookings_Page::init();
SEB_Bookings_Export::init();
SEB_Calendar_Page::init();
SEB_Import_Page::init();

add_action( 'init', array( 'SEB_Install', 'maybe_upgrade' ), 5 );
