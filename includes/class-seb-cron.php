<?php
/**
 * Scheduled tasks (WP-Cron).
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs every hour: sends the "still pending" notices to the shop and the reminders to customers.
 */
final class SEB_Cron {

	/**
	 * Hook run every hour.
	 */
	const HOOK = 'seb_hourly';

	/**
	 * Hours after which a pending booking is notified again.
	 */
	const PENDING_HOURS = 24;

	/**
	 * Most notices sent in one run.
	 */
	const BATCH = 20;

	/**
	 * Most reminders sent in one run.
	 */
	const REMINDER_BATCH = 50;

	/**
	 * Transient that stops two runs at the same time.
	 */
	const LOCK = 'seb_cron_lock';

	/**
	 * Hooks the task and keeps it scheduled.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		// Also after an update, which does not run the activation hook.
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Schedules the hourly task if it is not scheduled yet.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'hourly', self::HOOK );
		}
	}

	/**
	 * Removes the task. Used when the plugin is deactivated.
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Runs the hourly task.
	 *
	 * @return void
	 */
	public static function run() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );

		try {
			self::send_pending_notices();
			self::send_reminders();
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Sends the "still pending" notice for each booking that needs one, if the setting is on.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return int Number of bookings notified.
	 */
	public static function send_pending_notices( ?DateTimeImmutable $now = null ): int {
		if ( ! SEB_Settings::get()['pending_notice'] ) {
			return 0;
		}

		$ids = self::pending_to_notify( $now );
		foreach ( $ids as $id ) {
			SEB_Mailer::send( $id, 'pending' );
		}

		return count( $ids );
	}

	/**
	 * Sends the reminder for each booking that needs one, if the setting is on.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return int Number of bookings reminded.
	 */
	public static function send_reminders( ?DateTimeImmutable $now = null ): int {
		if ( ! SEB_Settings::get()['reminder'] ) {
			return 0;
		}

		$ids = self::reminders_to_send( $now );
		foreach ( $ids as $id ) {
			SEB_Mailer::send( $id, 'reminder' );
		}

		return count( $ids );
	}

	/**
	 * Confirmed bookings for tomorrow that have not had the reminder yet (sent or failed), from the
	 * reminder hour on. Bookings confirmed after the reminder hour are left out, as the customer has
	 * just had the confirmation.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return int[] Booking IDs, at most REMINDER_BATCH, earliest session first.
	 */
	public static function reminders_to_send( ?DateTimeImmutable $now = null ): array {
		global $wpdb;

		$now       = ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->setTimezone( wp_timezone() );
		$send_from = $now->setTime( SEB_Settings::get()['reminder_hour'], 0 );
		if ( $now < $send_from ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables; the result changes every run.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT b.id FROM %i b
				WHERE b.status = %s AND b.event_date = %s AND b.approved_at < %s
				AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.booking_id = b.id AND l.mail_type = %s )
				ORDER BY b.start_time ASC, b.id ASC
				LIMIT %d',
				SEB_Install::table_name( 'bookings' ),
				'approved',
				$now->modify( '+1 day' )->format( 'Y-m-d' ),
				$send_from->format( 'Y-m-d H:i:s' ),
				SEB_Install::table_name( 'mail_log' ),
				'reminder',
				self::REMINDER_BATCH
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Bookings that have been pending for PENDING_HOURS, whose date has not passed and that have
	 * not had the notice yet (sent or failed), oldest first.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return int[] Booking IDs, at most BATCH.
	 */
	public static function pending_to_notify( ?DateTimeImmutable $now = null ): array {
		global $wpdb;

		$now = $now ?? new DateTimeImmutable( 'now', wp_timezone() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables; the result changes every run.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT b.id FROM %i b
				WHERE b.status = %s AND b.created_at <= %s AND b.event_date >= %s
				AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.booking_id = b.id AND l.mail_type = %s )
				ORDER BY b.created_at ASC, b.id ASC
				LIMIT %d',
				SEB_Install::table_name( 'bookings' ),
				'pending',
				$now->modify( '-' . self::PENDING_HOURS . ' hours' )->format( 'Y-m-d H:i:s' ),
				$now->format( 'Y-m-d' ),
				SEB_Install::table_name( 'mail_log' ),
				'pending',
				self::BATCH
			)
		);

		return array_map( 'intval', (array) $ids );
	}
}
