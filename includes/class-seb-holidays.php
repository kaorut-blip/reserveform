<?php
/**
 * Public holidays: CSV import, single add and delete.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes rows of seb_holidays.
 */
final class SEB_Holidays {

	/**
	 * Largest CSV accepted, in bytes.
	 */
	const MAX_FILE_BYTES = 1048576;

	/**
	 * Longest holiday name stored.
	 */
	const MAX_NAME_LENGTH = 100;

	/**
	 * Parses holiday CSV content ("date,name" per line; Shift_JIS or UTF-8).
	 *
	 * Lines whose first column is not a date (such as the header) are skipped silently.
	 * Lines with a date but no valid name, or with an impossible date, are reported.
	 *
	 * @param string $content File content.
	 * @return array{holidays: array<string, string>, errors: int[]}|WP_Error Names keyed by Y-m-d and
	 *                                                                        1-based line numbers that could not be read,
	 *                                                                        or an error (code: encoding).
	 */
	public static function parse_csv( string $content ) {
		$content = self::to_utf8( $content );
		if ( null === $content ) {
			return new WP_Error( 'encoding' );
		}

		$holidays = array();
		$errors   = array();
		$lines    = preg_split( '/\r\n|\r|\n/', $content );

		foreach ( $lines as $index => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}

			$columns = str_getcsv( $line, ',', '"', '' );
			$first   = trim( (string) ( $columns[0] ?? '' ) );

			if ( ! preg_match( '#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', $first, $m ) ) {
				// Header or comment line.
				continue;
			}

			$date = sprintf( '%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3] );
			$name = self::clean_name( (string) ( $columns[1] ?? '' ) );

			if ( ! SEB_Schedule::parse_date( $date ) || '' === $name ) {
				$errors[] = $index + 1;
				continue;
			}

			$holidays[ $date ] = $name;
		}

		ksort( $holidays );

		return array(
			'holidays' => $holidays,
			'errors'   => $errors,
		);
	}

	/**
	 * Replaces the holidays of every year that appears in $holidays.
	 *
	 * @param array<string, string> $holidays Names keyed by Y-m-d.
	 * @return array{count: int, first_year: int, last_year: int}|WP_Error Error code `empty` if there is nothing to import.
	 */
	public static function import( array $holidays ) {
		global $wpdb;

		if ( array() === $holidays ) {
			return new WP_Error( 'empty' );
		}

		$table = SEB_Install::table_name( 'holidays' );
		$years = array();
		foreach ( array_keys( $holidays ) as $date ) {
			$years[ (int) substr( $date, 0, 4 ) ] = true;
		}
		$years = array_keys( $years );
		sort( $years );

		foreach ( $years as $year ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE holiday_date BETWEEN %s AND %s', $table, $year . '-01-01', $year . '-12-31' ) );
		}

		$count = 0;
		foreach ( $holidays as $date => $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$saved = $wpdb->replace(
				$table,
				array(
					'holiday_date' => $date,
					'name'         => $name,
				)
			);
			if ( false !== $saved ) {
				++$count;
			}
		}

		return array(
			'count'      => $count,
			'first_year' => (int) reset( $years ),
			'last_year'  => (int) end( $years ),
		);
	}

	/**
	 * Holidays of one year.
	 *
	 * @param int $year Year.
	 * @return array<string, string> Names keyed by Y-m-d, sorted by date.
	 */
	public static function get_year( int $year ): array {
		$names = SEB_Closures::get_holiday_names( sprintf( '%04d-01-01', $year ), sprintf( '%04d-12-31', $year ) );
		ksort( $names );

		return $names;
	}

	/**
	 * Years that have holidays, newest first.
	 *
	 * @return int[]
	 */
	public static function get_years(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$years = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT YEAR(holiday_date) AS y FROM %i ORDER BY y DESC', SEB_Install::table_name( 'holidays' ) ) );

		return array_map( 'intval', (array) $years );
	}

	/**
	 * Adds or renames one holiday.
	 *
	 * @param string $date Date, Y-m-d.
	 * @param string $name Name.
	 * @return true|WP_Error Error code: date or name.
	 */
	public static function add( string $date, string $name ) {
		global $wpdb;

		if ( ! SEB_Schedule::parse_date( $date ) ) {
			return new WP_Error( 'date' );
		}
		$name = self::clean_name( $name );
		if ( '' === $name ) {
			return new WP_Error( 'name' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$wpdb->replace(
			SEB_Install::table_name( 'holidays' ),
			array(
				'holiday_date' => $date,
				'name'         => $name,
			)
		);

		return true;
	}

	/**
	 * Deletes one holiday.
	 *
	 * @param string $date Date, Y-m-d.
	 * @return bool True if a holiday was deleted.
	 */
	public static function delete( string $date ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		return (bool) $wpdb->delete( SEB_Install::table_name( 'holidays' ), array( 'holiday_date' => $date ), array( '%s' ) );
	}

	/**
	 * Converts content to UTF-8 (from Shift_JIS when needed) and removes a BOM.
	 *
	 * @param string $content Raw content.
	 * @return string|null Null if the content is not UTF-8 and cannot be converted.
	 */
	private static function to_utf8( string $content ): ?string {
		if ( 0 === strncmp( $content, "\xEF\xBB\xBF", 3 ) ) {
			$content = substr( $content, 3 );
		}

		if ( preg_match( '//u', $content ) ) {
			return $content;
		}

		if ( ! function_exists( 'mb_convert_encoding' ) ) {
			return null;
		}

		$converted = mb_convert_encoding( $content, 'UTF-8', 'SJIS-win' );

		return ( is_string( $converted ) && preg_match( '//u', $converted ) ) ? $converted : null;
	}

	/**
	 * Sanitizes a holiday name and limits its length.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private static function clean_name( string $name ): string {
		$name = sanitize_text_field( $name );

		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::MAX_NAME_LENGTH ) : substr( $name, 0, self::MAX_NAME_LENGTH );
	}
}
