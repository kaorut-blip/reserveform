<?php
/**
 * Database queries that contain personal data.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps personal data out of the error log when a query fails.
 */
final class SEB_DB {

	/**
	 * Runs a query whose values are personal data, such as a name or an email address.
	 *
	 * WordPress writes a failed query to the error log (and shows it, if the site shows database errors),
	 * together with all its values. That is turned off only while the query runs. Instead, one line without
	 * personal data is logged: the task, the MySQL error number and the booking ID. The message of MySQL is
	 * left out too, because it can quote a value.
	 *
	 * @param callable $query      Runs one query with $wpdb and returns its result.
	 * @param string   $task       Fixed name of the task for the log. Never put input here.
	 * @param int      $booking_id Booking ID for the log, or 0 if there is none.
	 * @return mixed What $query returned.
	 */
	public static function run_private( callable $query, string $task, int $booking_id = 0 ) {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );
		try {
			$result = $query();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		if ( '' !== (string) $wpdb->last_error && ! $suppressed ) {
			// 0 if WordPress refused the values before sending the query (such as a text that is too long).
			$number = $wpdb->dbh instanceof mysqli ? $wpdb->dbh->errno : 0;
			$about  = $booking_id > 0 ? "{$task}, booking {$booking_id}" : $task;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Replaces the line of WordPress, which has personal data.
			error_log( "Simple Event Booking: database error {$number} ({$about}). The query is left out because it contains personal data." );
		}

		return $result;
	}
}
