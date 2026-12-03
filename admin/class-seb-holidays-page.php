<?php
/**
 * Admin screen: public holiday list and CSV import.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Booking Events → Holidays" screen for administrators.
 */
final class SEB_Holidays_Page {

	/**
	 * Menu slug.
	 */
	const SLUG = 'seb-holidays';

	/**
	 * Capability: holidays are part of the settings, so administrators only.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Form action (admin-post.php) and nonce action for the CSV import.
	 */
	const IMPORT_ACTION = 'seb_import_holidays';

	/**
	 * Form action (admin-post.php) and nonce action for adding one holiday.
	 */
	const ADD_ACTION = 'seb_add_holiday';

	/**
	 * Form action (admin-post.php) and nonce action for deleting one holiday.
	 */
	const DELETE_ACTION = 'seb_delete_holiday';

	/**
	 * File field name.
	 */
	const FILE_FIELD = 'holiday_csv';

	/**
	 * Hooks the menu and form handlers.
	 *
	 * @return void
	 */
	public static function init() {
		// Listed after the Closures screen.
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_' . self::ADD_ACTION, array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_' . self::DELETE_ACTION, array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * Adds the Holidays screen under "Booking Events".
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_submenu_page(
			SEB_Event_Type::MENU_SLUG,
			__( 'Holidays', 'simple-event-booking' ),
			__( 'Holidays', 'simple-event-booking' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
		$year    = isset( $_GET['year'] ) ? absint( $_GET['year'] ) : 0;
		$message = isset( $_GET['seb_message'] ) ? sanitize_key( wp_unslash( $_GET['seb_message'] ) ) : '';
		$details = array(
			'count'   => isset( $_GET['seb_count'] ) ? absint( $_GET['seb_count'] ) : 0,
			'from'    => isset( $_GET['seb_from'] ) ? absint( $_GET['seb_from'] ) : 0,
			'to'      => isset( $_GET['seb_to'] ) ? absint( $_GET['seb_to'] ) : 0,
			'skipped' => isset( $_GET['seb_skipped'] ) ? absint( $_GET['seb_skipped'] ) : 0,
			'lines'   => isset( $_GET['seb_lines'] ) ? preg_replace( '/[^0-9,]/', '', sanitize_text_field( wp_unslash( $_GET['seb_lines'] ) ) ) : '',
			'date'    => isset( $_GET['seb_date'] ) ? sanitize_text_field( wp_unslash( $_GET['seb_date'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$years = SEB_Holidays::get_years();
		if ( $year < 1900 || $year > 2999 ) {
			$year = (int) wp_date( 'Y' );
		}
		if ( ! in_array( $year, $years, true ) ) {
			$years[] = $year;
			rsort( $years );
		}
		$holidays = SEB_Holidays::get_year( $year );
		?>
		<div class="wrap seb-holidays-page">
			<h1><?php esc_html_e( 'Holidays', 'simple-event-booking' ); ?></h1>
			<p><?php esc_html_e( 'Public holidays are used by schedule rules and closures that include "Holiday".', 'simple-event-booking' ); ?></p>

			<?php self::render_messages( $message, $details ); ?>

			<h2><?php esc_html_e( 'Import a CSV file', 'simple-event-booking' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::IMPORT_ACTION ); ?>">
				<?php wp_nonce_field( self::IMPORT_ACTION ); ?>
				<p>
					<label for="seb-holiday-csv"><?php esc_html_e( 'CSV file', 'simple-event-booking' ); ?></label>
					<input type="file" id="seb-holiday-csv" name="<?php echo esc_attr( self::FILE_FIELD ); ?>" accept=".csv,text/csv" required>
				</p>
				<p class="description">
					<?php esc_html_e( 'One holiday per line: date, name (for example the holiday CSV published by the Cabinet Office of Japan, syukujitsu.csv). Shift_JIS and UTF-8 are supported, up to 1 MB.', 'simple-event-booking' ); ?><br>
					<?php esc_html_e( 'For every year contained in the file, the holidays of that year are replaced by the file. Other years are not changed.', 'simple-event-booking' ); ?>
				</p>
				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Import', 'simple-event-booking' ); ?></button></p>
			</form>

			<h2><?php esc_html_e( 'Holiday list', 'simple-event-booking' ); ?></h2>
			<form method="get">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( SEB_Event_Type::POST_TYPE ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="seb-holiday-year"><?php esc_html_e( 'Year', 'simple-event-booking' ); ?></label>
				<select id="seb-holiday-year" name="year">
					<?php foreach ( $years as $option ) : ?>
						<option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $option, $year ); ?>><?php echo esc_html( (string) $option ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'simple-event-booking' ); ?></button>
			</form>

			<?php if ( array() === $holidays ) : ?>
				<p><?php esc_html_e( 'No holidays are registered for this year.', 'simple-event-booking' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::DELETE_ACTION ); ?>">
					<?php wp_nonce_field( self::DELETE_ACTION ); ?>
					<table class="widefat striped seb-holidays">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Date', 'simple-event-booking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Name', 'simple-event-booking' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-event-booking' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $holidays as $date => $name ) : ?>
								<tr>
									<td><?php echo esc_html( self::format_date( $date ) ); ?></td>
									<td><?php echo esc_html( $name ); ?></td>
									<td>
										<button type="submit" class="button-link button-link-delete" name="date" value="<?php echo esc_attr( $date ); ?>">
											<?php esc_html_e( 'Delete', 'simple-event-booking' ); ?>
											<span class="screen-reader-text"><?php echo esc_html( $name ); ?></span>
										</button>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Add or rename a holiday', 'simple-event-booking' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ADD_ACTION ); ?>">
				<?php wp_nonce_field( self::ADD_ACTION ); ?>
				<p>
					<label for="seb-holiday-date"><?php esc_html_e( 'Date', 'simple-event-booking' ); ?></label>
					<input type="date" id="seb-holiday-date" name="date" required>
					<label for="seb-holiday-name"><?php esc_html_e( 'Name', 'simple-event-booking' ); ?></label>
					<input type="text" id="seb-holiday-name" name="name" class="regular-text" maxlength="<?php echo esc_attr( (string) SEB_Holidays::MAX_NAME_LENGTH ); ?>" required>
					<button type="submit" class="button"><?php esc_html_e( 'Save', 'simple-event-booking' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the result messages of the last action.
	 *
	 * @param string                    $code    Message code.
	 * @param array<string, int|string> $details Details from the redirect.
	 * @return void
	 */
	private static function render_messages( string $code, array $details ) {
		foreach ( self::messages( $code, $details ) as $message ) {
			?>
			<div class="notice notice-<?php echo esc_attr( $message['type'] ); ?> is-dismissible"><p><?php echo esc_html( $message['text'] ); ?></p></div>
			<?php
		}
	}

	/**
	 * Messages for a result code.
	 *
	 * @param string                    $code    Message code.
	 * @param array<string, int|string> $details Details: count, from, to, skipped, lines, date.
	 * @return array<int, array{type: string, text: string}>
	 */
	public static function messages( string $code, array $details ): array {
		$date = self::format_date( (string) ( $details['date'] ?? '' ) );

		switch ( $code ) {
			case 'imported':
				$count    = (int) ( $details['count'] ?? 0 );
				$messages = array(
					array(
						'type' => 'success',
						'text' => sprintf(
							/* translators: 1: number of holidays, 2: first year, 3: last year */
							_n( 'Imported %1$d holiday for %2$d-%3$d.', 'Imported %1$d holidays for %2$d-%3$d.', $count, 'simple-event-booking' ),
							$count,
							(int) ( $details['from'] ?? 0 ),
							(int) ( $details['to'] ?? 0 )
						),
					),
				);

				$skipped = (int) ( $details['skipped'] ?? 0 );
				if ( $skipped > 0 ) {
					$messages[] = array(
						'type' => 'warning',
						'text' => sprintf(
							/* translators: 1: number of lines, 2: line numbers such as "3,7" */
							_n( 'Skipped %1$d line that could not be read (line %2$s).', 'Skipped %1$d lines that could not be read (lines %2$s).', $skipped, 'simple-event-booking' ),
							$skipped,
							(string) ( $details['lines'] ?? '' )
						),
					);
				}
				return $messages;
			case 'added':
				/* translators: %s: date */
				return array( self::message( 'success', sprintf( __( 'The holiday on %s was saved.', 'simple-event-booking' ), $date ) ) );
			case 'deleted':
				/* translators: %s: date */
				return array( self::message( 'success', sprintf( __( 'The holiday on %s was deleted.', 'simple-event-booking' ), $date ) ) );
			case 'not_found':
				return array( self::message( 'error', __( 'That holiday was not found.', 'simple-event-booking' ) ) );
			case 'error_encoding':
				return array( self::message( 'error', __( 'The file could not be read. Save it as a Shift_JIS or UTF-8 CSV file.', 'simple-event-booking' ) ) );
			case 'error_empty':
				return array( self::message( 'error', __( 'No holidays were found in the file. Nothing was changed.', 'simple-event-booking' ) ) );
			case 'error_no_file':
				return array( self::message( 'error', __( 'Choose a CSV file.', 'simple-event-booking' ) ) );
			case 'error_too_large':
				return array( self::message( 'error', __( 'The file is too large. Files up to 1 MB can be imported.', 'simple-event-booking' ) ) );
			case 'error_type':
				return array( self::message( 'error', __( 'Choose a file with the .csv extension.', 'simple-event-booking' ) ) );
			case 'error_upload':
				return array( self::message( 'error', __( 'The file could not be uploaded. Please try again.', 'simple-event-booking' ) ) );
			case 'error_date':
				return array( self::message( 'error', __( 'Enter a valid date.', 'simple-event-booking' ) ) );
			case 'error_name':
				return array( self::message( 'error', __( 'Enter a name.', 'simple-event-booking' ) ) );
		}

		return array();
	}

	/**
	 * Handles the CSV upload.
	 *
	 * @return void
	 */
	public static function handle_import() {
		self::verify_request( self::IMPORT_ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Nonce verified in verify_request(); the upload is checked in read_upload() and its content parsed and sanitized in SEB_Holidays.
		$file    = isset( $_FILES[ self::FILE_FIELD ] ) && is_array( $_FILES[ self::FILE_FIELD ] ) ? $_FILES[ self::FILE_FIELD ] : array();
		$content = self::read_upload( $file );
		$args    = is_wp_error( $content )
			? array( 'seb_message' => 'error_' . $content->get_error_code() )
			: self::process_import( $content );

		self::redirect( $args );
	}

	/**
	 * Handles adding one holiday.
	 *
	 * @return void
	 */
	public static function handle_add() {
		self::verify_request( self::ADD_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_add().
		self::redirect( self::process_add( wp_unslash( $_POST ) ) );
	}

	/**
	 * Handles deleting one holiday.
	 *
	 * @return void
	 */
	public static function handle_delete() {
		self::verify_request( self::DELETE_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_delete().
		self::redirect( self::process_delete( wp_unslash( $_POST ) ) );
	}

	/**
	 * Stops the request unless the user is an administrator and the nonce is valid.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	public static function verify_request( string $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change holidays.', 'simple-event-booking' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Checks an uploaded file and returns its content.
	 *
	 * @param array<string, mixed> $file   Entry of $_FILES.
	 * @param bool                 $strict Whether to require a real HTTP upload (false only in tests).
	 * @return string|WP_Error Error code: no_file, upload, too_large, type.
	 */
	public static function read_upload( array $file, bool $strict = true ) {
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return new WP_Error( 'no_file' );
		}
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error || (int) ( $file['size'] ?? 0 ) > SEB_Holidays::MAX_FILE_BYTES ) {
			return new WP_Error( 'too_large' );
		}
		if ( UPLOAD_ERR_OK !== $error ) {
			return new WP_Error( 'upload' );
		}
		if ( 'csv' !== strtolower( pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'type' );
		}

		$path = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $path || ( $strict && ! is_uploaded_file( $path ) ) || ! is_readable( $path ) ) {
			return new WP_Error( 'upload' );
		}
		if ( filesize( $path ) > SEB_Holidays::MAX_FILE_BYTES ) {
			return new WP_Error( 'too_large' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary upload, not a URL.
		$content = file_get_contents( $path );

		return false === $content ? new WP_Error( 'upload' ) : $content;
	}

	/**
	 * Imports CSV content. Permission and nonce must already be checked.
	 *
	 * @param string $content File content.
	 * @return array<string, int|string> Query arguments for the redirect.
	 */
	public static function process_import( string $content ): array {
		$parsed = SEB_Holidays::parse_csv( $content );
		if ( is_wp_error( $parsed ) ) {
			return array( 'seb_message' => 'error_' . $parsed->get_error_code() );
		}

		$result = SEB_Holidays::import( $parsed['holidays'] );
		if ( is_wp_error( $result ) ) {
			return array( 'seb_message' => 'error_' . $result->get_error_code() );
		}

		return array(
			'seb_message' => 'imported',
			'seb_count'   => $result['count'],
			'seb_from'    => $result['first_year'],
			'seb_to'      => $result['last_year'],
			'seb_skipped' => count( $parsed['errors'] ),
			'seb_lines'   => implode( ',', array_slice( $parsed['errors'], 0, 5 ) ),
			'year'        => $result['last_year'],
		);
	}

	/**
	 * Adds one holiday from (unslashed) form data. Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: date, name.
	 * @return array<string, int|string> Query arguments for the redirect.
	 */
	public static function process_add( array $request ): array {
		$date   = sanitize_text_field( (string) ( $request['date'] ?? '' ) );
		$result = SEB_Holidays::add( $date, (string) ( $request['name'] ?? '' ) );

		if ( is_wp_error( $result ) ) {
			return array( 'seb_message' => 'error_' . $result->get_error_code() );
		}

		return array(
			'seb_message' => 'added',
			'seb_date'    => $date,
			'year'        => (int) substr( $date, 0, 4 ),
		);
	}

	/**
	 * Deletes one holiday from (unslashed) form data. Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: date.
	 * @return array<string, int|string> Query arguments for the redirect.
	 */
	public static function process_delete( array $request ): array {
		$date = sanitize_text_field( (string) ( $request['date'] ?? '' ) );
		if ( ! SEB_Schedule::parse_date( $date ) || ! SEB_Holidays::delete( $date ) ) {
			return array( 'seb_message' => 'not_found' );
		}

		return array(
			'seb_message' => 'deleted',
			'seb_date'    => $date,
			'year'        => (int) substr( $date, 0, 4 ),
		);
	}

	/**
	 * Formats a Y-m-d date with the site's date format, or returns '' if invalid.
	 *
	 * @param string $date Date.
	 * @return string
	 */
	private static function format_date( string $date ): string {
		$day = SEB_Schedule::parse_date( $date );

		return $day ? wp_date( get_option( 'date_format' ) . ' (D)', $day->getTimestamp() ) : '';
	}

	/**
	 * A message entry.
	 *
	 * @param string $type notice type (success, warning, error).
	 * @param string $text Text.
	 * @return array{type: string, text: string}
	 */
	private static function message( string $type, string $text ): array {
		return array(
			'type' => $type,
			'text' => $text,
		);
	}

	/**
	 * Redirects back to the screen and stops.
	 *
	 * @param array<string, int|string> $args Query arguments.
	 * @return void
	 */
	private static function redirect( array $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG ) ) );
		exit;
	}
}
