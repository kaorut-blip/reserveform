<?php
/**
 * Closures (days with no bookings): add, remove, toggle and bulk operations.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes rows of seb_closures.
 *
 * A closure with `event_id` NULL applies to all events. There is at most one
 * closure per date and target; this class never creates duplicates.
 */
final class SEB_Closures {

	/**
	 * Longest date range for bulk operations, in days.
	 */
	const MAX_RANGE_DAYS = 366;

	/**
	 * Closures between two dates (inclusive), ordered by date.
	 *
	 * @param string $from First date, Y-m-d.
	 * @param string $to   Last date, Y-m-d.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_closures( string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; shown right after editing, so no cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE closure_date BETWEEN %s AND %s ORDER BY closure_date ASC, id ASC',
				SEB_Install::table_name( 'closures' ),
				$from,
				$to
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Public holiday names between two dates.
	 *
	 * @param string $from First date, Y-m-d.
	 * @param string $to   Last date, Y-m-d.
	 * @return array<string, string> Names keyed by date.
	 */
	public static function get_holiday_names( string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT holiday_date, name FROM %i WHERE holiday_date BETWEEN %s AND %s',
				SEB_Install::table_name( 'holidays' ),
				$from,
				$to
			),
			ARRAY_A
		);

		return array_column( (array) $rows, 'name', 'holiday_date' );
	}

	/**
	 * Whether a date is closed for exactly this target.
	 *
	 * @param string   $date     Date, Y-m-d.
	 * @param int|null $event_id Event, or null for the all-events closure.
	 * @return bool
	 */
	public static function exists( string $date, ?int $event_id ): bool {
		global $wpdb;

		$table = SEB_Install::table_name( 'closures' );

		if ( null === $event_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE closure_date = %s AND event_id IS NULL LIMIT 1', $table, $date ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE closure_date = %s AND event_id = %d LIMIT 1', $table, $date, $event_id ) );
		}

		return null !== $found;
	}

	/**
	 * Closes a date for a target. Does nothing if it is already closed.
	 *
	 * @param string   $date     Date, Y-m-d.
	 * @param int|null $event_id Event, or null for all events.
	 * @param string   $reason   Optional reason.
	 * @return bool True if a closure was added.
	 */
	public static function add( string $date, ?int $event_id, string $reason = '' ): bool {
		global $wpdb;

		if ( self::exists( $date, $event_id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		return (bool) $wpdb->insert(
			SEB_Install::table_name( 'closures' ),
			array(
				'closure_date' => $date,
				'event_id'     => $event_id,
				'reason'       => sanitize_text_field( $reason ),
			)
		);
	}

	/**
	 * Opens a date for a target (removes its closure).
	 *
	 * @param string   $date     Date, Y-m-d.
	 * @param int|null $event_id Event, or null for all events.
	 * @return bool True if a closure was removed.
	 */
	public static function remove( string $date, ?int $event_id ): bool {
		global $wpdb;

		$table = SEB_Install::table_name( 'closures' );

		if ( null === $event_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE closure_date = %s AND event_id IS NULL', $table, $date ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE closure_date = %s AND event_id = %d', $table, $date, $event_id ) );
		}

		return $deleted > 0;
	}

	/**
	 * Switches a date between open and closed for a target.
	 *
	 * @param string   $date     Date, Y-m-d.
	 * @param int|null $event_id Event, or null for all events.
	 * @return bool True if the date is closed afterwards.
	 */
	public static function toggle( string $date, ?int $event_id ): bool {
		if ( self::exists( $date, $event_id ) ) {
			self::remove( $date, $event_id );
			return false;
		}

		self::add( $date, $event_id );
		return true;
	}

	/**
	 * Adds or removes closures on matching days in a period.
	 *
	 * Days match when no day codes are given, when their calendar weekday is in
	 * $day_codes (1 = Monday ... 7 = Sunday), or when $day_codes contains 8 and
	 * the day is a public holiday.
	 *
	 * @param string   $action    `add` or `remove`.
	 * @param string   $from      First date, Y-m-d.
	 * @param string   $to        Last date, Y-m-d.
	 * @param int[]    $day_codes Day codes; empty for every day.
	 * @param int|null $event_id  Event, or null for all events.
	 * @param string   $reason    Optional reason (when adding).
	 * @return int|WP_Error Number of days changed, or an error (code: dates, range, action).
	 */
	public static function bulk( string $action, string $from, string $to, array $day_codes, ?int $event_id, string $reason = '' ) {
		if ( ! in_array( $action, array( 'add', 'remove' ), true ) ) {
			return new WP_Error( 'action' );
		}

		$start = SEB_Schedule::parse_date( $from );
		$end   = SEB_Schedule::parse_date( $to );
		if ( ! $start || ! $end || $end < $start ) {
			return new WP_Error( 'dates' );
		}
		if ( $start->diff( $end )->days >= self::MAX_RANGE_DAYS ) {
			return new WP_Error( 'range' );
		}

		$day_codes = SEB_Schedule::parse_weekdays( implode( ',', array_map( 'intval', $day_codes ) ) );
		$holidays  = in_array( SEB_Schedule::HOLIDAY, $day_codes, true ) ? self::get_holiday_names( $from, $to ) : array();
		$changed   = 0;

		for ( $day = $start; $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$date    = $day->format( 'Y-m-d' );
			$matches = array() === $day_codes
				|| in_array( (int) $day->format( 'N' ), $day_codes, true )
				|| isset( $holidays[ $date ] );

			if ( ! $matches ) {
				continue;
			}

			$done = 'add' === $action ? self::add( $date, $event_id, $reason ) : self::remove( $date, $event_id );
			if ( $done ) {
				++$changed;
			}
		}

		return $changed;
	}

	/**
	 * Number of closures for exactly this target on or after a date.
	 *
	 * @param string   $from     First date, Y-m-d.
	 * @param int|null $event_id Event, or null for the all-events closures.
	 * @return int
	 */
	public static function count_from( string $from, ?int $event_id ): int {
		global $wpdb;

		$table = SEB_Install::table_name( 'closures' );

		if ( null === $event_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE closure_date >= %s AND event_id IS NULL', $table, $from ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE closure_date >= %s AND event_id = %d', $table, $from, $event_id ) );
		}

		return (int) $count;
	}

	/**
	 * Removes every closure for exactly this target on or after a date.
	 *
	 * Closures of other targets (all events, or other events) are kept.
	 *
	 * @param string   $from     First date, Y-m-d.
	 * @param int|null $event_id Event, or null for the all-events closures.
	 * @return int Number of closures removed.
	 */
	public static function remove_from( string $from, ?int $event_id ): int {
		global $wpdb;

		$table = SEB_Install::table_name( 'closures' );

		if ( null === $event_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE closure_date >= %s AND event_id IS NULL', $table, $from ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE closure_date >= %s AND event_id = %d', $table, $from, $event_id ) );
		}

		return max( 0, (int) $deleted );
	}

	/**
	 * Parses a target from a form: "all" (or empty) → null, an event ID → int, anything else → false.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null|false
	 */
	public static function parse_target( $value ) {
		if ( ! is_scalar( $value ) ) {
			return false;
		}

		$value = (string) $value;
		if ( '' === $value || 'all' === $value ) {
			return null;
		}
		if ( ! ctype_digit( $value ) ) {
			return false;
		}

		$post = get_post( (int) $value );

		return ( $post && SEB_Event_Type::POST_TYPE === $post->post_type && 'trash' !== $post->post_status ) ? (int) $value : false;
	}
}
