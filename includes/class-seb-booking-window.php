<?php
/**
 * Booking window: bookings are taken only from today up to N months ahead.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves the booking window of all events and of each event.
 *
 * A window of 0 months means no limit. An event without its own window uses the window
 * of all events.
 */
final class SEB_Booking_Window {

	/**
	 * Option with the window of all events, in months (0 = no limit).
	 */
	const OPTION = SEB_Data_Registry::OPTIONS['booking_window'];

	/**
	 * Post meta with the window of one event, in months (0 = no limit). Missing: the window of all events.
	 */
	const META = '_seb_booking_months';

	/**
	 * Longest window, in months. The booking calendar shows 12 months ahead.
	 */
	const MAX_MONTHS = 12;

	/**
	 * Window of all events, in months (0 = no limit).
	 *
	 * @return int
	 */
	public static function get_global(): int {
		return self::clamp( get_option( self::OPTION, 0 ) );
	}

	/**
	 * Window set for one event, or null if it uses the window of all events.
	 *
	 * @param int $event_id Event post ID.
	 * @return int|null
	 */
	public static function get_event( int $event_id ): ?int {
		if ( ! metadata_exists( 'post', $event_id, self::META ) ) {
			return null;
		}

		return self::clamp( get_post_meta( $event_id, self::META, true ) );
	}

	/**
	 * Window that applies to an event, in months (0 = no limit).
	 *
	 * @param int $event_id Event post ID.
	 * @return int
	 */
	public static function months_for( int $event_id ): int {
		return self::get_event( $event_id ) ?? self::get_global();
	}

	/**
	 * Saves a window.
	 *
	 * @param int|null $event_id Event, or null for all events.
	 * @param int|null $months   Months (0 = no limit), or null for an event to use the window of all events.
	 * @return void
	 */
	public static function save( ?int $event_id, ?int $months ) {
		if ( null === $event_id ) {
			update_option( self::OPTION, self::clamp( $months ?? 0 ), false );
			return;
		}

		if ( null === $months ) {
			delete_post_meta( $event_id, self::META );
			return;
		}

		update_post_meta( $event_id, self::META, self::clamp( $months ) );
	}

	/**
	 * Last date that can be booked with a window of N months: the same day N months after today,
	 * or the last day of that month if it has no such day.
	 *
	 * Example: 2026-11-30 and 3 months → 2027-02-28.
	 *
	 * @param int               $months Months (0 = no limit).
	 * @param DateTimeImmutable $now    Current time (site time zone).
	 * @return string|null Date, Y-m-d, or null for no limit.
	 */
	public static function last_date( int $months, DateTimeImmutable $now ): ?string {
		$months = self::clamp( $months );
		if ( 0 === $months ) {
			return null;
		}

		$today = $now->setTimezone( wp_timezone() );
		$first = $today->modify( 'first day of this month' )->modify( sprintf( '+%d months', $months ) );
		$day   = min( (int) $today->format( 'j' ), (int) $first->format( 't' ) );

		return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day )->format( 'Y-m-d' );
	}

	/**
	 * Last date that can be booked for an event.
	 *
	 * @param int               $event_id Event post ID.
	 * @param DateTimeImmutable $now      Current time.
	 * @return string|null Date, Y-m-d, or null for no limit.
	 */
	public static function last_date_for( int $event_id, DateTimeImmutable $now ): ?string {
		return self::last_date( self::months_for( $event_id ), $now );
	}

	/**
	 * Parses months typed in a form: an integer from 1 to MAX_MONTHS, otherwise null.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	public static function parse_months( $value ): ?int {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );
		if ( ! ctype_digit( $value ) ) {
			return null;
		}

		$months = (int) $value;

		return $months >= 1 && $months <= self::MAX_MONTHS ? $months : null;
	}

	/**
	 * A stored value as months from 0 to MAX_MONTHS.
	 *
	 * @param mixed $value Stored value.
	 * @return int
	 */
	private static function clamp( $value ): int {
		$months = is_numeric( $value ) ? (int) $value : 0;

		return max( 0, min( self::MAX_MONTHS, $months ) );
	}
}
