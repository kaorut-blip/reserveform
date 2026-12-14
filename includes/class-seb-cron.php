<?php
/**
 * Scheduled tasks (WP-Cron).
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs every hour: sends the "still pending" notices to the shop and the reminders to customers, and
 * anonymizes bookings past the retention period.
 */
final class SEB_Cron {

	/**
	 * Hook run every hour.
	 */
	const HOOK = SEB_Data_Registry::CRON_HOOK;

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
	 * Name of the database lock that stops two runs at the same time, even in different processes.
	 * Locks are shared by every site on the database server, so it includes this site's table name.
	 *
	 * @return string
	 */
	public static function lock_name(): string {
		return 'seb_cron_' . md5( DB_NAME . SEB_Install::table_name( 'bookings' ) );
	}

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
	 * Runs the hourly task, unless another run holds the lock.
	 *
	 * The lock is taken before the bookings are looked up and kept until the emails are logged.
	 * MySQL releases it when the connection ends, so it is not left behind if PHP stops.
	 *
	 * @param DateTimeImmutable|mixed $now Current time (for tests). WP-Cron passes nothing usable.
	 * @return void
	 */
	public static function run( $now = null ) {
		global $wpdb;

		$now = $now instanceof DateTimeImmutable ? $now : null;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
		if ( 1 !== (int) $locked ) {
			return;
		}

		try {
			self::send_pending_notices( $now );
			self::send_reminders( $now );
			SEB_Privacy::anonymize_expired( $now );
			SEB_Transients::forget_expired();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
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

		$sent = 0;
		foreach ( self::pending_to_notify( $now ) as $id ) {
			// Checked again just before sending, in case the booking changed in the meantime.
			if ( array( $id ) === self::pending_to_notify( $now, $id ) ) {
				SEB_Mailer::send( $id, 'pending' );
				++$sent;
			}
		}

		return $sent;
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

		$sent = 0;
		foreach ( self::reminders_to_send( $now ) as $id ) {
			// Checked again just before sending, in case the booking changed in the meantime.
			if ( array( $id ) === self::reminders_to_send( $now, $id ) ) {
				SEB_Mailer::send( $id, 'reminder' );
				++$sent;
			}
		}

		return $sent;
	}

	/**
	 * Confirmed bookings for tomorrow that have not had the reminder yet (sent or failed), from the
	 * reminder hour on. Bookings confirmed or moved to another date or time after the reminder hour are
	 * left out, as the customer has just been told. A reminder sent before the booking was moved does
	 * not count.
	 *
	 * @param DateTimeImmutable|null $now  Current time (for tests).
	 * @param int                    $only Booking ID to check alone, or 0 for all.
	 * @return int[] Booking IDs, at most REMINDER_BATCH, earliest session first.
	 */
	public static function reminders_to_send( ?DateTimeImmutable $now = null, int $only = 0 ): array {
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
				AND ( b.rescheduled_at IS NULL OR b.rescheduled_at < %s )
				AND ( %d = 0 OR b.id = %d )
				AND NOT EXISTS (
					SELECT 1 FROM %i l WHERE l.booking_id = b.id AND l.mail_type = %s
					AND ( b.rescheduled_at IS NULL OR l.sent_at >= b.rescheduled_at )
				)
				ORDER BY b.start_time ASC, b.id ASC
				LIMIT %d',
				SEB_Install::table_name( 'bookings' ),
				'approved',
				$now->modify( '+1 day' )->format( 'Y-m-d' ),
				$send_from->format( 'Y-m-d H:i:s' ),
				$send_from->format( 'Y-m-d H:i:s' ),
				$only,
				$only,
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
	 * @param DateTimeImmutable|null $now  Current time (for tests).
	 * @param int                    $only Booking ID to check alone, or 0 for all.
	 * @return int[] Booking IDs, at most BATCH.
	 */
	public static function pending_to_notify( ?DateTimeImmutable $now = null, int $only = 0 ): array {
		global $wpdb;

		$now = $now ?? new DateTimeImmutable( 'now', wp_timezone() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables; the result changes every run.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT b.id FROM %i b
				WHERE b.status = %s AND b.created_at <= %s AND b.event_date >= %s
				AND ( %d = 0 OR b.id = %d )
				AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.booking_id = b.id AND l.mail_type = %s )
				ORDER BY b.created_at ASC, b.id ASC
				LIMIT %d',
				SEB_Install::table_name( 'bookings' ),
				'pending',
				$now->modify( '-' . self::PENDING_HOURS . ' hours' )->format( 'Y-m-d H:i:s' ),
				$now->format( 'Y-m-d' ),
				$only,
				$only,
				SEB_Install::table_name( 'mail_log' ),
				'pending',
				self::BATCH
			)
		);

		return array_map( 'intval', (array) $ids );
	}
}
