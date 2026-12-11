<?php
/**
 * Names of the data the plugin keeps in WordPress, in one place.
 *
 * Loaded by the plugin and by uninstall.php (when the plugin itself is not loaded), so it uses no
 * other class of the plugin.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every option and kind of temporary data of the plugin.
 *
 * A new option must be added to OPTIONS, and its class constant must refer to it, such as
 * `const OPTION = SEB_Data_Registry::OPTIONS['settings'];`. The tests fail for an option of the
 * plugin that is not listed here.
 */
final class SEB_Data_Registry {

	/**
	 * Options that are kept until the plugin is deleted with the setting "Delete all data" on.
	 * Key => option name.
	 */
	const OPTIONS = array(
		'settings'       => 'seb_settings',
		'mail_templates' => 'seb_mail_templates',
		'form_fields'    => 'seb_form_fields',
		'few_seats'      => 'seb_few_seats',
		'db_version'     => 'seb_db_version',
		'booking_window' => 'seb_booking_window',
	);

	/**
	 * Temporary data, always deleted when the plugin is deleted: transient names start with this.
	 */
	const TRANSIENT_PREFIX = 'seb_';

	/**
	 * Temporary data, always deleted: option name prefix of the recorded transient names
	 * (see SEB_Transients).
	 */
	const TRANSIENT_INDEX = 'seb_transient_key_';

	/**
	 * Temporary data, always deleted: the hourly task.
	 */
	const CRON_HOOK = 'seb_hourly';
}
