<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Deletes the data only if the setting asks for it (see includes/class-seb-uninstall.php).
 *
 * @package Simple_Event_Booking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-seb-data-registry.php';
require_once __DIR__ . '/includes/class-seb-uninstall.php';

SEB_Uninstall::run();
