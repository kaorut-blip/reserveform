<?php
/**
 * CSV download of the bookings list.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Downloads every booking that matches the filters of the bookings list, as CSV.
 *
 * The bookings are read in small batches twice: first to find the columns, then to write the rows
 * one by one. So the whole list, its rows and the file are never in memory at the same time.
 */
final class SEB_Bookings_Export {

	/**
	 * Action for admin-post.php, also used as the nonce action.
	 */
	const ACTION = 'seb_export_bookings';

	/**
	 * Hooks the download.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Download link for the list's query arguments (filters, status and sorting).
	 *
	 * @param array<string, string|int> $args Query arguments of the list.
	 * @return string Not escaped for HTML.
	 */
	public static function url( array $args ): string {
		unset( $args['paged'] );
		$args = array( 'action' => self::ACTION ) + rawurlencode_deep( $args );

		return add_query_arg( '_wpnonce', wp_create_nonce( self::ACTION ), add_query_arg( $args, admin_url( 'admin-post.php' ) ) );
	}

	/**
	 * Sends the CSV file.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( SEB_Bookings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see bookings.', 'simple-event-booking' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$filters = SEB_Booking_Query::sanitize_filters( wp_unslash( $_GET ) );
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		self::output( $filters, $orderby, $order );
		exit;
	}

	/**
	 * Writes the CSV file to the output, row by row.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from sanitize_filters().
	 * @param string                                                                                    $orderby One of SEB_Booking_Query::ORDER_COLUMNS.
	 * @param string                                                                                    $order   "asc" or "desc".
	 * @return void
	 */
	public static function output( array $filters, string $orderby, string $order ) {
		$columns = self::columns( SEB_Booking_Query::each( $filters, $orderby, $order ) );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file, not HTML.
		echo "\xEF\xBB\xBF" . self::line( self::header( $columns ) );
		foreach ( SEB_Booking_Query::each( $filters, $orderby, $order ) as $booking ) {
			echo self::line( self::row( $booking, $columns ) );
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * File name with the current date and time of the site.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return string
	 */
	public static function filename( ?DateTimeImmutable $now = null ): string {
		$now = $now ?? new DateTimeImmutable( 'now', wp_timezone() );

		return 'bookings-' . $now->format( 'Ymd-Hi' ) . '.csv';
	}

	/**
	 * Header row and one row per booking.
	 *
	 * @param array<int, array<string, mixed>> $bookings Bookings, as SEB_Booking::get() returns them.
	 * @return array<int, array<int, string|int>>
	 */
	public static function rows( array $bookings ): array {
		$columns = self::columns( $bookings );
		$rows    = array( self::header( $columns ) );
		foreach ( $bookings as $booking ) {
			$rows[] = self::row( $booking, $columns );
		}

		return $rows;
	}

	/**
	 * Columns needed for the bookings.
	 *
	 * People are counted in one column per category name, so categories with the same name in
	 * different events share a column. Other form answers have one column per field: the fields of
	 * the current form in its order, then removed fields, named as they were when the booking was made.
	 * Fields that no booking answered are left out.
	 *
	 * @param iterable $bookings Bookings (an array or a generator), as SEB_Booking::get() returns them.
	 * @return array{fields: array<string, array<string, mixed>>, categories: array<int, array<string, string>>, people: array<string, true>, extras: array<string, string>}
	 */
	public static function columns( iterable $bookings ): array {
		$fields     = SEB_Form_Fields::get_fields();
		$categories = array();
		$people     = array();
		$extras     = array();
		$removed    = array();
		$used       = array();

		foreach ( $fields as $key => $field ) {
			if ( ! in_array( $key, SEB_Booking::COLUMNS, true ) ) {
				$extras[ $key ] = $field['label'];
			}
		}

		foreach ( $bookings as $booking ) {
			$event_id = (int) $booking['event_id'];
			if ( ! isset( $categories[ $event_id ] ) ) {
				$categories[ $event_id ] = array();
				foreach ( SEB_Event_Type::get_settings( $event_id )['categories'] as $category ) {
					$categories[ $event_id ][ $category['key'] ] = $category['label'];
					$people[ $category['label'] ]                = true;
				}
			}
			foreach ( array_keys( $booking['quantities'] ) as $key ) {
				$people[ $categories[ $event_id ][ $key ] ?? (string) $key ] = true;
			}
			foreach ( $booking['extra_fields'] as $extra ) {
				$key          = (string) ( $extra['key'] ?? '' );
				$used[ $key ] = true;
				if ( ! isset( $extras[ $key ] ) && ! isset( $removed[ $key ] ) ) {
					$removed[ $key ] = (string) ( $extra['label'] ?? $key );
				}
			}
		}

		return array(
			'fields'     => $fields,
			'categories' => $categories,
			'people'     => $people,
			'extras'     => array_intersect_key( $extras, $used ) + $removed,
		);
	}

	/**
	 * Header row.
	 *
	 * @param array<string, mixed> $columns From columns().
	 * @return array<int, string>
	 */
	public static function header( array $columns ): array {
		$header = array(
			__( 'Booking number', 'simple-event-booking' ),
			__( 'Status', 'simple-event-booking' ),
			__( 'Event', 'simple-event-booking' ),
			__( 'Date', 'simple-event-booking' ),
			__( 'Start time', 'simple-event-booking' ),
		);
		$header = array_merge( $header, array_map( 'strval', array_keys( $columns['people'] ) ) );
		array_push(
			$header,
			__( 'Total people', 'simple-event-booking' ),
			__( 'People counted toward capacity', 'simple-event-booking' ),
			__( 'Price', 'simple-event-booking' )
		);
		foreach ( SEB_Booking::COLUMNS as $column ) {
			$header[] = $columns['fields'][ $column ]['label'] ?? $column;
		}
		$header = array_merge( $header, array_values( $columns['extras'] ) );
		array_push( $header, __( 'Received', 'simple-event-booking' ), __( 'Approved at', 'simple-event-booking' ) );

		return $header;
	}

	/**
	 * Row of one booking.
	 *
	 * @param array<string, mixed> $booking Booking, as SEB_Booking::get() returns it.
	 * @param array<string, mixed> $columns From columns().
	 * @return array<int, string|int>
	 */
	public static function row( array $booking, array $columns ): array {
		$statuses = SEB_Booking_Query::status_labels();
		$event_id = (int) $booking['event_id'];
		$row      = array(
			(string) $booking['booking_number'],
			$statuses[ $booking['status'] ] ?? (string) $booking['status'],
			SEB_Rest::plain_title( $event_id ),
			(string) $booking['event_date'],
			(string) $booking['start_time'],
		);

		$counts = array_fill_keys( array_keys( $columns['people'] ), '' );
		foreach ( $booking['quantities'] as $key => $quantity ) {
			$label            = $columns['categories'][ $event_id ][ $key ] ?? (string) $key;
			$counts[ $label ] = (int) $counts[ $label ] + (int) $quantity;
		}
		$row = array_merge( $row, array_values( $counts ) );
		array_push(
			$row,
			(int) $booking['total_people'],
			(int) $booking['counted_people'],
			SEB_Booking::total_price( $event_id, $booking['quantities'] )
		);

		foreach ( SEB_Booking::COLUMNS as $column ) {
			$row[] = (string) $booking[ $column ];
		}

		$answers = array_fill_keys( array_keys( $columns['extras'] ), '' );
		foreach ( $booking['extra_fields'] as $extra ) {
			$key = (string) ( $extra['key'] ?? '' );
			if ( isset( $answers[ $key ] ) ) {
				$answers[ $key ] = SEB_Booking::extra_value( $extra );
			}
		}
		$row = array_merge( $row, array_values( $answers ) );

		array_push( $row, (string) $booking['created_at'], (string) $booking['approved_at'] );

		return $row;
	}

	/**
	 * Rows as a CSV file for spreadsheets: UTF-8 with a byte order mark, CRLF line ends.
	 *
	 * @param array<int, array<int, string|int>> $rows Rows.
	 * @return string
	 */
	public static function csv( array $rows ): string {
		return "\xEF\xBB\xBF" . implode( '', array_map( array( __CLASS__, 'line' ), $rows ) );
	}

	/**
	 * One CSV line, ending with CRLF. Text that a spreadsheet would run as a formula gets a leading
	 * apostrophe.
	 *
	 * @param array<int, string|int> $row Cells.
	 * @return string
	 */
	public static function line( array $row ): string {
		return implode( ',', array_map( array( __CLASS__, 'cell' ), $row ) ) . "\r\n";
	}

	/**
	 * One CSV cell.
	 *
	 * @param string|int $value Value.
	 * @return string
	 */
	private static function cell( $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}

		if ( '' !== $value && false !== strpos( "=+-@\t\r\n", $value[0] ) ) {
			$value = "'" . $value;
		}
		if ( false !== strpbrk( $value, ",\"\r\n" ) ) {
			$value = '"' . str_replace( '"', '""', $value ) . '"';
		}

		return $value;
	}
}
