<?php
/**
 * Personal data of bookings: anonymizing bookings after the retention period.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Removes the personal data of a booking and of its mail log, keeping what the counts need: the
 * booking number, the event, the session, the people, the status and the dates.
 *
 * Anonymizing cannot be undone. A booking is marked (`anonymized_at`) before its mail log is cleared,
 * and a marked booking whose log still has personal data is taken again, so a run that stops halfway
 * is finished by the next one.
 */
final class SEB_Privacy {

	/**
	 * Most bookings anonymized in one run of the hourly task.
	 */
	const BATCH = 50;

	/**
	 * Longest retention period, in months.
	 */
	const MAX_MONTHS = 120;

	/**
	 * Booking columns that are emptied.
	 */
	const EMPTIED = array( 'name', 'name_kana', 'email', 'phone', 'note', 'token' );

	/**
	 * Whether the personal data of a booking has been removed.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return bool
	 */
	public static function is_anonymized( array $booking ): bool {
		return ! empty( $booking['anonymized_at'] );
	}

	/**
	 * Bookings held before this date are past the retention period: the site's today minus the
	 * retention period. A day that the month does not have becomes its last day.
	 *
	 * @param int                    $months Retention period in months.
	 * @param DateTimeImmutable|null $now    Current time (for tests).
	 * @return string Date as Y-m-d.
	 */
	public static function cutoff( int $months, ?DateTimeImmutable $now = null ): string {
		$today = ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->setTimezone( wp_timezone() );
		$month = (int) $today->format( 'Y' ) * 12 + (int) $today->format( 'n' ) - 1 - $months;
		$first = $today->setDate( intdiv( $month, 12 ), $month % 12 + 1, 1 );

		return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), min( (int) $today->format( 'j' ), (int) $first->format( 't' ) ) )->format( 'Y-m-d' );
	}

	/**
	 * Bookings to anonymize: held before the cutoff, and not anonymized yet or with personal data
	 * left in their mail log.
	 *
	 * @param string $cutoff Date as Y-m-d (see cutoff()).
	 * @param int    $limit  Most IDs to return; 0 to count them instead.
	 * @return int[]|int Booking IDs, oldest session first, or their number.
	 */
	public static function expired( string $cutoff, int $limit ) {
		global $wpdb;

		$where = $wpdb->prepare(
			'FROM %i b WHERE b.event_date < %s AND (
				b.anonymized_at IS NULL OR EXISTS (
					SELECT 1 FROM %i l WHERE l.booking_id = b.id
					AND ( l.recipient <> %s OR l.message IS NOT NULL OR l.error_message IS NOT NULL )
				)
			)',
			SEB_Install::table_name( 'bookings' ),
			$cutoff,
			SEB_Install::table_name( 'mail_log' ),
			''
		);

		if ( 0 === $limit ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; prepared above.
			return (int) $wpdb->get_var( "SELECT COUNT(*) {$where}" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; prepared above.
		$ids = $wpdb->get_col( "SELECT b.id {$where} " . $wpdb->prepare( 'ORDER BY b.event_date ASC, b.id ASC LIMIT %d', $limit ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Anonymizes the bookings past the retention period, if the setting is on. Run by the hourly task,
	 * which holds its lock.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return int Number of bookings anonymized.
	 */
	public static function anonymize_expired( ?DateTimeImmutable $now = null ): int {
		$settings = SEB_Settings::get();
		if ( ! $settings['retention_enabled'] ) {
			return 0;
		}

		$done = 0;
		foreach ( self::expired( self::cutoff( $settings['retention_months'], $now ), self::BATCH ) as $id ) {
			if ( self::anonymize( $id, $now ) ) {
				++$done;
			}
		}

		return $done;
	}

	/**
	 * Removes the personal data of a booking and of its mail log. Running it again does no harm.
	 *
	 * @param int                    $id  Booking ID.
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return bool False if there is no such booking or a write failed.
	 */
	public static function anonymize( int $id, ?DateTimeImmutable $now = null ): bool {
		global $wpdb;

		$now      = ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->setTimezone( wp_timezone() );
		$bookings = SEB_Install::table_name( 'bookings' );
		$values   = array_fill_keys( self::EMPTIED, '' );

		// Marked first: from now on no email is sent, so nothing new is written to the mail log.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET name = %s, name_kana = %s, email = %s, phone = %s, note = %s, token = %s, extra_fields = %s,
				anonymized_at = COALESCE( anonymized_at, %s ) WHERE id = %d',
				$bookings,
				$values['name'],
				$values['name_kana'],
				$values['email'],
				$values['phone'],
				$values['note'],
				$values['token'],
				'{}',
				$now->format( 'Y-m-d H:i:s' ),
				$id
			)
		);
		if ( false === $updated ) {
			return false;
		}
		if ( 0 === $updated && null === SEB_Booking::get( $id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$cleared = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET recipient = %s, message = NULL, error_message = NULL WHERE booking_id = %d',
				SEB_Install::table_name( 'mail_log' ),
				'',
				$id
			)
		);

		return false !== $cleared;
	}
}
