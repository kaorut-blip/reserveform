<?php
/**
 * REST API.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoints: the sessions of a month for the booking calendar, and new bookings.
 */
final class SEB_Rest {

	/**
	 * Namespace of every endpoint.
	 */
	const API_NAMESPACE = 'seb/v1';

	/**
	 * How many months ahead the calendar can be opened.
	 */
	const MONTHS_AHEAD = 12;

	/**
	 * Most events one request may ask for. The calendar shortcode shows at most this many.
	 */
	const MAX_EVENTS = 20;

	/**
	 * Longest list of event IDs accepted, in characters: MAX_EVENTS IDs of up to 20 digits and the commas.
	 */
	const MAX_EVENTS_LENGTH = self::MAX_EVENTS * 21 - 1;

	/**
	 * Option: sessions with this many seats left or fewer are shown as "few seats left".
	 */
	const FEW_SEATS_OPTION = SEB_Data_Registry::OPTIONS['few_seats'];

	/**
	 * Cloudflare Turnstile address that checks a token.
	 */
	const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	/**
	 * Default for FEW_SEATS_OPTION.
	 */
	const DEFAULT_FEW_SEATS = 3;

	/**
	 * Most requests accepted from one IP address within RATE_PERIOD, for each of RATE_CHECK and
	 * RATE_SUBMIT. Every request counts, also one refused for its input or as spam.
	 */
	const RATE_LIMIT = 10;

	/**
	 * Period of RATE_LIMIT in seconds, from the first request counted.
	 */
	const RATE_PERIOD = 600;

	/**
	 * Count of the confirmation step (`check`).
	 */
	const RATE_CHECK = 'check';

	/**
	 * Count of sending the booking.
	 */
	const RATE_SUBMIT = 'submit';

	/**
	 * Hooks the routes.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::API_NAMESPACE,
			'/availability',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_availability' ),
				// Public on purpose: it returns only what visitors see on the calendar.
				'permission_callback' => '__return_true',
				'args'                => array(
					'events' => array(
						'type'              => 'string',
						'required'          => true,
						'maxLength'         => self::MAX_EVENTS_LENGTH,
						'pattern'           => '^\d{1,20}(,\d{1,20})*$',
						'validate_callback' => array( __CLASS__, 'validate_events_arg' ),
					),
					'month'  => array(
						'type'              => 'string',
						'pattern'           => '^\d{4}-(0[1-9]|1[0-2])$',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/bookings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_booking' ),
				'permission_callback' => array( __CLASS__, 'verify_nonce' ),
				'args'                => array(
					'event'      => array(
						'type'     => 'integer',
						'required' => true,
					),
					'date'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'time'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'quantities' => array(
						'type'     => 'object',
						'required' => true,
					),
					'fields'     => array(
						'type'     => 'object',
						'required' => true,
					),
					// True: only check the input for the confirmation step.
					'check'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// Invisible field that only automated programs fill in.
					'website'    => array(
						'type'    => 'string',
						'default' => '',
					),
					// Cloudflare Turnstile token, when Turnstile is on.
					'turnstile'  => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/bookings/(?P<id>\d+)/(?P<operation>approve|decline|cancel)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'change_booking_status' ),
				'permission_callback' => array( __CLASS__, 'can_manage_bookings' ),
				'args'                => array(
					// Message added to the email.
					'message' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);
	}

	/**
	 * Only booking staff and administrators may change bookings.
	 *
	 * @return bool
	 */
	public static function can_manage_bookings(): bool {
		return current_user_can( SEB_Install::CAP_MANAGE_BOOKINGS );
	}

	/**
	 * Approves, declines or cancels a booking and emails the customer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function change_booking_status( WP_REST_Request $request ) {
		$id     = (int) $request['id'];
		$result = SEB_Booking::change_status( $id, SEB_Booking::OPERATIONS[ $request['operation'] ], (string) $request['message'], get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'id' => $id ) + $result );
	}

	/**
	 * Bookings are open to everyone, but only from a page of this site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function verify_nonce( WP_REST_Request $request ): bool {
		return (bool) wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
	}

	/**
	 * Checks or saves a booking.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_booking( WP_REST_Request $request ) {
		// Before anything else: spam checks, Cloudflare, the seats, saving and email.
		$counted = self::count_request( $request['check'] ? self::RATE_CHECK : self::RATE_SUBMIT );
		if ( is_wp_error( $counted ) ) {
			return $counted;
		}

		if ( '' !== $request['website'] ) {
			return new WP_Error( 'seb_spam', __( 'Your booking could not be saved. Please try again.', 'simple-event-booking' ), array( 'status' => 400 ) );
		}

		$input = $request->get_params();
		if ( $request['check'] ) {
			$booking = SEB_Booking::check( $input );

			return is_wp_error( $booking ) ? $booking : new WP_REST_Response( array( 'summary' => SEB_Booking::summary( $booking ) ) );
		}

		$verified = self::verify_turnstile( (string) $request['turnstile'] );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$number = SEB_Booking::create( $input );
		if ( is_wp_error( $number ) ) {
			return $number;
		}

		return new WP_REST_Response( array( 'number' => $number ), 201 );
	}

	/**
	 * Name of the transient that counts the requests of the current visitor. The IP address is
	 * hashed; transients belong to the current site, so each site of a network counts on its own.
	 *
	 * @param string $kind RATE_CHECK or RATE_SUBMIT.
	 * @return string
	 */
	public static function rate_key( string $kind ): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return 'seb_rate_' . $kind . '_' . wp_hash( $ip );
	}

	/**
	 * Counts one request of the current visitor, unless RATE_LIMIT requests were already counted
	 * within RATE_PERIOD.
	 *
	 * The count is read and written while a database lock of this site and visitor is held, so
	 * requests sent at the same time are counted one after the other. The period starts with the
	 * first request; the transient expires with it, and the hourly task removes its recorded name.
	 *
	 * @param string $kind RATE_CHECK or RATE_SUBMIT.
	 * @return true|WP_Error 429 when the limit is reached; 503 when the lock cannot be taken.
	 */
	public static function count_request( string $kind ) {
		global $wpdb;

		$key  = self::rate_key( $kind );
		$lock = 'seb_' . md5( DB_NAME . $wpdb->options . '|' . $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, SEB_Booking::LOCK_TIMEOUT ) );
		if ( 1 !== (int) $locked ) {
			return new WP_Error( 'seb_busy', __( 'The site is busy. Please try again in a moment.', 'simple-event-booking' ), array( 'status' => 503 ) );
		}

		try {
			$now    = time();
			$record = get_transient( $key );
			$until  = is_array( $record ) ? (int) ( $record['until'] ?? 0 ) : 0;
			$count  = $until > $now ? (int) ( $record['count'] ?? 0 ) : 0;
			if ( $count >= self::RATE_LIMIT ) {
				return new WP_Error(
					'seb_rate_limit',
					self::RATE_CHECK === $kind
						? __( 'Too many requests were sent. Please wait a few minutes and try again.', 'simple-event-booking' )
						: __( 'Too many bookings were sent. Please try again later.', 'simple-event-booking' ),
					array( 'status' => 429 )
				);
			}
			if ( 0 === $count ) {
				$until = $now + self::RATE_PERIOD;
			}
			SEB_Transients::set(
				$key,
				array(
					'count' => $count + 1,
					'until' => $until,
				),
				max( 1, $until - $now )
			);
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return true;
	}

	/**
	 * Checks the Cloudflare Turnstile token, when Turnstile is on.
	 *
	 * Only the token is sent to Cloudflare (not the visitor's IP address). If Cloudflare cannot be
	 * reached, the booking is refused, so that spam protection cannot be bypassed.
	 *
	 * @param string $token Token from the booking form.
	 * @return true|WP_Error
	 */
	public static function verify_turnstile( string $token ) {
		if ( ! SEB_Settings::turnstile_enabled() ) {
			return true;
		}

		$error = new WP_Error(
			'seb_turnstile',
			__( 'Please complete the check above the "Check your booking" button, then send your booking again.', 'simple-event-booking' ),
			array(
				'status' => 400,
				'fields' => array( 'turnstile' => __( 'Please complete this check.', 'simple-event-booking' ) ),
			)
		);
		if ( '' === $token || strlen( $token ) > 2048 ) {
			return $error;
		}

		$response = wp_remote_post(
			self::TURNSTILE_VERIFY_URL,
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => SEB_Settings::get()['turnstile_secret_key'],
					'response' => $token,
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'seb_turnstile_unavailable', __( 'The spam check could not be completed. Please try again in a moment.', 'simple-event-booking' ), array( 'status' => 503 ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) && true === ( $body['success'] ?? false ) ? true : $error;
	}

	/**
	 * Checks the `events` argument of the calendar before anything is looked up: its form, its length
	 * and that it names at most MAX_EVENTS events.
	 *
	 * @param mixed           $value   Value sent.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Argument name.
	 * @return true|WP_Error
	 */
	public static function validate_events_arg( $value, WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}
		if ( substr_count( (string) $value, ',' ) >= self::MAX_EVENTS ) {
			return new WP_Error(
				'rest_invalid_param',
				/* translators: 1: argument name, 2: number of events */
				sprintf( __( '%1$s can name at most %2$d events.', 'simple-event-booking' ), $param, self::MAX_EVENTS ),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * Returns the sessions of a month. Without `month`, the current month.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_availability( WP_REST_Request $request ) {
		$now     = new DateTimeImmutable( 'now', wp_timezone() );
		$current = $now->modify( 'first day of this month' )->setTime( 0, 0 );
		$month   = $request['month'] ? SEB_Schedule::parse_date( $request['month'] . '-01' ) : $current;

		// The display order set by the administrator, whatever order the page sent.
		$event_ids = SEB_Event_Type::sort_by_display_order( wp_parse_id_list( $request['events'] ) );
		$event_ids = array_filter( $event_ids, array( 'SEB_Schedule', 'is_bookable_event' ) );
		$event_ids = array_slice( array_values( $event_ids ), 0, self::MAX_EVENTS );

		if ( ! $month || $month < $current || $month > self::last_month( $event_ids, $now ) ) {
			return new WP_Error( 'seb_invalid_month', __( 'This month cannot be shown.', 'simple-event-booking' ), array( 'status' => 400 ) );
		}

		$response = new WP_REST_Response( self::build_month( $event_ids, $month, $now ) );
		// Seat counts must never come from a page or proxy cache.
		$response->header( 'Cache-Control', 'no-store, max-age=0' );

		return $response;
	}

	/**
	 * Builds the calendar data of one month.
	 *
	 * @param int[]             $event_ids Bookable events.
	 * @param DateTimeImmutable $month     First day of the month.
	 * @param DateTimeImmutable $now       Current time.
	 * @return array<string, mixed>
	 */
	public static function build_month( array $event_ids, DateTimeImmutable $month, DateTimeImmutable $now ): array {
		$current  = $now->modify( 'first day of this month' )->setTime( 0, 0 );
		$today    = $now->format( 'Y-m-d' );
		$holidays = SEB_Closures::get_holiday_names( $month->format( 'Y-m-d' ), $month->format( 'Y-m-t' ) );
		$events   = array();
		$sessions = array();

		foreach ( $event_ids as $event_id ) {
			$settings  = SEB_Event_Type::get_settings( $event_id );
			$last_date = SEB_Booking_Window::last_date_for( $event_id, $now );
			$events[]  = array(
				'id'    => $event_id,
				'title' => self::plain_title( $event_id ),
				'color' => $settings['color'],
			);

			foreach ( SEB_Schedule::get_month( $event_id, (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $now ) as $date => $list ) {
				// Sessions on past dates are only noise for visitors.
				// Sessions after the booking period are not shown at all, even on a closed day. The
				// last day of the period is still shown.
				$outside = null !== $last_date && $date > $last_date;
				foreach ( $date < $today || $outside ? array() : $list as $session ) {
					$sessions[ $date ][] = array(
						'event'     => $event_id,
						'time'      => $session['time'],
						'remaining' => $session['remaining'],
						'status'    => self::display_status( $session ),
					);
				}
			}
		}

		$days  = array();
		$count = (int) $month->format( 't' );
		for ( $i = 0; $i < $count; $i++ ) {
			$day  = $month->modify( "+{$i} days" );
			$date = $day->format( 'Y-m-d' );
			$list = $sessions[ $date ] ?? array();
			// The sort is stable, so sessions at the same time keep the order of the events.
			usort( $list, static fn( $a, $b ) => strcmp( $a['time'], $b['time'] ) );

			$days[] = array(
				'date'     => $date,
				'day'      => $i + 1,
				'weekday'  => (int) $day->format( 'w' ),
				'label'    => wp_date( _x( 'D, M j', 'booking calendar day', 'simple-event-booking' ), $day->getTimestamp() ),
				'holiday'  => $holidays[ $date ] ?? '',
				'sessions' => $list,
			);
		}

		return array(
			'month'  => $month->format( 'Y-m' ),
			'label'  => wp_date( _x( 'F Y', 'booking calendar month', 'simple-event-booking' ), $month->getTimestamp() ),
			'prev'   => $month > $current ? $month->modify( '-1 month' )->format( 'Y-m' ) : null,
			'next'   => $month < self::last_month( $event_ids, $now ) ? $month->modify( '+1 month' )->format( 'Y-m' ) : null,
			'today'  => $today,
			'offset' => ( (int) $month->format( 'w' ) - (int) get_option( 'start_of_week', 0 ) + 7 ) % 7,
			'events' => $events,
			'days'   => $days,
		);
	}

	/**
	 * Status shown on the calendar: the session status, or `few` when only a few seats are left.
	 *
	 * @param array<string, mixed> $session Session from SEB_Schedule.
	 * @return string
	 */
	public static function display_status( array $session ): string {
		if ( SEB_Schedule::STATUS_AVAILABLE === $session['status'] && $session['remaining'] <= SEB_Settings::few_seats() ) {
			return 'few';
		}

		return $session['status'];
	}

	/**
	 * Last month the calendar can show: MONTHS_AHEAD months ahead, or the month of the latest
	 * last bookable date when every event has a booking window.
	 *
	 * @param int[]             $event_ids Events shown.
	 * @param DateTimeImmutable $now       Current time.
	 * @return DateTimeImmutable First day of the month.
	 */
	public static function last_month( array $event_ids, DateTimeImmutable $now ): DateTimeImmutable {
		$current = $now->modify( 'first day of this month' )->setTime( 0, 0 );
		$limit   = $current->modify( '+' . self::MONTHS_AHEAD . ' months' );
		$latest  = '';

		foreach ( $event_ids as $event_id ) {
			$last_date = SEB_Booking_Window::last_date_for( $event_id, $now );
			if ( null === $last_date ) {
				return $limit;
			}
			$latest = max( $latest, $last_date );
		}

		if ( '' === $latest ) {
			return $limit;
		}

		$month = SEB_Schedule::parse_date( substr( $latest, 0, 7 ) . '-01' );

		return $month && $month < $limit ? $month : $limit;
	}

	/**
	 * Event title as plain text (the calendar inserts it as text, not HTML).
	 *
	 * @param int $event_id Event post ID.
	 * @return string
	 */
	public static function plain_title( int $event_id ): string {
		return html_entity_decode( wp_strip_all_tags( get_the_title( $event_id ) ), ENT_QUOTES, 'UTF-8' );
	}
}
