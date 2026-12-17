<?php
/**
 * Schedule rules and per-date overrides: validation, storage and cleanup.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and saves rows of seb_rules and seb_overrides.
 */
final class SEB_Rules {

	/**
	 * Hooks cleanup on event deletion.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'before_delete_post', array( __CLASS__, 'delete_event_data' ) );
	}

	/**
	 * Deletes the rules, overrides and event-specific closures of an event that is being deleted.
	 * Bookings are kept.
	 *
	 * @param int $post_id Post being deleted.
	 * @return void
	 */
	public static function delete_event_data( $post_id ) {
		global $wpdb;

		if ( SEB_Event_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}

		foreach ( array( 'rules', 'overrides', 'closures' ) as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$wpdb->delete( SEB_Install::table_name( $key ), array( 'event_id' => (int) $post_id ), array( '%d' ) );
		}
	}

	/**
	 * Rules of an event, oldest first.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_rules( int $event_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; edited on the same screen, so no cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d ORDER BY id ASC', SEB_Install::table_name( 'rules' ), $event_id ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Overrides of an event from a date on, sorted by date and time.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $from     First date, Y-m-d.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_overrides( int $event_id, string $from ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; edited on the same screen, so no cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE event_id = %d AND event_date >= %s ORDER BY event_date ASC, start_time ASC, id ASC',
				SEB_Install::table_name( 'overrides' ),
				$event_id,
				$from
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Validates one rule row from the form.
	 *
	 * @param array<string, mixed> $raw Raw (unslashed) row: start_date, end_date, weekdays[], start_times, capacity.
	 * @return array<string, mixed>|WP_Error|null Columns for seb_rules, an error (code: weekdays, times, dates, capacity),
	 *                                            or null if the row is empty.
	 */
	public static function sanitize_rule( array $raw ) {
		$weekdays = self::scalar_list( $raw['weekdays'] ?? array() );
		$times    = trim( (string) ( $raw['start_times'] ?? '' ) );
		$start    = trim( (string) ( $raw['start_date'] ?? '' ) );
		$end      = trim( (string) ( $raw['end_date'] ?? '' ) );
		$capacity = trim( (string) ( $raw['capacity'] ?? '' ) );

		if ( array() === $weekdays && '' === $times && '' === $start && '' === $end && '' === $capacity ) {
			return null;
		}

		$codes = SEB_Schedule::parse_weekdays( implode( ',', $weekdays ) );
		if ( array() === $codes ) {
			return new WP_Error( 'weekdays' );
		}
		sort( $codes );

		$time_list = self::parse_time_list( $times );
		if ( null === $time_list ) {
			return new WP_Error( 'times' );
		}

		$start_date = self::optional_date( $start );
		$end_date   = self::optional_date( $end );
		if ( false === $start_date || false === $end_date || ( $start_date && $end_date && $start_date > $end_date ) ) {
			return new WP_Error( 'dates' );
		}

		$capacity_value = self::optional_capacity( $capacity );
		if ( false === $capacity_value ) {
			return new WP_Error( 'capacity' );
		}

		return array(
			'start_date'  => $start_date,
			'end_date'    => $end_date,
			'weekdays'    => implode( ',', $codes ),
			'start_times' => wp_json_encode( $time_list ),
			'capacity'    => $capacity_value,
		);
	}

	/**
	 * Validates one override row from the form.
	 *
	 * @param array<string, mixed> $raw Raw (unslashed) row: event_date, start_time, status, capacity.
	 * @return array<string, mixed>|WP_Error|null Columns for seb_overrides, an error (code: date, time, status, capacity),
	 *                                            or null if the row is empty.
	 */
	public static function sanitize_override( array $raw ) {
		$date     = trim( (string) ( $raw['event_date'] ?? '' ) );
		$time     = trim( (string) ( $raw['start_time'] ?? '' ) );
		$status   = (string) ( $raw['status'] ?? '' );
		$capacity = trim( (string) ( $raw['capacity'] ?? '' ) );

		if ( '' === $date && '' === $time ) {
			return null;
		}

		if ( ! SEB_Schedule::parse_date( $date ) ) {
			return new WP_Error( 'date' );
		}

		$time_value = SEB_Schedule::normalize_time( $time );
		if ( null === $time_value ) {
			return new WP_Error( 'time' );
		}

		if ( ! in_array( $status, array( 'add', 'stop' ), true ) ) {
			return new WP_Error( 'status' );
		}

		$capacity_value = 'add' === $status ? self::optional_capacity( $capacity ) : null;
		if ( false === $capacity_value ) {
			return new WP_Error( 'capacity' );
		}

		return array(
			'event_date' => $date,
			'start_time' => $time_value,
			'status'     => $status,
			'capacity'   => $capacity_value,
		);
	}

	/**
	 * Saves the rule rows of an event: updates rows that keep their ID, inserts new ones,
	 * and deletes rules that are no longer in the form.
	 *
	 * Invalid rows are not saved; an existing rule with an invalid row keeps its old values.
	 *
	 * @param int          $event_id Event post ID.
	 * @param array<mixed> $rows     Raw (unslashed) rows in form order.
	 * @return array<int, array{row: int, code: string}> Errors with 1-based row numbers.
	 */
	public static function save_rules( int $event_id, array $rows ): array {
		$existing = array();
		foreach ( self::get_rules( $event_id ) as $rule ) {
			$existing[ (int) $rule['id'] ] = $rule;
		}

		return self::sync( 'rules', $event_id, $rows, $existing, array( __CLASS__, 'sanitize_rule' ) );
	}

	/**
	 * Saves the override rows shown on the screen (today and later).
	 *
	 * Overrides before $today are not shown, so they are never changed or deleted here.
	 *
	 * @param int          $event_id Event post ID.
	 * @param array<mixed> $rows     Raw (unslashed) rows in form order.
	 * @param string|null  $today    Today, Y-m-d (for tests). Defaults to today in the site time zone.
	 * @return array<int, array{row: int, code: string}> Errors with 1-based row numbers.
	 */
	public static function save_overrides( int $event_id, array $rows, ?string $today = null ): array {
		$existing = array();
		foreach ( self::get_overrides( $event_id, $today ?? wp_date( 'Y-m-d' ) ) as $override ) {
			$existing[ (int) $override['id'] ] = $override;
		}

		return self::sync( 'overrides', $event_id, $rows, $existing, array( __CLASS__, 'sanitize_override' ) );
	}

	/**
	 * Stops or reopens sessions of one date, as chosen on the Closures screen.
	 *
	 * Only times in $shown that are sessions of the date now are changed. Stopping adds one "stop"
	 * override; reopening deletes every "stop" override of that date and time. Each write is checked:
	 * a session counts as changed only if the database took the change.
	 *
	 * @param int      $event_id Event post ID.
	 * @param string   $date     Date, Y-m-d.
	 * @param string[] $shown    Start times that were on the form.
	 * @param string[] $stopped  Start times to stop (checked on the form).
	 * @return array{changed: int, failed: string[]} Sessions changed, and start times whose change could not be saved.
	 */
	public static function save_session_stops( int $event_id, string $date, array $shown, array $stopped ): array {
		global $wpdb;

		$result = array(
			'changed' => 0,
			'failed'  => array(),
		);
		if ( ! SEB_Schedule::parse_date( $date ) ) {
			return $result;
		}

		$current = SEB_Schedule::get_session_times( $event_id, $date, $date )[ $date ] ?? array();
		$wanted  = array_fill_keys( self::time_list( $stopped ), true );
		$table   = SEB_Install::table_name( 'overrides' );

		foreach ( self::time_list( $shown ) as $time ) {
			if ( ! array_key_exists( $time, $current ) ) {
				continue;
			}

			$stop = isset( $wanted[ $time ] );
			if ( $stop && ! $current[ $time ] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
				$written = $wpdb->insert(
					$table,
					array(
						'event_id'   => $event_id,
						'event_date' => $date,
						'start_time' => $time,
						'status'     => 'stop',
						'capacity'   => null,
					)
				);
				if ( 1 === $written ) {
					++$result['changed'];
				} else {
					$result['failed'][] = $time;
				}
			} elseif ( ! $stop && $current[ $time ] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
				$deleted = $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE event_id = %d AND event_date = %s AND start_time = %s AND status = %s',
						$table,
						$event_id,
						$date,
						$time . ':00',
						'stop'
					)
				);
				if ( false === $deleted ) {
					$result['failed'][] = $time;
				} elseif ( $deleted > 0 ) {
					++$result['changed'];
				}
			}
		}

		return $result;
	}

	/**
	 * Adds a session on one date: an "add" override without a capacity.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $date     Date, Y-m-d.
	 * @param string $time     Start time, H:i.
	 * @return int ID of the override; 0 if it could not be saved.
	 */
	public static function add_session( int $event_id, string $date, string $time ): int {
		global $wpdb;

		$time = SEB_Schedule::normalize_time( $time );
		if ( null === $time || ! SEB_Schedule::parse_date( $date ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$written = $wpdb->insert(
			SEB_Install::table_name( 'overrides' ),
			array(
				'event_id'   => $event_id,
				'event_date' => $date,
				'start_time' => $time,
				'status'     => 'add',
				'capacity'   => null,
			)
		);

		return 1 === $written ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Deletes one override.
	 *
	 * @param int $id ID.
	 * @return bool Whether it was deleted.
	 */
	public static function delete_override( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		return 1 === $wpdb->delete( SEB_Install::table_name( 'overrides' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Valid, de-duplicated H:i times from a raw list.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	private static function time_list( $value ): array {
		$times = array();
		foreach ( self::scalar_list( $value ) as $item ) {
			$time = SEB_Schedule::normalize_time( $item );
			if ( null !== $time ) {
				$times[ $time ] = $time;
			}
		}

		return array_values( $times );
	}

	/**
	 * Applies form rows to a table.
	 *
	 * @param string                   $table_key Table key.
	 * @param int                      $event_id  Event post ID.
	 * @param array<mixed>             $rows      Raw rows.
	 * @param array<int, array<mixed>> $existing  Rows that the form may update or delete, keyed by ID.
	 * @param callable                 $sanitize  Row validator.
	 * @return array<int, array{row: int, code: string}>
	 */
	private static function sync( string $table_key, int $event_id, array $rows, array $existing, callable $sanitize ): array {
		global $wpdb;

		$table  = SEB_Install::table_name( $table_key );
		$keep   = array();
		$errors = array();
		$number = 0;

		foreach ( $rows as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			++$number;

			// IDs that do not belong to this event (or to the editable range) are treated as new rows.
			$id = absint( $raw['id'] ?? 0 );
			if ( ! isset( $existing[ $id ] ) ) {
				$id = 0;
			}

			$values = call_user_func( $sanitize, $raw );

			if ( null === $values ) {
				continue;
			}
			if ( is_wp_error( $values ) ) {
				$errors[] = array(
					'row'  => $number,
					'code' => $values->get_error_code(),
				);
				if ( $id ) {
					$keep[ $id ] = true;
				}
				continue;
			}

			if ( $id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
				$wpdb->update( $table, $values, array( 'id' => $id ) );
				$keep[ $id ] = true;
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
				$wpdb->insert( $table, array( 'event_id' => $event_id ) + $values );
			}
		}

		foreach ( array_keys( array_diff_key( $existing, $keep ) ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		}

		return $errors;
	}

	/**
	 * Parses "11:00, 14:00" (commas, Japanese commas, spaces, full-width characters) into sorted H:i times.
	 *
	 * @param string $text Typed times.
	 * @return string[]|null Null if empty or any entry is not a valid time.
	 */
	public static function parse_time_list( string $text ): ?array {
		if ( function_exists( 'mb_convert_kana' ) ) {
			$text = mb_convert_kana( $text, 'as', 'UTF-8' );
		}
		$text  = str_replace( array( '：', '、', '，' ), array( ':', ',', ',' ), $text );
		$parts = preg_split( '/[\s,]+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parts ) {
			return null;
		}

		$times = array();
		foreach ( $parts as $part ) {
			$time = SEB_Schedule::normalize_time( $part );
			if ( null === $time ) {
				return null;
			}
			$times[ $time ] = $time;
		}
		ksort( $times, SORT_STRING );

		return array_values( $times );
	}

	/**
	 * Empty string → null, valid Y-m-d → the date, anything else → false.
	 *
	 * @param string $value Typed date.
	 * @return string|null|false
	 */
	private static function optional_date( string $value ) {
		if ( '' === $value ) {
			return null;
		}

		return SEB_Schedule::parse_date( $value ) ? $value : false;
	}

	/**
	 * Empty string → null, whole number of 1 or more → int, anything else → false.
	 *
	 * @param string $value Typed capacity.
	 * @return int|null|false
	 */
	private static function optional_capacity( string $value ) {
		if ( '' === $value ) {
			return null;
		}

		$number = SEB_Event_Type::parse_int( $value );

		return ( null !== $number && $number >= 1 ) ? $number : false;
	}

	/**
	 * Keeps only scalar entries of a raw list, as strings.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	private static function scalar_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_map( 'strval', array_values( array_filter( $value, 'is_scalar' ) ) );
	}
}
