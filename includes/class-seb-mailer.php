<?php
/**
 * Booking emails: templates, sending and the mail log.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds booking emails from the templates and sends them with wp_mail().
 *
 * Every sent or failed email is written to the mail log, one row per recipient.
 */
final class SEB_Mailer {

	/**
	 * Option with the saved templates.
	 */
	const OPTION = SEB_Data_Registry::OPTIONS['mail_templates'];

	/**
	 * Kinds of email. SHOP_TYPES go to the shop; the others go to the customer.
	 */
	const TYPES = array( 'received', 'notify', 'pending', 'approved', 'changed', 'reminder', 'declined', 'cancelled' );

	/**
	 * Kinds of email sent to the shop's notification addresses: the new booking, and the booking
	 * still pending after a day (sent by SEB_Cron).
	 */
	const SHOP_TYPES = array( 'notify', 'pending' );

	/**
	 * Longest subject.
	 */
	const MAX_SUBJECT = 200;

	/**
	 * Longest body.
	 */
	const MAX_BODY = 10000;

	/**
	 * Hooks the emails sent when a booking is made.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'seb_booking_created', array( __CLASS__, 'send_new_booking' ) );
	}

	/**
	 * Sends the "received" email to the customer and the notification to the shop.
	 *
	 * @param int $booking_id Booking ID.
	 * @return void
	 */
	public static function send_new_booking( $booking_id ) {
		self::send( (int) $booking_id, 'received' );
		self::send( (int) $booking_id, 'notify' );
	}

	/**
	 * Names of the kinds of email.
	 *
	 * @return array<string, string>
	 */
	public static function type_labels(): array {
		return array(
			'received'  => __( 'Booking received (to the customer)', 'simple-event-booking' ),
			'notify'    => __( 'New booking (to the shop)', 'simple-event-booking' ),
			'pending'   => __( 'Booking still pending (to the shop)', 'simple-event-booking' ),
			'approved'  => __( 'Booking confirmed (to the customer)', 'simple-event-booking' ),
			'changed'   => __( 'Booking changed (to the customer)', 'simple-event-booking' ),
			'reminder'  => __( 'Reminder the day before (to the customer)', 'simple-event-booking' ),
			'declined'  => __( 'Booking declined (to the customer)', 'simple-event-booking' ),
			'cancelled' => __( 'Booking cancelled (to the customer)', 'simple-event-booking' ),
		);
	}

	/**
	 * Placeholders: key => name in the site language. Both {key} and {name} work in templates.
	 *
	 * @return array<string, string>
	 */
	public static function placeholders(): array {
		return array(
			'name'       => _x( 'name', 'mail placeholder', 'simple-event-booking' ),
			'event'      => _x( 'event', 'mail placeholder', 'simple-event-booking' ),
			'date'       => _x( 'date', 'mail placeholder', 'simple-event-booking' ),
			'time'       => _x( 'time', 'mail placeholder', 'simple-event-booking' ),
			'people'     => _x( 'people', 'mail placeholder', 'simple-event-booking' ),
			'price'      => _x( 'price', 'mail placeholder', 'simple-event-booking' ),
			'number'     => _x( 'number', 'mail placeholder', 'simple-event-booking' ),
			'shop'       => _x( 'shop', 'mail placeholder', 'simple-event-booking' ),
			'shop_phone' => _x( 'shop_phone', 'mail placeholder', 'simple-event-booking' ),
			'message'    => _x( 'message', 'mail placeholder', 'simple-event-booking' ),
			'details'    => _x( 'details', 'mail placeholder', 'simple-event-booking' ),
			'duration'   => _x( 'duration', 'mail placeholder', 'simple-event-booking' ),
			'notes'      => _x( 'notes', 'mail placeholder', 'simple-event-booking' ),
			'admin_link' => _x( 'admin_link', 'mail placeholder', 'simple-event-booking' ),
		);
	}

	/**
	 * What each placeholder is replaced with.
	 *
	 * @return array<string, string>
	 */
	public static function placeholder_descriptions(): array {
		return array(
			'name'       => __( 'Customer name', 'simple-event-booking' ),
			'event'      => __( 'Event name', 'simple-event-booking' ),
			'date'       => __( 'Date', 'simple-event-booking' ),
			'time'       => __( 'Start time', 'simple-event-booking' ),
			'people'     => __( 'Number of people per category', 'simple-event-booking' ),
			'price'      => __( 'Total price', 'simple-event-booking' ),
			'number'     => __( 'Booking number', 'simple-event-booking' ),
			'shop'       => __( 'Shop name', 'simple-event-booking' ),
			'shop_phone' => __( 'Shop phone number', 'simple-event-booking' ),
			'message'    => __( 'Message written by staff when approving, declining, cancelling or changing a booking', 'simple-event-booking' ),
			'details'    => __( 'Everything the customer entered, one item per line', 'simple-event-booking' ),
			'duration'   => __( 'Duration of the event', 'simple-event-booking' ),
			'notes'      => __( 'Notes of the event', 'simple-event-booking' ),
			'admin_link' => __( 'Link to the booking in the admin screen (only in emails to the shop, empty in emails to customers; staff must log in)', 'simple-event-booking' ),
		);
	}

	/**
	 * Placeholder as written in a template, such as "{name}" in the site language.
	 *
	 * @param string $key Placeholder key.
	 * @return string
	 */
	public static function tag( string $key ): string {
		return '{' . self::placeholders()[ $key ] . '}';
	}

	/**
	 * Initial templates in the site language. Provisional wording.
	 *
	 * @return array<string, array{subject: string, body: string}>
	 */
	public static function default_templates(): array {
		return array(
			'received'  => array(
				'subject' => __( '[{shop}] We have received your booking request (No. {number})', 'simple-event-booking' ),
				'body'    => __( "Dear {name},\n\nThank you for your booking request.\nYour booking is not confirmed yet. We will email you again after checking it.\n\nBooking number: {number}\nEvent: {event}\nDate: {date} {time}\nPeople: {people}\nPrice: {price}\n\nIf you have any questions, please call {shop} at {shop_phone}.\n\n{shop}", 'simple-event-booking' ),
			),
			'notify'    => array(
				'subject' => __( 'New booking: {event} {date} {time} (No. {number})', 'simple-event-booking' ),
				'body'    => __( "A new booking has been received.\nPlease approve or decline it in the admin screen.\n\nBooking number: {number}\n{details}", 'simple-event-booking' ),
			),
			'pending'   => array(
				'subject' => __( 'Still pending after 24 hours: {event} {date} {time} (No. {number})', 'simple-event-booking' ),
				'body'    => __( "This booking has been waiting for approval for more than 24 hours.\nPlease approve or decline it, so that the customer is not left waiting.\n\n{admin_link}\n\nBooking number: {number}\n{details}", 'simple-event-booking' ),
			),
			'approved'  => array(
				'subject' => __( '[{shop}] Your booking is confirmed (No. {number})', 'simple-event-booking' ),
				'body'    => __( "Dear {name},\n\nYour booking is confirmed. We look forward to seeing you.\n\n{message}\n\nBooking number: {number}\nEvent: {event}\nDate: {date} {time}\nDuration: {duration}\nPeople: {people}\nPrice: {price}\n\n{notes}\n\nTo cancel or change your booking, please call us.\n{shop}  Phone: {shop_phone}", 'simple-event-booking' ),
			),
			'changed'   => array(
				'subject' => __( '[{shop}] Your booking has been changed (No. {number})', 'simple-event-booking' ),
				'body'    => __( "Dear {name},\n\nWe have changed your booking as follows.\n\n{message}\n\nBooking number: {number}\nEvent: {event}\nDate: {date} {time}\nDuration: {duration}\nPeople: {people}\nPrice: {price}\n\n{notes}\n\nTo cancel or change your booking, please call us.\n{shop}  Phone: {shop_phone}", 'simple-event-booking' ),
			),
			'reminder'  => array(
				'subject' => __( '[{shop}] Reminder: your booking tomorrow (No. {number})', 'simple-event-booking' ),
				'body'    => __( "Dear {name},\n\nThank you for your booking. This is a reminder that your booking is tomorrow.\n\nBooking number: {number}\nEvent: {event}\nDate: {date} {time}\nDuration: {duration}\nPeople: {people}\nPrice: {price}\n\n{notes}\n\nTo cancel or change your booking, please call us.\n{shop}  Phone: {shop_phone}", 'simple-event-booking' ),
			),
			'declined'  => array(
				'subject' => __( '[{shop}] We could not accept your booking (No. {number})', 'simple-event-booking' ),
				'body'    => __( "Dear {name},\n\nThank you for your booking request.\nWe are sorry, but we could not accept this booking.\n\n{message}\n\nBooking number: {number}\nEvent: {event}\nDate: {date} {time}\n\nIf you have any questions, please call {shop} at {shop_phone}.\n\n{shop}", 'simple-event-booking' ),
			),
			'cancelled' => array(
				'subject' => __( '[{shop}] Your booking has been cancelled (No. {number})', 'simple-event-booking' ),
				'body'    => __( "Dear {name},\n\nWe have cancelled the following booking.\n\n{message}\n\nBooking number: {number}\nEvent: {event}\nDate: {date} {time}\n\nWe hope to see you another time.\n{shop}  Phone: {shop_phone}", 'simple-event-booking' ),
			),
		);
	}

	/**
	 * Templates to use: the saved ones, or the initial ones.
	 *
	 * @return array<string, array{subject: string, body: string}>
	 */
	public static function get_templates(): array {
		$templates = self::default_templates();
		$saved     = get_option( self::OPTION );

		foreach ( self::TYPES as $type ) {
			$template = is_array( $saved ) ? ( $saved[ $type ] ?? null ) : null;
			if ( is_array( $template ) && is_string( $template['subject'] ?? null ) && is_string( $template['body'] ?? null ) ) {
				$templates[ $type ] = array(
					'subject' => $template['subject'],
					'body'    => $template['body'],
				);
			}
		}

		return $templates;
	}

	/**
	 * Validates and sanitizes raw (unslashed) templates.
	 *
	 * A template whose subject and body are both empty goes back to the initial wording (null).
	 * Templates with errors are left out, so the saved ones are kept.
	 *
	 * @param array<mixed> $raw Templates keyed by type, each with `subject` and `body`.
	 * @return array{templates: array<string, array{subject: string, body: string}|null>, errors: string[]}
	 *         Errors are "type-reason", such as "approved-phone".
	 */
	public static function sanitize_templates( array $raw ): array {
		$templates = array();
		$errors    = array();

		foreach ( self::TYPES as $type ) {
			$row     = is_array( $raw[ $type ] ?? null ) ? $raw[ $type ] : array();
			$subject = sanitize_text_field( (string) ( $row['subject'] ?? '' ) );
			$body    = trim( sanitize_textarea_field( (string) ( $row['body'] ?? '' ) ) );

			if ( '' === $subject && '' === $body ) {
				$templates[ $type ] = null;
				continue;
			}

			$error = '';
			if ( '' === $subject || mb_strlen( $subject ) > self::MAX_SUBJECT ) {
				$error = 'subject';
			} elseif ( '' === $body || mb_strlen( $body ) > self::MAX_BODY ) {
				$error = 'body';
			} elseif ( 'approved' === $type && ! self::has_placeholder( $body, 'shop_phone' ) ) {
				// Customers cancel by phone, so the confirmation must tell them the number.
				$error = 'phone';
			}

			if ( '' !== $error ) {
				$errors[] = $type . '-' . $error;
			} else {
				$templates[ $type ] = array(
					'subject' => $subject,
					'body'    => $body,
				);
			}
		}

		return array(
			'templates' => $templates,
			'errors'    => $errors,
		);
	}

	/**
	 * Saves templates from sanitize_templates(). Types not given keep their saved template.
	 *
	 * @param array<string, array{subject: string, body: string}|null> $templates Templates; null means the initial wording.
	 * @return void
	 */
	public static function save_templates( array $templates ) {
		$saved = get_option( self::OPTION );
		$saved = is_array( $saved ) ? $saved : array();

		foreach ( $templates as $type => $template ) {
			if ( null === $template ) {
				unset( $saved[ $type ] );
			} else {
				$saved[ $type ] = $template;
			}
		}

		update_option( self::OPTION, array_intersect_key( $saved, array_flip( self::TYPES ) ), false );
	}

	/**
	 * Whether a text uses a placeholder, in either language.
	 *
	 * @param string $text Template text.
	 * @param string $key  Placeholder key.
	 * @return bool
	 */
	public static function has_placeholder( string $text, string $key ): bool {
		return str_contains( $text, '{' . $key . '}' ) || str_contains( $text, self::tag( $key ) );
	}

	/**
	 * Replaces the placeholders in a text.
	 *
	 * @param string                $text   Template text.
	 * @param array<string, string> $values Values keyed by placeholder key.
	 * @return string
	 */
	public static function merge( string $text, array $values ): string {
		$pairs = array();
		foreach ( self::placeholders() as $key => $name ) {
			$value                      = $values[ $key ] ?? '';
			$pairs[ '{' . $key . '}' ]  = $value;
			$pairs[ '{' . $name . '}' ] = $value;
		}

		$text = strtr( str_replace( "\r\n", "\n", $text ), $pairs );

		// An empty value such as {message} leaves blank lines behind.
		return trim( (string) preg_replace( "/\n[ \t]*\n(?:[ \t]*\n)+/", "\n\n", $text ) );
	}

	/**
	 * Values for the placeholders of a booking.
	 *
	 * The link to the admin screen is only for the shop: in emails to customers it is empty, even if
	 * a template has it.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @param string               $message Message written by staff.
	 * @param string               $type    Kind of email (see TYPES).
	 * @return array<string, string>
	 */
	public static function values( array $booking, string $message = '', string $type = '' ): array {
		$event = SEB_Event_Type::get_settings( $booking['event_id'] );

		return array(
			'name'       => (string) $booking['name'],
			'event'      => SEB_Rest::plain_title( $booking['event_id'] ),
			'date'       => SEB_Booking::format_date( (string) $booking['event_date'] ),
			'time'       => (string) $booking['start_time'],
			'people'     => SEB_Booking::format_people( $booking['event_id'], $booking['quantities'] ),
			'price'      => SEB_Booking::format_price( SEB_Booking::total_price( $booking['event_id'], $booking['quantities'] ) ),
			'number'     => (string) $booking['booking_number'],
			'shop'       => SEB_Settings::shop_name(),
			'shop_phone' => SEB_Settings::get()['shop_phone'],
			'message'    => trim( $message ),
			'details'    => self::details( $booking ),
			'duration'   => (string) $event['duration'],
			'notes'      => trim( (string) $event['notes'] ),
			'admin_link' => in_array( $type, self::SHOP_TYPES, true ) ? SEB_Bookings_Page::open_url( (int) $booking['id'] ) : '',
		);
	}

	/**
	 * Everything the customer entered, one "label: value" per line.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return string
	 */
	public static function details( array $booking ): string {
		$lines = array();
		foreach ( SEB_Booking::detail_rows( $booking ) as $row ) {
			// Answers may have several lines; indent the following ones.
			/* translators: 1: item such as "Full name", 2: answer. */
			$lines[] = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $row[0], str_replace( "\n", "\n  ", $row[1] ) );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Builds an email without sending it.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @param string               $type    Kind of email (see TYPES).
	 * @param string               $message Message written by staff.
	 * @return array{to: string[], subject: string, body: string, headers: string[]}
	 */
	public static function compose( array $booking, string $type, string $message = '' ): array {
		// Customers get emails in the site language, whatever language the staff member uses.
		return self::in_site_locale( static fn() => self::compose_in_current_locale( $booking, $type, $message ) );
	}

	/**
	 * Runs a function with the site language, then switches back.
	 *
	 * In the admin screens WordPress uses the language of the user, which may differ from the site.
	 *
	 * @param callable $callback Function to run.
	 * @return mixed What the function returns.
	 */
	public static function in_site_locale( callable $callback ) {
		$switched = switch_to_locale( get_locale() );
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Builds an email with the current language.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @param string               $type    Kind of email (see TYPES).
	 * @param string               $message Message written by staff.
	 * @return array{to: string[], subject: string, body: string, headers: string[]}
	 */
	private static function compose_in_current_locale( array $booking, string $type, string $message ): array {
		$template = self::get_templates()[ $type ];
		$values   = self::values( $booking, $message, $type );
		$headers  = array();

		if ( in_array( $type, self::SHOP_TYPES, true ) ) {
			$to = SEB_Settings::notify_to();
			if ( is_email( $booking['email'] ) ) {
				$headers[] = 'Reply-To: ' . $booking['email'];
			}
		} else {
			$to = array( (string) $booking['email'] );
		}

		return array(
			'to'      => $to,
			// Subjects are one line, even when a value had line breaks.
			'subject' => sanitize_text_field( self::merge( $template['subject'], $values ) ),
			'body'    => self::merge( $template['body'], $values ),
			'headers' => $headers,
		);
	}

	/**
	 * Sends an email about a booking and writes the result to the mail log.
	 *
	 * @param int           $booking_id Booking ID.
	 * @param string        $type       Kind of email (see TYPES).
	 * @param string        $message    Message written by staff.
	 * @param string[]|null $recipients Addresses to send to instead of the usual ones (for resending).
	 * @param array|null    $booking    The booking as it was saved (from SEB_Booking::get()), so that the
	 *                                  email tells what was saved even if the booking changed since.
	 *                                  Read again when not given.
	 * @return bool Whether every recipient was sent the email.
	 */
	public static function send( int $booking_id, string $type, string $message = '', ?array $recipients = null, ?array $booking = null ): bool {
		$booking = null !== $booking && (int) ( $booking['id'] ?? 0 ) === $booking_id ? $booking : SEB_Booking::get( $booking_id );
		if ( null === $booking || ! in_array( $type, self::TYPES, true ) ) {
			return false;
		}
		if ( SEB_Privacy::is_anonymized( $booking ) ) {
			// Nothing is sent or logged: the email would bring the personal data back.
			return false;
		}

		$mail     = self::compose( $booking, $type, $message );
		$settings = SEB_Settings::get();
		$from     = static fn( $value ) => '' !== $settings['from_email'] ? $settings['from_email'] : $value;
		$name     = static fn() => '' !== $settings['from_name'] ? $settings['from_name'] : SEB_Settings::shop_name();
		$error    = '';
		$catch    = static function ( $failure ) use ( &$error ) {
			$error = is_wp_error( $failure ) ? $failure->get_error_message() : '';
		};

		if ( null !== $recipients ) {
			$mail['to'] = $recipients;
		}

		// Only for these emails: removed again even if another plugin throws an exception while sending.
		add_filter( 'wp_mail_from', $from );
		add_filter( 'wp_mail_from_name', $name );
		add_action( 'wp_mail_failed', $catch );

		$all_sent = true;
		try {
			foreach ( $mail['to'] as $recipient ) {
				$error = '';
				$sent  = wp_mail( $recipient, $mail['subject'], $mail['body'], $mail['headers'] );
				self::log( $booking_id, $type, $recipient, $sent, $error, $message );
				$all_sent = $all_sent && $sent;
			}
		} finally {
			remove_filter( 'wp_mail_from', $from );
			remove_filter( 'wp_mail_from_name', $name );
			remove_action( 'wp_mail_failed', $catch );
		}

		return $all_sent;
	}

	/**
	 * Writes one row to the mail log.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $type       Kind of email.
	 * @param string $recipient  Email address.
	 * @param bool   $sent       Whether wp_mail() succeeded.
	 * @param string $error      Why it failed.
	 * @param string $message    Message written by staff, kept for resending.
	 * @return void
	 */
	private static function log( int $booking_id, string $type, string $recipient, bool $sent, string $error, string $message ) {
		global $wpdb;

		$row = array(
			'booking_id'    => $booking_id,
			'mail_type'     => $type,
			'recipient'     => $recipient,
			'result'        => $sent ? 'sent' : 'failed',
			'error_message' => $sent ? null : ( '' !== $error ? $error : __( 'The email could not be sent.', 'simple-event-booking' ) ),
			'message'       => '' !== trim( $message ) ? $message : null,
			'sent_at'       => ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d H:i:s' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		SEB_DB::run_private( static fn() => $wpdb->insert( SEB_Install::table_name( 'mail_log' ), $row ), 'mail_log_insert', $booking_id );
	}

	/**
	 * Mail log of a booking, oldest first.
	 *
	 * Each row gets `resent` (bool): true for a failed email that was later sent
	 * to the same address successfully; and `resendable` (bool): true for a failed email that was
	 * not resent yet and can be sent again now (see can_resend()).
	 *
	 * @param int                    $booking_id Booking ID.
	 * @param DateTimeImmutable|null $now        Current time (for tests).
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_log( int $booking_id, ?DateTimeImmutable $now = null ): array {
		global $wpdb;

		$booking = SEB_Booking::get( $booking_id );

		$table = SEB_Install::table_name( 'mail_log' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; the name is not user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d ORDER BY id", $booking_id ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['id']         = (int) $row['id'];
			$rows[ $index ]['resent']     = false;
			$rows[ $index ]['resendable'] = false;
			if ( 'failed' !== $row['result'] ) {
				continue;
			}
			foreach ( array_slice( $rows, $index + 1 ) as $later ) {
				if ( 'sent' === $later['result'] && $later['mail_type'] === $row['mail_type'] && $later['recipient'] === $row['recipient'] ) {
					$rows[ $index ]['resent'] = true;
					break;
				}
			}
			$rows[ $index ]['resendable'] = ! $rows[ $index ]['resent'] && self::can_resend( $row, $booking, $now );
		}

		return $rows;
	}

	/**
	 * Bookings that have an email that failed and was not sent again later.
	 *
	 * @param int[] $booking_ids Booking IDs to check.
	 * @return int[]
	 */
	public static function failed_booking_ids( array $booking_ids ): array {
		global $wpdb;

		$booking_ids = array_values( array_filter( array_map( 'intval', $booking_ids ) ) );
		if ( array() === $booking_ids ) {
			return array();
		}

		$table        = SEB_Install::table_name( 'mail_log' );
		$placeholders = implode( ',', array_fill( 0, count( $booking_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table; one %d per ID.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT f.booking_id FROM {$table} f
				WHERE f.result = 'failed' AND f.booking_id IN ({$placeholders})
				AND NOT EXISTS (
					SELECT 1 FROM {$table} s
					WHERE s.booking_id = f.booking_id AND s.mail_type = f.mail_type AND s.recipient = f.recipient
					AND s.result = 'sent' AND s.id > f.id
				)",
				$booking_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Whether a failed email may be sent again now.
	 *
	 * The reminder says "tomorrow", so it can be sent again only on the day before the event (in the
	 * site's time zone) and while the booking is confirmed. Other emails can be sent again at any time.
	 *
	 * @param array<string, mixed>      $row     Row of the mail log.
	 * @param array<string, mixed>|null $booking The booking, as SEB_Booking::get() returns it.
	 * @param DateTimeImmutable|null    $now     Current time (for tests).
	 * @return bool
	 */
	public static function can_resend( array $row, ?array $booking, ?DateTimeImmutable $now = null ): bool {
		if ( null === $booking || SEB_Privacy::is_anonymized( $booking ) || 'failed' !== $row['result'] || ! in_array( $row['mail_type'], self::TYPES, true ) ) {
			return false;
		}
		if ( 'reminder' !== $row['mail_type'] ) {
			return true;
		}

		$now = ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->setTimezone( wp_timezone() );

		return 'approved' === $booking['status'] && $now->modify( '+1 day' )->format( 'Y-m-d' ) === (string) $booking['event_date'];
	}

	/**
	 * Sends a failed email again, to the same address, with the same message.
	 *
	 * The email is built from the current template and booking, so it may differ from the first try.
	 *
	 * @param int                    $log_id     Row of the mail log.
	 * @param int                    $booking_id Booking the row must belong to.
	 * @param DateTimeImmutable|null $now        Current time (for tests).
	 * @return bool|WP_Error Whether it was sent; an error if the row cannot be resent.
	 */
	public static function resend( int $log_id, int $booking_id, ?DateTimeImmutable $now = null ) {
		global $wpdb;

		$table = SEB_Install::table_name( 'mail_log' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; the name is not user input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND booking_id = %d", $log_id, $booking_id ), ARRAY_A );
		if ( ! is_array( $row ) || ! self::can_resend( $row, SEB_Booking::get( $booking_id ), $now ) ) {
			return new WP_Error( 'seb_not_resendable', __( 'This email cannot be sent again.', 'simple-event-booking' ), array( 'status' => 400 ) );
		}

		return self::send( $booking_id, $row['mail_type'], (string) $row['message'], array( $row['recipient'] ) );
	}
}
