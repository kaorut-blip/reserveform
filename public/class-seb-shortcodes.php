<?php
/**
 * Shortcodes for visitors.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * The [seb_calendar] shortcode, its assets and the template loader.
 */
final class SEB_Shortcodes {

	/**
	 * Hooks the shortcodes and assets.
	 *
	 * @return void
	 */
	public static function init() {
		// Registered on init because block themes render the content before wp_enqueue_scripts.
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_shortcode( 'seb_calendar', array( __CLASS__, 'render_calendar' ) );
	}

	/**
	 * Registers styles and scripts. They are loaded only on pages that use a shortcode.
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style( 'seb-calendar', plugins_url( 'public/css/seb-calendar.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_register_script( 'seb-calendar', plugins_url( 'public/js/seb-calendar.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
	}

	/**
	 * Renders [seb_calendar events="12,15" form="34"].
	 *
	 * `events`: event IDs (default: every bookable event). `form`: ID of the page
	 * with [seb_booking_form] (default: the page the calendar is on).
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public static function render_calendar( $atts ): string {
		$atts = shortcode_atts(
			array(
				'events' => '',
				'form'   => '',
			),
			$atts,
			'seb_calendar'
		);

		$event_ids = '' === trim( $atts['events'] ) ? self::get_event_ids() : wp_parse_id_list( $atts['events'] );
		$event_ids = array_values( array_filter( $event_ids, array( 'SEB_Schedule', 'is_bookable_event' ) ) );
		if ( array() === $event_ids ) {
			return '<p class="seb-calendar-empty">' . esc_html__( 'There are no events to book at the moment.', 'simple-event-booking' ) . '</p>';
		}

		wp_enqueue_style( 'seb-calendar' );
		wp_enqueue_script( 'seb-calendar' );

		return self::render_template(
			'calendar.php',
			array(
				'weekdays' => self::get_weekdays(),
				'config'   => array(
					'api'    => rest_url( SEB_Rest::API_NAMESPACE . '/availability' ),
					'events' => $event_ids,
					'form'   => self::get_form_url( absint( $atts['form'] ) ),
					'text'   => array(
						'available' => __( 'Available', 'simple-event-booking' ),
						'few'       => __( 'Few seats left', 'simple-event-booking' ),
						'full'      => __( 'Full', 'simple-event-booking' ),
						'closed'    => __( 'Closed', 'simple-event-booking' ),
						'deadline'  => __( 'Booking closed', 'simple-event-booking' ),
						'none'      => __( 'There are no sessions this month.', 'simple-event-booking' ),
						'error'     => __( 'The calendar could not be loaded. Please reload the page.', 'simple-event-booking' ),
					),
				),
			)
		);
	}

	/**
	 * Renders a template. Themes can override it in `simple-event-booking/`.
	 *
	 * @param string               $name Template file name.
	 * @param array<string, mixed> $args Values for the template, available as $args.
	 * @return string
	 */
	public static function render_template( string $name, array $args ): string {
		$path = locate_template( 'simple-event-booking/' . $name );

		ob_start();
		load_template( '' !== $path ? $path : SEB_PLUGIN_DIR . 'templates/' . $name, false, $args );

		return (string) ob_get_clean();
	}

	/**
	 * Published events, by title.
	 *
	 * @return int[]
	 */
	private static function get_event_ids(): array {
		return get_posts(
			array(
				'post_type'      => SEB_Event_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => SEB_Rest::MAX_EVENTS,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
	}

	/**
	 * Weekday names in display order.
	 *
	 * @return array<int, string> Short names keyed by weekday (0 = Sunday).
	 */
	private static function get_weekdays(): array {
		global $wp_locale;

		$weekdays = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$day              = ( (int) get_option( 'start_of_week', 0 ) + $i ) % 7;
			$weekdays[ $day ] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day ) );
		}

		return $weekdays;
	}

	/**
	 * URL of the page with the booking form.
	 *
	 * @param int $page_id Page ID, or 0 for the current page.
	 * @return string
	 */
	private static function get_form_url( int $page_id ): string {
		$url = get_permalink( $page_id ? $page_id : get_queried_object_id() );

		return $url ? $url : home_url( '/' );
	}
}
