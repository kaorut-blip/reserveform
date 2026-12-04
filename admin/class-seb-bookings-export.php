<?php
/**
 * CSV download of the bookings list.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Downloads every booking that matches the filters of the bookings list, as CSV.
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
		$csv     = self::csv( self::rows( SEB_Booking_Query::find_all( $filters, $orderby, $order ) ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file, not HTML.
		echo $csv;
		exit;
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
	 * People are counted in one column per category name, so categories with the same name in
	 * different events share a column. Other form answers have one column per field.
	 *
	 * @param array<int, array<string, mixed>> $bookings Bookings, as SEB_Booking::get() returns them.
	 * @return array<int, array<int, string|int>>
	 */
	public static function rows( array $bookings ): array {
		$fields     = SEB_Form_Fields::get_fields();
		$statuses   = SEB_Booking_Query::status_labels();
		$categories = array();
		$people     = array();
		$extras     = array();

		// Columns, in the order of each event's categories and of the current form.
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
		}
		foreach ( $fields as $key => $field ) {
			if ( ! in_array( $key, SEB_Booking::COLUMNS, true ) ) {
				$extras[ $key ] = $field['label'];
			}
		}
		$used = array();
		foreach ( $bookings as $booking ) {
			foreach ( $booking['extra_fields'] as $extra ) {
				$key          = (string) ( $extra['key'] ?? '' );
				$used[ $key ] = true;
				if ( ! isset( $extras[ $key ] ) ) {
					// A field removed from the form: named as it was when the booking was made.
					$extras[ $key ] = (string) ( $extra['label'] ?? $key );
				}
			}
		}
		$extras = array_intersect_key( $extras, $used );

		$header = array(
			__( 'Booking number', 'simple-event-booking' ),
			__( 'Status', 'simple-event-booking' ),
			__( 'Event', 'simple-event-booking' ),
			__( 'Date', 'simple-event-booking' ),
			__( 'Start time', 'simple-event-booking' ),
		);
		$header = array_merge( $header, array_map( 'strval', array_keys( $people ) ) );
		array_push(
			$header,
			__( 'Total people', 'simple-event-booking' ),
			__( 'People counted toward capacity', 'simple-event-booking' ),
			__( 'Price', 'simple-event-booking' )
		);
		foreach ( SEB_Booking::COLUMNS as $column ) {
			$header[] = $fields[ $column ]['label'] ?? $column;
		}
		$header = array_merge( $header, array_values( $extras ) );
		array_push( $header, __( 'Received', 'simple-event-booking' ), __( 'Approved at', 'simple-event-booking' ) );

		$rows = array( $header );
		foreach ( $bookings as $booking ) {
			$event_id = (int) $booking['event_id'];
			$row      = array(
				(string) $booking['booking_number'],
				$statuses[ $booking['status'] ] ?? (string) $booking['status'],
				SEB_Rest::plain_title( $event_id ),
				(string) $booking['event_date'],
				(string) $booking['start_time'],
			);

			$counts = array_fill_keys( array_keys( $people ), '' );
			foreach ( $booking['quantities'] as $key => $quantity ) {
				$label            = $categories[ $event_id ][ $key ] ?? (string) $key;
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

			$answers = array_fill_keys( array_keys( $extras ), '' );
			foreach ( $booking['extra_fields'] as $extra ) {
				$key   = (string) ( $extra['key'] ?? '' );
				$value = (string) ( $extra['value'] ?? '' );
				if ( 'checkbox' === ( $fields[ $key ]['type'] ?? '' ) ) {
					$value = '' === $value ? __( 'No', 'simple-event-booking' ) : __( 'Yes', 'simple-event-booking' );
				}
				$answers[ $key ] = $value;
			}
			$row = array_merge( $row, array_values( $answers ) );

			array_push( $row, (string) $booking['created_at'], (string) $booking['approved_at'] );
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Rows as a CSV file for spreadsheets: UTF-8 with a byte order mark, CRLF line ends.
	 *
	 * Text that a spreadsheet would run as a formula gets a leading apostrophe.
	 *
	 * @param array<int, array<int, string|int>> $rows Rows.
	 * @return string
	 */
	public static function csv( array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cells[] = self::cell( $cell );
			}
			$lines[] = implode( ',', $cells );
		}

		return "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n";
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
