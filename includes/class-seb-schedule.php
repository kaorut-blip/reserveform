<?php
/**
 * Availability calculation: which sessions exist on which dates and how many seats are left.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Computes sessions (slots) from rules, overrides, closures, deadline and bookings.
 *
 * Sessions are never stored; they are computed on every request. The rules are
 * described in docs/design.md, section 5 "枠（スロット）の決め方".
 */
final class SEB_Schedule {

	/**
	 * Day code for public holidays (1 = Monday ... 7 = Sunday, 8 = holiday).
	 */
	const HOLIDAY = 8;

	/**
	 * Booking states that use seats.
	 */
	const COUNTED_STATUSES = array( 'pending', 'approved' );

	/**
	 * Session states, in priority order.
	 */
	const STATUS_CLOSED    = 'closed';
	const STATUS_DEADLINE  = 'deadline';
	const STATUS_OUTSIDE   = 'outside';
	const STATUS_FULL      = 'full';
	const STATUS_AVAILABLE = 'available';

	/**
	 * Longest date range one call may compute.
	 */
	const MAX_RANGE_DAYS = 366;

	/**
	 * Returns the sessions of one event for every date from $from to $to (inclusive).
	 *
	 * Each session is an array with keys `event_id` (int), `date` (Y-m-d), `time` (H:i),
	 * `capacity`, `booked`, `remaining` (int) and `status` (one of the STATUS_* constants).
	 *
	 * @param int                    $event_id Event post ID.
	 * @param string                 $from     First date, Y-m-d.
	 * @param string                 $to       Last date, Y-m-d.
	 * @param DateTimeImmutable|null $now      Current time (for tests). Defaults to now.
	 * @return array<string, array<int, array<string, mixed>>> Sessions keyed by date, sorted by time.
	 *                                                          Empty if the event cannot take bookings or the range is invalid.
	 */
	public static function get_sessions( int $event_id, string $from, string $to, ?DateTimeImmutable $now = null ): array {
		return self::compute_sessions( $event_id, $from, $to, $now, array() );
	}

	/**
	 * Computes sessions as get_sessions() does, with overrides that are not saved yet.
	 *
	 * @param int                              $event_id Event post ID.
	 * @param string                           $from     First date, Y-m-d.
	 * @param string                           $to       Last date, Y-m-d.
	 * @param DateTimeImmutable|null           $now      Current time.
	 * @param array<int, array<string, mixed>> $extra    Rows like those of seb_overrides, applied after the saved ones.
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function compute_sessions( int $event_id, string $from, string $to, ?DateTimeImmutable $now, array $extra ): array {
		$start = self::parse_date( $from );
		$end   = self::parse_date( $to );
		if ( ! $start || ! $end || $end < $start || $start->diff( $end )->days >= self::MAX_RANGE_DAYS ) {
			return array();
		}
		if ( ! self::is_bookable_event( $event_id ) ) {
			return array();
		}

		$now       = $now ?? new DateTimeImmutable( 'now', wp_timezone() );
		$settings  = SEB_Event_Type::get_settings( $event_id );
		$rules     = self::load_rules( $event_id, $from, $to );
		$overrides = self::load_overrides( $event_id, $from, $to );
		foreach ( $extra as $override ) {
			$overrides[ $override['event_date'] ][] = $override;
		}
		$closures  = self::load_closed_dates( $event_id, $from, $to );
		$holidays  = self::load_holidays( $from, $to );
		$booked    = self::load_booked( $event_id, $from, $to );
		$last_date = SEB_Booking_Window::last_date_for( $event_id, $now );

		$result = array();
		for ( $day = $start; $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$date     = $day->format( 'Y-m-d' );
			$day_code = isset( $holidays[ $date ] ) ? self::HOLIDAY : (int) $day->format( 'N' );
			$times    = self::times_for_day( $rules, $overrides[ $date ] ?? array(), $date, $day_code );
			$cutoff   = self::booking_cutoff( $date, $settings['deadline_days'] );

			$result[ $date ] = array();
			foreach ( $times as $time => $capacity ) {
				$capacity  = $capacity ?? $settings['capacity'];
				$used      = $booked[ $date ][ $time ] ?? 0;
				$remaining = max( 0, $capacity - $used );
				$start_at  = new DateTimeImmutable( $date . ' ' . $time, wp_timezone() );

				if ( isset( $closures[ $date ] ) ) {
					$status = self::STATUS_CLOSED;
				} elseif ( $now >= $cutoff || $now >= $start_at ) {
					$status = self::STATUS_DEADLINE;
				} elseif ( null !== $last_date && $date > $last_date ) {
					$status = self::STATUS_OUTSIDE;
				} elseif ( $remaining <= 0 ) {
					$status = self::STATUS_FULL;
				} else {
					$status = self::STATUS_AVAILABLE;
				}

				$result[ $date ][] = array(
					'event_id'  => $event_id,
					'date'      => $date,
					'time'      => $time,
					'capacity'  => $capacity,
					'booked'    => $used,
					'remaining' => $remaining,
					'status'    => $status,
				);
			}
		}

		return $result;
	}

	/**
	 * Returns the sessions of one event for a calendar month.
	 *
	 * @param int                    $event_id Event post ID.
	 * @param int                    $year     Year, e.g. 2027.
	 * @param int                    $month    Month, 1-12.
	 * @param DateTimeImmutable|null $now      Current time (for tests).
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function get_month( int $event_id, int $year, int $month, ?DateTimeImmutable $now = null ): array {
		$first = self::parse_date( sprintf( '%04d-%02d-01', $year, $month ) );
		if ( ! $first ) {
			return array();
		}

		return self::get_sessions( $event_id, $first->format( 'Y-m-d' ), $first->format( 'Y-m-t' ), $now );
	}

	/**
	 * Returns one session, or null if the event has no session at that date and time.
	 *
	 * @param int                    $event_id Event post ID.
	 * @param string                 $date     Date, Y-m-d.
	 * @param string                 $time     Start time, H:i or H:i:s.
	 * @param DateTimeImmutable|null $now      Current time (for tests).
	 * @return array<string, mixed>|null
	 */
	public static function get_session( int $event_id, string $date, string $time, ?DateTimeImmutable $now = null ): ?array {
		$time = self::normalize_time( $time );
		if ( null === $time ) {
			return null;
		}

		foreach ( self::get_sessions( $event_id, $date, $date, $now )[ $date ] ?? array() as $session ) {
			if ( $session['time'] === $time ) {
				return $session;
			}
		}

		return null;
	}

	/**
	 * The session that an "add" override without a capacity would create, for a time without a session.
	 *
	 * Its capacity is the capacity of the rule of the day, or the standard capacity of the event.
	 *
	 * @param int                    $event_id Event post ID.
	 * @param string                 $date     Date, Y-m-d.
	 * @param string                 $time     Start time, H:i or H:i:s.
	 * @param DateTimeImmutable|null $now      Current time (for tests).
	 * @return array<string, mixed>|null Null if there is a session at that time already, the time is stopped,
	 *                                   or the event cannot take bookings.
	 */
	public static function get_added_session( int $event_id, string $date, string $time, ?DateTimeImmutable $now = null ): ?array {
		$time = self::normalize_time( $time );
		if ( null === $time || ! self::parse_date( $date ) || null !== self::get_session( $event_id, $date, $time, $now ) || self::is_stopped( $event_id, $date, $time ) ) {
			return null;
		}

		return self::virtual_session( $event_id, $date, $time, $now );
	}

	/**
	 * Status that a time without a session would have as a session (closed day, deadline and so on),
	 * for a booking that staff save outside the schedule. A "stop" at this time is not considered.
	 *
	 * @param int                    $event_id Event post ID.
	 * @param string                 $date     Date, Y-m-d.
	 * @param string                 $time     Start time, H:i or H:i:s.
	 * @param DateTimeImmutable|null $now      Current time (for tests).
	 * @return string|null One of the STATUS_* constants; null if the event cannot take bookings.
	 */
	public static function get_unscheduled_status( int $event_id, string $date, string $time, ?DateTimeImmutable $now = null ): ?string {
		$time = self::normalize_time( $time );
		if ( null === $time || ! self::parse_date( $date ) ) {
			return null;
		}
		$session = self::virtual_session( $event_id, $date, $time, $now );

		return null === $session ? null : (string) $session['status'];
	}

	/**
	 * The session at this time with an "add" override without a capacity applied after the saved ones.
	 *
	 * @param int                    $event_id Event post ID.
	 * @param string                 $date     Date, Y-m-d.
	 * @param string                 $time     Start time, H:i.
	 * @param DateTimeImmutable|null $now      Current time.
	 * @return array<string, mixed>|null
	 */
	private static function virtual_session( int $event_id, string $date, string $time, ?DateTimeImmutable $now ): ?array {
		$added = array(
			'event_date' => $date,
			'start_time' => $time,
			'status'     => 'add',
			'capacity'   => null,
		);
		foreach ( self::compute_sessions( $event_id, $date, $date, $now, array( $added ) )[ $date ] ?? array() as $session ) {
			if ( $session['time'] === $time ) {
				return $session;
			}
		}

		return null;
	}

	/**
	 * Whether a per-date override stops this time, such as a session stopped on the Closures screen.
	 *
	 * Any "stop" counts, even when no rule creates the time now: an "add" override saved after it would
	 * open a session that the administrator stopped on purpose.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $date     Date, Y-m-d.
	 * @param string $time     Start time, H:i or H:i:s.
	 * @return bool
	 */
	public static function is_stopped( int $event_id, string $date, string $time ): bool {
		$time = self::normalize_time( $time );
		if ( null === $time || ! self::parse_date( $date ) ) {
			return false;
		}
		foreach ( self::load_overrides( $event_id, $date, $date )[ $date ] ?? array() as $override ) {
			if ( 'stop' === $override['status'] && self::normalize_time( (string) $override['start_time'] ) === $time ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Start times of one event per date, with whether each one is stopped by a per-date override.
	 *
	 * Lists the sessions that the rules and "add" overrides create, before "stop" overrides are applied.
	 * Closures, the deadline and the booking period are not considered. Works for events of any status,
	 * because closures can be set before an event is published.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $from     First date, Y-m-d.
	 * @param string $to       Last date, Y-m-d.
	 * @return array<string, array<string, bool>> True (stopped) or false keyed by H:i, keyed by date.
	 *                                            Dates without sessions are left out.
	 */
	public static function get_session_times( int $event_id, string $from, string $to ): array {
		$start = self::parse_date( $from );
		$end   = self::parse_date( $to );
		if ( ! $start || ! $end || $end < $start || $start->diff( $end )->days >= self::MAX_RANGE_DAYS ) {
			return array();
		}

		$rules     = self::load_rules( $event_id, $from, $to );
		$overrides = self::load_overrides( $event_id, $from, $to );
		$holidays  = self::load_holidays( $from, $to );
		$result    = array();

		for ( $day = $start; $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$date          = $day->format( 'Y-m-d' );
			$day_code      = isset( $holidays[ $date ] ) ? self::HOLIDAY : (int) $day->format( 'N' );
			$day_overrides = $overrides[ $date ] ?? array();
			$open          = self::times_for_day( $rules, $day_overrides, $date, $day_code );
			$without_stops = array_filter(
				$day_overrides,
				static function ( $override ) {
					return 'stop' !== $override['status'];
				}
			);

			foreach ( array_keys( self::times_for_day( $rules, $without_stops, $date, $day_code ) ) as $time ) {
				$result[ $date ][ $time ] = ! array_key_exists( $time, $open );
			}
		}

		return $result;
	}

	/**
	 * Number of pending and approved bookings per start time on one date.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $date     Date, Y-m-d.
	 * @return array<string, int> Bookings keyed by H:i.
	 */
	public static function count_bookings_by_time( int $event_id, string $date ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; shown right after editing, so no cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT start_time, COUNT(*) AS bookings FROM %i WHERE event_id = %d AND event_date = %s AND status IN (%s, %s) GROUP BY start_time',
				SEB_Install::table_name( 'bookings' ),
				$event_id,
				$date,
				self::COUNTED_STATUSES[0],
				self::COUNTED_STATUSES[1]
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$time = self::normalize_time( (string) $row['start_time'] );
			if ( null !== $time ) {
				$counts[ $time ] = (int) $row['bookings'];
			}
		}

		return $counts;
	}

	/**
	 * First moment at which bookings for $date are closed: 00:00 on the day after "N days before".
	 *
	 * Example: date 2027-01-10, 3 days → 2027-01-08 00:00 (bookings accepted until 2027-01-07 23:59:59).
	 *
	 * @param string $date          Event date, Y-m-d.
	 * @param int    $deadline_days N (0 = until the event day).
	 * @return DateTimeImmutable
	 * @throws InvalidArgumentException When the date is invalid.
	 */
	public static function booking_cutoff( string $date, int $deadline_days ): DateTimeImmutable {
		$day = self::parse_date( $date );
		if ( ! $day ) {
			throw new InvalidArgumentException( esc_html( 'Invalid date: ' . $date ) );
		}

		return $day->modify( sprintf( '-%d days', max( 0, $deadline_days ) ) )->modify( '+1 day' );
	}

	/**
	 * Seats used by pending and approved bookings in one session.
	 *
	 * Only counted people (categories that count toward capacity) are summed.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $date     Date, Y-m-d.
	 * @param string $time     Start time, H:i or H:i:s.
	 * @return int
	 */
	public static function count_booked( int $event_id, string $date, string $time ): int {
		global $wpdb;

		$time = self::normalize_time( $time );
		if ( null === $time ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; seat counts must never be cached.
		$sum = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM(counted_people) FROM %i WHERE event_id = %d AND event_date = %s AND start_time = %s AND status IN (%s, %s)',
				SEB_Install::table_name( 'bookings' ),
				$event_id,
				$date,
				$time . ':00',
				self::COUNTED_STATUSES[0],
				self::COUNTED_STATUSES[1]
			)
		);

		return (int) $sum;
	}

	/**
	 * Whether the event is published and has the settings needed to take bookings.
	 *
	 * @param int $event_id Event post ID.
	 * @return bool
	 */
	public static function is_bookable_event( int $event_id ): bool {
		$post = get_post( $event_id );
		if ( ! $post || SEB_Event_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return false;
		}

		$settings = SEB_Event_Type::get_settings( $event_id );

		return $settings['capacity'] > 0 && $settings['max_per_booking'] > 0 && array() !== $settings['categories'];
	}

	/**
	 * Start times of one day after applying the rule and the overrides.
	 *
	 * @param array<int, array<string, mixed>> $rules     Rules of the event.
	 * @param array<int, array<string, mixed>> $overrides Overrides of the day, oldest first.
	 * @param string                           $date      Date, Y-m-d.
	 * @param int                              $day_code  1-7, or self::HOLIDAY.
	 * @return array<string, int|null> Capacity (null = event standard capacity) keyed by H:i, sorted.
	 */
	private static function times_for_day( array $rules, array $overrides, string $date, int $day_code ): array {
		$times         = array();
		$rule          = self::select_rule( $rules, $date, $day_code );
		$rule_capacity = $rule ? self::nullable_int( $rule['capacity'] ) : null;

		if ( $rule ) {
			foreach ( self::parse_times( (string) $rule['start_times'] ) as $time ) {
				$times[ $time ] = $rule_capacity;
			}
		}

		foreach ( $overrides as $override ) {
			$time = self::normalize_time( (string) $override['start_time'] );
			if ( null === $time ) {
				continue;
			}

			if ( 'stop' === $override['status'] ) {
				unset( $times[ $time ] );
			} elseif ( 'add' === $override['status'] ) {
				$capacity       = self::nullable_int( $override['capacity'] );
				$times[ $time ] = $capacity ?? $rule_capacity;
			}
		}

		ksort( $times, SORT_STRING );

		return $times;
	}

	/**
	 * Picks the rule that applies to a date: among matching rules, the one with the shortest period.
	 *
	 * Open-ended rules count as the longest. Ties go to the later start date, then the newer rule (higher id).
	 *
	 * @param array<int, array<string, mixed>> $rules    Rules (rows of seb_rules).
	 * @param string                           $date     Date, Y-m-d.
	 * @param int                              $day_code 1-7, or self::HOLIDAY.
	 * @return array<string, mixed>|null
	 */
	public static function select_rule( array $rules, string $date, int $day_code ): ?array {
		$best        = null;
		$best_length = PHP_INT_MAX;

		foreach ( $rules as $rule ) {
			$rule_start = (string) ( $rule['start_date'] ?? '' );
			$rule_end   = (string) ( $rule['end_date'] ?? '' );

			if ( ( '' !== $rule_start && $rule_start > $date ) || ( '' !== $rule_end && $rule_end < $date ) ) {
				continue;
			}
			if ( ! in_array( $day_code, self::parse_weekdays( (string) $rule['weekdays'] ), true ) ) {
				continue;
			}

			$length = self::rule_length( $rule_start, $rule_end );
			if ( null === $best || $length < $best_length || ( $length === $best_length && self::is_newer_rule( $rule, $best ) ) ) {
				$best        = $rule;
				$best_length = $length;
			}
		}

		return $best;
	}

	/**
	 * Length of a rule's period in days; PHP_INT_MAX when open-ended.
	 *
	 * @param string $start Start date or ''.
	 * @param string $end   End date or ''.
	 * @return int
	 */
	private static function rule_length( string $start, string $end ): int {
		$start_day = self::parse_date( $start );
		$end_day   = self::parse_date( $end );

		return ( $start_day && $end_day ) ? (int) $start_day->diff( $end_day )->days : PHP_INT_MAX;
	}

	/**
	 * Tie-break between two rules of the same length.
	 *
	 * @param array<string, mixed> $a Candidate.
	 * @param array<string, mixed> $b Current best.
	 * @return bool True if $a should win.
	 */
	private static function is_newer_rule( array $a, array $b ): bool {
		$compare = strcmp( (string) ( $a['start_date'] ?? '' ), (string) ( $b['start_date'] ?? '' ) );
		if ( 0 !== $compare ) {
			return $compare > 0;
		}

		return (int) $a['id'] > (int) $b['id'];
	}

	/**
	 * Parses "1,2,3" into day codes, ignoring invalid entries.
	 *
	 * @param string $weekdays Comma separated day codes (1 = Monday ... 7 = Sunday, 8 = holiday).
	 * @return int[]
	 */
	public static function parse_weekdays( string $weekdays ): array {
		$codes = array();
		foreach ( explode( ',', $weekdays ) as $part ) {
			$part = trim( $part );
			if ( ctype_digit( $part ) && (int) $part >= 1 && (int) $part <= self::HOLIDAY ) {
				$codes[] = (int) $part;
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Parses the JSON list of start times, normalized to H:i and de-duplicated.
	 *
	 * @param string $json For example ["11:00","14:00"].
	 * @return string[]
	 */
	public static function parse_times( string $json ): array {
		$list = json_decode( $json, true );
		if ( ! is_array( $list ) ) {
			return array();
		}

		$times = array();
		foreach ( $list as $item ) {
			$time = is_string( $item ) ? self::normalize_time( $item ) : null;
			if ( null !== $time ) {
				$times[ $time ] = $time;
			}
		}

		return array_values( $times );
	}

	/**
	 * Normalizes "9:00", "09:00" or "09:00:00" to "09:00". Returns null if invalid.
	 *
	 * @param string $time Time.
	 * @return string|null
	 */
	public static function normalize_time( string $time ): ?string {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim( $time ), $m ) ) {
			return null;
		}
		if ( (int) $m[1] > 23 || (int) $m[2] > 59 ) {
			return null;
		}

		return sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
	}

	/**
	 * Parses a Y-m-d date at 00:00 in the site time zone. Returns null if invalid.
	 *
	 * @param string $date Date.
	 * @return DateTimeImmutable|null
	 */
	public static function parse_date( string $date ): ?DateTimeImmutable {
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );

		return ( $day && $day->format( 'Y-m-d' ) === $date ) ? $day : null;
	}

	/**
	 * Converts a nullable DB value to int|null.
	 *
	 * @param mixed $value Value.
	 * @return int|null
	 */
	private static function nullable_int( $value ): ?int {
		return ( null === $value || '' === $value ) ? null : (int) $value;
	}

	/**
	 * Rules of the event whose period overlaps the range, oldest first.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array<int, array<string, mixed>>
	 */
	private static function load_rules( int $event_id, string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; availability must not be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE event_id = %d AND ( start_date IS NULL OR start_date <= %s ) AND ( end_date IS NULL OR end_date >= %s ) ORDER BY id ASC',
				SEB_Install::table_name( 'rules' ),
				$event_id,
				$to,
				$from
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Overrides of the event in the range, grouped by date, oldest first.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function load_overrides( int $event_id, string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; availability must not be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE event_id = %d AND event_date BETWEEN %s AND %s ORDER BY id ASC',
				SEB_Install::table_name( 'overrides' ),
				$event_id,
				$from,
				$to
			),
			ARRAY_A
		);

		$by_date = array();
		foreach ( (array) $rows as $row ) {
			$by_date[ $row['event_date'] ][] = $row;
		}

		return $by_date;
	}

	/**
	 * Dates in the range that are closed for this event (all-event or event-specific closures).
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array<string, true>
	 */
	private static function load_closed_dates( int $event_id, string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; availability must not be cached.
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT closure_date FROM %i WHERE closure_date BETWEEN %s AND %s AND ( event_id IS NULL OR event_id = %d )',
				SEB_Install::table_name( 'closures' ),
				$from,
				$to,
				$event_id
			)
		);

		return array_fill_keys( (array) $dates, true );
	}

	/**
	 * Public holidays in the range.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<string, true>
	 */
	private static function load_holidays( string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; availability must not be cached.
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT holiday_date FROM %i WHERE holiday_date BETWEEN %s AND %s',
				SEB_Install::table_name( 'holidays' ),
				$from,
				$to
			)
		);

		return array_fill_keys( (array) $dates, true );
	}

	/**
	 * Seats used per session in the range.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array<string, array<string, int>> Seats keyed by date, then H:i.
	 */
	private static function load_booked( int $event_id, string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; seat counts must never be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT event_date, start_time, SUM(counted_people) AS seats FROM %i WHERE event_id = %d AND event_date BETWEEN %s AND %s AND status IN (%s, %s) GROUP BY event_date, start_time',
				SEB_Install::table_name( 'bookings' ),
				$event_id,
				$from,
				$to,
				self::COUNTED_STATUSES[0],
				self::COUNTED_STATUSES[1]
			),
			ARRAY_A
		);

		$booked = array();
		foreach ( (array) $rows as $row ) {
			$time = self::normalize_time( (string) $row['start_time'] );
			if ( null !== $time ) {
				$booked[ $row['event_date'] ][ $time ] = (int) $row['seats'];
			}
		}

		return $booked;
	}
}
