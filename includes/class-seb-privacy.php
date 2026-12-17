<?php
/**
 * Personal data of bookings: anonymizing bookings after the retention period, and the WordPress
 * personal data export and erasure tools.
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
	 * Bookings handled in one request of the WordPress export and erasure tools.
	 */
	const PAGE_SIZE = 20;

	/**
	 * Registers the exporter and the eraser with the WordPress personal data tools.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_export_error' ) );
	}

	/**
	 * Loads the script that shows the reason of export_error() on Tools > Export Personal Data.
	 * WordPress would show "[object Object]" instead.
	 *
	 * @param string $hook_suffix Admin screen.
	 * @return void
	 */
	public static function enqueue_export_error( $hook_suffix ) {
		if ( 'export-personal-data.php' !== $hook_suffix ) {
			return;
		}

		$error = self::export_error();
		$data  = array(
			'code'    => $error->get_error_code(),
			'message' => esc_html( $error->get_error_message() ), // WordPress inserts it as HTML.
		);
		wp_enqueue_script( 'seb-privacy-tools', plugins_url( 'admin/js/seb-privacy-tools.js', SEB_PLUGIN_FILE ), array( 'privacy-tools' ), SEB_VERSION, true );
		wp_add_inline_script( 'seb-privacy-tools', 'window.sebPrivacyExportError = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( $exporters ) {
		$exporters['simple-event-booking'] = array(
			'exporter_friendly_name' => __( 'Event bookings', 'simple-event-booking' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( $erasers ) {
		$erasers['simple-event-booking'] = array(
			'eraser_friendly_name' => __( 'Event bookings', 'simple-event-booking' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Bookings made with an email address that are not anonymized, oldest first.
	 *
	 * The bookings are read in the same query that looks for the address. Read later by ID, a booking
	 * whose address was changed in between would show the data of the new address.
	 *
	 * @param string $email  Email address.
	 * @param int    $offset Bookings to skip.
	 * @return array<int, array<string, mixed>>|null Bookings as from SEB_Booking::get(), or null if the
	 *                                               query failed.
	 */
	private static function bookings_of( string $email, int $offset ): ?array {
		global $wpdb;

		$query = $wpdb->prepare(
			'SELECT * FROM %i WHERE email = %s AND anonymized_at IS NULL ORDER BY id ASC LIMIT %d OFFSET %d',
			SEB_Install::table_name( 'bookings' ),
			$email,
			self::PAGE_SIZE,
			$offset
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; the result changes as bookings are erased. Prepared above.
		$rows = SEB_DB::run_private( static fn() => $wpdb->get_results( $query, ARRAY_A ), 'privacy_bookings' );

		return self::query_failed() ? null : array_map( array( SEB_Booking::class, 'decode' ), (array) $rows );
	}

	/**
	 * Mail log rows sent to an email address. With $booking_id, only that booking's rows; without,
	 * only rows of bookings that now have another address (such as an address corrected later), so
	 * the booking itself, which may be someone else's, is not shown.
	 *
	 * @param string   $email      Email address.
	 * @param int|null $booking_id Booking ID, or null for the rows of other bookings.
	 * @return array<int, array<string, mixed>>|null Rows, or null if the query failed.
	 */
	private static function mail_rows( string $email, ?int $booking_id ): ?array {
		global $wpdb;

		$query = null === $booking_id
			? $wpdb->prepare(
				'SELECT l.* FROM %i l INNER JOIN %i b ON b.id = l.booking_id WHERE l.recipient = %s AND b.email <> %s ORDER BY l.id ASC',
				SEB_Install::table_name( 'mail_log' ),
				SEB_Install::table_name( 'bookings' ),
				$email,
				$email
			)
			: $wpdb->prepare(
				'SELECT * FROM %i WHERE recipient = %s AND booking_id = %d ORDER BY id ASC',
				SEB_Install::table_name( 'mail_log' ),
				$email,
				$booking_id
			);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom tables; prepared above.
		$rows = SEB_DB::run_private( static fn() => $wpdb->get_results( $query, ARRAY_A ), 'privacy_mail_log', (int) $booking_id );

		return self::query_failed() ? null : (array) $rows;
	}

	/**
	 * Whether the last query failed. Reading returns the same empty result for a failure and for no
	 * rows; WordPress clears the error before every query.
	 *
	 * @return bool
	 */
	private static function query_failed(): bool {
		global $wpdb;

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Error of an export that could not read everything. WordPress then stops the export: no file is
	 * made and no email is sent, so nobody gets an incomplete export as if it were complete.
	 *
	 * @return WP_Error
	 */
	private static function export_error(): WP_Error {
		return new WP_Error( 'seb_export_failed', __( 'Some bookings or emails could not be read, so the personal data was not exported. Please try again.', 'simple-event-booking' ) );
	}

	/**
	 * Exporter: the bookings made with the address, a page at a time, each with the emails sent to the
	 * address about it. The last page also has emails sent to the address about bookings that now
	 * have another address, without the details of those bookings.
	 *
	 * @param string $email Email address confirmed by WordPress.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|WP_Error Error if a query failed.
	 */
	public static function export( $email, $page = 1 ) {
		$email = (string) $email;
		$data  = array();
		if ( ! is_email( $email ) ) {
			return array(
				'data' => $data,
				'done' => true,
			);
		}

		$bookings = self::bookings_of( $email, ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE );
		if ( null === $bookings ) {
			return self::export_error();
		}
		foreach ( $bookings as $booking ) {
			$data[] = array(
				'group_id'    => 'seb-bookings',
				'group_label' => __( 'Event bookings', 'simple-event-booking' ),
				'item_id'     => 'seb-booking-' . $booking['id'],
				'data'        => self::export_fields( $booking ),
			);
			$rows   = self::mail_rows( $email, $booking['id'] );
			if ( null === $rows ) {
				return self::export_error();
			}
			foreach ( $rows as $row ) {
				$data[] = self::export_mail( $row );
			}
		}

		$done = count( $bookings ) < self::PAGE_SIZE;
		if ( $done ) {
			$rows = self::mail_rows( $email, null );
			if ( null === $rows ) {
				return self::export_error();
			}
			foreach ( $rows as $row ) {
				$data[] = self::export_mail( $row );
			}
		}

		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * Fields of a booking for the export.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function export_fields( array $booking ): array {
		$statuses = SEB_Booking_Query::status_labels();
		$rows     = array_merge(
			array(
				array( __( 'Booking number', 'simple-event-booking' ), (string) $booking['booking_number'] ),
				array( __( 'Status', 'simple-event-booking' ), $statuses[ $booking['status'] ] ?? (string) $booking['status'] ),
			),
			SEB_Booking::detail_rows( $booking ),
			array(
				array( __( 'Received', 'simple-event-booking' ), (string) $booking['created_at'] ),
			)
		);

		return array_map(
			static fn( $row ) => array(
				'name'  => $row[0],
				'value' => $row[1],
			),
			$rows
		);
	}

	/**
	 * An email from the mail log for the export.
	 *
	 * @param array<string, mixed> $row Mail log row.
	 * @return array<string, mixed>
	 */
	private static function export_mail( array $row ): array {
		$types  = SEB_Mailer::type_labels();
		$fields = array(
			array( __( 'Booking ID', 'simple-event-booking' ), (string) $row['booking_id'] ),
			array( __( 'Email', 'simple-event-booking' ), $types[ $row['mail_type'] ] ?? (string) $row['mail_type'] ),
			array( __( 'Sent to', 'simple-event-booking' ), (string) $row['recipient'] ),
			array( __( 'Result', 'simple-event-booking' ), 'sent' === $row['result'] ? __( 'Sent', 'simple-event-booking' ) : __( 'Failed', 'simple-event-booking' ) ),
			array( __( 'Date', 'simple-event-booking' ), (string) $row['sent_at'] ),
		);
		if ( null !== $row['message'] && '' !== $row['message'] ) {
			$fields[] = array( __( 'Message', 'simple-event-booking' ), (string) $row['message'] );
		}

		return array(
			'group_id'    => 'seb-emails',
			'group_label' => __( 'Event booking emails', 'simple-event-booking' ),
			'item_id'     => 'seb-email-' . (int) $row['id'],
			'data'        => array_map(
				static fn( $field ) => array(
					'name'  => $field[0],
					'value' => $field[1],
				),
				$fields
			),
		);
	}

	/**
	 * Eraser: anonymizes the bookings made with the address, a page at a time, with the same
	 * anonymizing as the retention period. Emails sent to the address about bookings that now have
	 * another address lose the address, the message and the error, but those bookings are kept. That
	 * includes a booking whose address is changed while the eraser runs.
	 *
	 * Erased bookings no longer match, so every page starts from the first remaining booking.
	 *
	 * If the bookings cannot be looked up, nothing is erased and an error is returned. WordPress marks
	 * the request as completed after the last eraser even if data is reported as retained; an error
	 * stops it before that, so the same request can be run again.
	 *
	 * @param string $email Email address confirmed by WordPress.
	 * @param int    $page  Page, from 1 (not used: see above).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}|WP_Error
	 *         Error if the bookings could not be looked up.
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;

		unset( $page );
		$email  = (string) $email;
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! is_email( $email ) ) {
			return $result;
		}

		$bookings = self::bookings_of( $email, 0 );
		if ( null === $bookings ) {
			return new WP_Error( 'seb_erase_failed', __( 'The bookings with this email address could not be looked up, so their personal data may remain. Please try again.', 'simple-event-booking' ) );
		}
		foreach ( $bookings as $booking ) {
			$emptied = self::empty_booking( $booking['id'], new DateTimeImmutable( 'now', wp_timezone() ), $email );
			if ( 0 === $emptied ) {
				continue; // It has another address now, or was deleted or anonymized: nothing of this address is left in it.
			}
			if ( false !== $emptied && self::clear_mail_log( $booking['id'] ) ) {
				$result['items_removed'] = true;
			} else {
				$result['items_retained'] = true;
				/* translators: %d: booking ID. */
				$result['messages'][] = sprintf( __( 'The personal data of booking %d could not be removed. Please try again.', 'simple-event-booking' ), $booking['id'] );
			}
		}

		if ( count( $bookings ) < self::PAGE_SIZE ) {
			$query = $wpdb->prepare(
				'UPDATE %i SET recipient = %s, message = NULL, error_message = NULL WHERE recipient = %s',
				SEB_Install::table_name( 'mail_log' ),
				'',
				$email
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; prepared above.
			$cleared = SEB_DB::run_private( static fn() => $wpdb->query( $query ), 'privacy_mail_log_erase' );
			if ( false === $cleared ) {
				$result['items_retained'] = true;
				$result['messages'][]     = __( 'Some sent email records could not be cleared. Please try again.', 'simple-event-booking' );
			} elseif ( $cleared > 0 ) {
				$result['items_removed'] = true;
			}
		} elseif ( ! $result['items_retained'] ) {
			$result['done'] = false;
		}

		return $result;
	}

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
		// Marked first: from now on no email is sent, so nothing new is written to the mail log.
		$emptied = self::empty_booking( $id, ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->setTimezone( wp_timezone() ) );
		if ( false === $emptied ) {
			return false;
		}
		if ( 0 === $emptied && null === SEB_Booking::get( $id ) ) {
			return false;
		}

		return self::clear_mail_log( $id );
	}

	/**
	 * Empties the personal data of a booking and marks it as anonymized.
	 *
	 * @param int               $id    Booking ID.
	 * @param DateTimeImmutable $now   Current time, in the site's time zone.
	 * @param string            $email If given, only while the booking has this address and is not
	 *                                 anonymized. Checked by the update itself, so an address changed
	 *                                 a moment before is not missed.
	 * @return int|false Number of bookings changed, or false if the write failed.
	 */
	private static function empty_booking( int $id, DateTimeImmutable $now, string $email = '' ) {
		global $wpdb;

		$values = array_fill_keys( self::EMPTIED, '' );
		$query  = $wpdb->prepare(
			'UPDATE %i SET name = %s, name_kana = %s, email = %s, phone = %s, note = %s, token = %s, extra_fields = %s,
			anonymized_at = COALESCE( anonymized_at, %s ) WHERE id = %d',
			SEB_Install::table_name( 'bookings' ),
			$values['name'],
			$values['name_kana'],
			$values['email'],
			$values['phone'],
			$values['note'],
			$values['token'],
			'[]',
			$now->format( 'Y-m-d H:i:s' ),
			$id
		);
		if ( '' !== $email ) {
			$query .= $wpdb->prepare( ' AND email = %s AND anonymized_at IS NULL', $email );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; prepared above.
		return SEB_DB::run_private( static fn() => $wpdb->query( $query ), 'privacy_booking_erase', $id );
	}

	/**
	 * Removes the personal data of the mail log of a booking.
	 *
	 * @param int $id Booking ID.
	 * @return bool False if the write failed.
	 */
	private static function clear_mail_log( int $id ): bool {
		global $wpdb;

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
