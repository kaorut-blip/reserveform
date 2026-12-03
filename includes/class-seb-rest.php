<?php
/**
 * REST API.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoint with the sessions of a month for the booking calendar.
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
	 * Most events one request may ask for.
	 */
	const MAX_EVENTS = 20;

	/**
	 * Option: sessions with this many seats left or fewer are shown as "few seats left".
	 */
	const FEW_SEATS_OPTION = 'seb_few_seats';

	/**
	 * Default for FEW_SEATS_OPTION.
	 */
	const DEFAULT_FEW_SEATS = 3;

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
						'pattern'           => '^\d+(,\d+)*$',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'month'  => array(
						'type'              => 'string',
						'pattern'           => '^\d{4}-(0[1-9]|1[0-2])$',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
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

		if ( ! $month || $month < $current || $month > self::last_month( $current ) ) {
			return new WP_Error( 'seb_invalid_month', __( 'This month cannot be shown.', 'simple-event-booking' ), array( 'status' => 400 ) );
		}

		$event_ids = array_filter( wp_parse_id_list( $request['events'] ), array( 'SEB_Schedule', 'is_bookable_event' ) );
		$event_ids = array_slice( array_values( $event_ids ), 0, self::MAX_EVENTS );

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
			$settings = SEB_Event_Type::get_settings( $event_id );
			$events[] = array(
				'id'    => $event_id,
				'title' => self::plain_title( $event_id ),
				'color' => $settings['color'],
			);

			foreach ( SEB_Schedule::get_month( $event_id, (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $now ) as $date => $list ) {
				// Sessions on past dates are only noise for visitors.
				foreach ( $date < $today ? array() : $list as $session ) {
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
			'next'   => $month < self::last_month( $current ) ? $month->modify( '+1 month' )->format( 'Y-m' ) : null,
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
		if ( SEB_Schedule::STATUS_AVAILABLE === $session['status'] && $session['remaining'] <= (int) get_option( self::FEW_SEATS_OPTION, self::DEFAULT_FEW_SEATS ) ) {
			return 'few';
		}

		return $session['status'];
	}

	/**
	 * Last month the calendar can show.
	 *
	 * @param DateTimeImmutable $current First day of the current month.
	 * @return DateTimeImmutable
	 */
	private static function last_month( DateTimeImmutable $current ): DateTimeImmutable {
		return $current->modify( '+' . self::MONTHS_AHEAD . ' months' );
	}

	/**
	 * Event title as plain text (the calendar inserts it as text, not HTML).
	 *
	 * @param int $event_id Event post ID.
	 * @return string
	 */
	private static function plain_title( int $event_id ): string {
		return html_entity_decode( wp_strip_all_tags( get_the_title( $event_id ) ), ENT_QUOTES, 'UTF-8' );
	}
}
