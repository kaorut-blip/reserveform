<?php
/**
 * Searching bookings for the admin list.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds bookings by status, event, date and text.
 */
final class SEB_Booking_Query {

	/**
	 * Booking statuses in display order.
	 */
	const STATUSES = array( 'pending', 'approved', 'declined', 'cancelled' );

	/**
	 * Columns the list can be sorted by.
	 */
	const ORDER_COLUMNS = array( 'created_at', 'event_date' );

	/**
	 * Bookings read at a time by each().
	 */
	const BATCH = 200;

	/**
	 * Names of the statuses.
	 *
	 * @return array<string, string>
	 */
	public static function status_labels(): array {
		return array(
			'pending'   => __( 'Pending', 'simple-event-booking' ),
			'approved'  => __( 'Confirmed', 'simple-event-booking' ),
			'declined'  => __( 'Declined', 'simple-event-booking' ),
			'cancelled' => __( 'Cancelled', 'simple-event-booking' ),
		);
	}

	/**
	 * Cleans raw (unslashed) filters, such as $_GET.
	 *
	 * @param array<string, mixed> $raw Raw filters.
	 * @return array{status: string, event: int, from: string, to: string, time: string, search: string}
	 */
	public static function sanitize_filters( array $raw ): array {
		$status = sanitize_key( (string) ( $raw['status'] ?? '' ) );
		$dates  = array();
		foreach ( array( 'from', 'to' ) as $key ) {
			$date          = sanitize_text_field( (string) ( $raw[ $key ] ?? '' ) );
			$dates[ $key ] = null !== SEB_Schedule::parse_date( $date ) ? $date : '';
		}

		return array(
			'status' => in_array( $status, self::STATUSES, true ) ? $status : '',
			'event'  => absint( $raw['event'] ?? 0 ),
			'from'   => $dates['from'],
			'to'     => $dates['to'],
			'time'   => (string) SEB_Schedule::normalize_time( sanitize_text_field( (string) ( $raw['time'] ?? '' ) ) ),
			'search' => trim( sanitize_text_field( (string) ( $raw['s'] ?? '' ) ) ),
		);
	}

	/**
	 * Filters as URL arguments, without the status.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @return array<string, string|int>
	 */
	public static function filter_args( array $filters ): array {
		return array_filter(
			array(
				'event' => $filters['event'],
				'from'  => $filters['from'],
				'to'    => $filters['to'],
				'time'  => $filters['time'],
				's'     => $filters['search'],
			)
		);
	}

	/**
	 * Finds bookings.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters  Filters from sanitize_filters().
	 * @param int                                                                                       $page     Page number, from 1.
	 * @param int                                                                                       $per_page Bookings per page.
	 * @param string                                                                                    $orderby  One of ORDER_COLUMNS.
	 * @param string                                                                                    $order    "asc" or "desc".
	 * @return array{items: array<int, array<string, mixed>>, total: int} Items are table rows.
	 */
	public static function find( array $filters, int $page = 1, int $per_page = 20, string $orderby = 'created_at', string $order = 'desc' ): array {
		global $wpdb;

		$where = self::where( $filters );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Custom table; $where[0] has only placeholders, whose values are $where[1].
		$query = $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where[0]}", array_merge( array( SEB_Install::table_name( 'bookings' ) ), $where[1] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$total = (int) SEB_DB::run_private( static fn() => $wpdb->get_var( $query ), 'booking_search' );

		return array(
			'items' => self::select( $filters, $orderby, $order, $per_page, max( 0, $page - 1 ) * $per_page ),
			'total' => $total,
		);
	}

	/**
	 * Every booking that matches the filters, read BATCH at a time and converted as
	 * SEB_Booking::get() returns them. For long lists, such as the CSV file.
	 *
	 * The order ends with the ID, so bookings with the same date or time are neither repeated nor
	 * skipped between batches.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @param string                                                                                    $orderby One of ORDER_COLUMNS.
	 * @param string                                                                                    $order   "asc" or "desc".
	 * @return Generator<int, array<string, mixed>>
	 */
	public static function each( array $filters, string $orderby = 'created_at', string $order = 'desc' ): Generator {
		for ( $offset = 0; ; $offset += self::BATCH ) {
			$rows = self::select( $filters, $orderby, $order, self::BATCH, $offset );
			foreach ( $rows as $row ) {
				yield SEB_Booking::decode( $row );
			}
			if ( count( $rows ) < self::BATCH ) {
				return;
			}
		}
	}

	/**
	 * Table rows of one page.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @param string                                                                                    $orderby One of ORDER_COLUMNS.
	 * @param string                                                                                    $order   "asc" or "desc".
	 * @param int                                                                                       $limit   Most rows.
	 * @param int                                                                                       $offset  Rows to skip.
	 * @return array<int, array<string, mixed>>
	 */
	private static function select( array $filters, string $orderby, string $order, int $limit, int $offset ): array {
		global $wpdb;

		$where   = self::where( $filters );
		$orderby = in_array( $orderby, self::ORDER_COLUMNS, true ) ? $orderby : 'created_at';
		$order   = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';
		$sort    = 'event_date' === $orderby ? "event_date {$order}, start_time {$order}, id {$order}" : "created_at {$order}, id {$order}";
		$values  = array_merge( array( SEB_Install::table_name( 'bookings' ) ), $where[1], array( $limit, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Custom table; $where[0] has only placeholders, whose values are $where[1], and $sort comes from a fixed list.
		$query = $wpdb->prepare( "SELECT * FROM %i WHERE {$where[0]} ORDER BY {$sort} LIMIT %d OFFSET %d", $values );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$items = SEB_DB::run_private( static fn() => $wpdb->get_results( $query, ARRAY_A ), 'booking_search' );

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Every booking that matches the filters, converted as SEB_Booking::get() returns them.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @param string                                                                                    $orderby One of ORDER_COLUMNS.
	 * @param string                                                                                    $order   "asc" or "desc".
	 * @return array<int, array<string, mixed>>
	 */
	public static function find_all( array $filters, string $orderby = 'created_at', string $order = 'desc' ): array {
		return iterator_to_array( self::each( $filters, $orderby, $order ), false );
	}

	/**
	 * Number of bookings per status, with every filter but the status.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @return array<string, int> Counts keyed by status, plus "all".
	 */
	public static function count_by_status( array $filters ): array {
		global $wpdb;

		$where = self::where( array( 'status' => '' ) + $filters );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Custom table; $where[0] has only placeholders, whose values are $where[1].
		$query = $wpdb->prepare( "SELECT status, COUNT(*) AS total FROM %i WHERE {$where[0]} GROUP BY status", array_merge( array( SEB_Install::table_name( 'bookings' ) ), $where[1] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$rows   = SEB_DB::run_private( static fn() => $wpdb->get_results( $query, ARRAY_A ), 'booking_search' );
		$counts = array_fill_keys( self::STATUSES, 0 );

		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return array( 'all' => array_sum( $counts ) ) + $counts;
	}

	/**
	 * Totals of each session that has bookings, for the booking status calendar.
	 *
	 * Seats and people count only pending and approved bookings, like the remaining seats.
	 *
	 * @param string $from     First date, Y-m-d.
	 * @param string $to       Last date, Y-m-d.
	 * @param int    $event_id Event ID, or 0 for every event.
	 * @return array<int, array<string, array<string, array{seats: int, people: int, pending: int, bookings: int}>>>
	 *         Totals keyed by event ID, date and start time (H:i). `seats`: people counted toward the capacity,
	 *         `people`: everyone, `pending`: pending bookings, `bookings`: bookings in any status.
	 */
	public static function session_totals( string $from, string $to, int $event_id = 0 ): array {
		global $wpdb;

		list( $pending, $approved ) = SEB_Schedule::COUNTED_STATUSES;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; seat counts must never be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT event_id, event_date, start_time,
					SUM(CASE WHEN status IN (%s, %s) THEN counted_people ELSE 0 END) AS seats,
					SUM(CASE WHEN status IN (%s, %s) THEN total_people ELSE 0 END) AS people,
					SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS pending,
					COUNT(*) AS bookings
				FROM %i WHERE event_date BETWEEN %s AND %s AND (%d = 0 OR event_id = %d)
				GROUP BY event_id, event_date, start_time',
				$pending,
				$approved,
				$pending,
				$approved,
				'pending',
				SEB_Install::table_name( 'bookings' ),
				$from,
				$to,
				$event_id,
				$event_id
			),
			ARRAY_A
		);

		$totals = array();
		foreach ( (array) $rows as $row ) {
			$time = SEB_Schedule::normalize_time( (string) $row['start_time'] );
			if ( null === $time ) {
				continue;
			}
			$totals[ (int) $row['event_id'] ][ $row['event_date'] ][ $time ] = array(
				'seats'    => (int) $row['seats'],
				'people'   => (int) $row['people'],
				'pending'  => (int) $row['pending'],
				'bookings' => (int) $row['bookings'],
			);
		}

		return $totals;
	}

	/**
	 * SQL condition for the filters, with placeholders, and the values for them.
	 *
	 * The condition is passed to prepare() together with the rest of the query, so every value stays
	 * a parameter.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @return array{0: string, 1: array<int, string|int>}
	 */
	private static function where( array $filters ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$values = array();
		if ( '' !== $filters['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $filters['status'];
		}
		if ( $filters['event'] > 0 ) {
			$where[]  = 'event_id = %d';
			$values[] = $filters['event'];
		}
		if ( '' !== $filters['from'] ) {
			$where[]  = 'event_date >= %s';
			$values[] = $filters['from'];
		}
		if ( '' !== $filters['to'] ) {
			$where[]  = 'event_date <= %s';
			$values[] = $filters['to'];
		}
		if ( '' !== $filters['time'] ) {
			$where[]  = 'start_time = %s';
			$values[] = $filters['time'] . ':00';
		}
		if ( '' !== $filters['search'] ) {
			$like  = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$terms = array();
			foreach ( array( 'name', 'name_kana', 'email', 'booking_number', 'phone' ) as $column ) {
				$terms[]  = "{$column} LIKE %s";
				$values[] = $like;
			}

			// Find "09012345678" in "090-1234-5678" and the other way round.
			$digits = preg_replace( '/\D/', '', $filters['search'] );
			if ( strlen( $digits ) >= 4 ) {
				$terms[]  = "REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '+', '') LIKE %s";
				$values[] = '%' . $digits . '%';
			}
			$where[] = '(' . implode( ' OR ', $terms ) . ')';
		}

		return array( implode( ' AND ', $where ), $values );
	}
}
