<?php
/**
 * Shortcodes for visitors.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * The [seb_calendar] and [seb_booking_form] shortcodes, their assets and the template loader.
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
		add_action( 'template_redirect', array( __CLASS__, 'prevent_caching' ) );
		add_shortcode( 'seb_calendar', array( __CLASS__, 'render_calendar' ) );
		add_shortcode( 'seb_booking_form', array( __CLASS__, 'render_booking_form' ) );
		// After wpautop (10) and before do_shortcode (11).
		add_filter( 'the_content', array( __CLASS__, 'unwrap_code' ), 10 );
	}

	/**
	 * Removes inline code formatting around the plugin's shortcodes.
	 *
	 * A shortcode copied from the admin screen can be pasted as inline code (`<code>`). The calendar and
	 * the form would then be inside `<code>`, which some themes lay out in a row (for example Lightning
	 * uses `display: inline-flex`), and the form is squeezed into narrow columns.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function unwrap_code( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, '[seb_' ) ) {
			return $content;
		}

		$shortcode = '(\[seb_(?:calendar|booking_form)\b[^\]]*\])';
		$content   = (string) preg_replace( '#<p\b[^>]*>\s*<code\b[^>]*>\s*' . $shortcode . '\s*</code>\s*</p>#i', '$1', $content );

		return (string) preg_replace( '#<code\b[^>]*>\s*' . $shortcode . '\s*</code>#i', '$1', $content );
	}

	/**
	 * Registers styles and scripts. They are loaded only on pages that use a shortcode.
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style( 'seb-calendar', plugins_url( 'public/css/seb-calendar.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_register_script( 'seb-calendar', plugins_url( 'public/js/seb-calendar.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
		wp_register_style( 'seb-booking', plugins_url( 'public/css/seb-booking.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_register_script( 'seb-booking', plugins_url( 'public/js/seb-booking.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
		// Cloudflare's script must be loaded from Cloudflare; it is used only when Turnstile is on.
		// phpcs:disable WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Versioned by Cloudflare.
		wp_register_script(
			'seb-turnstile',
			'https://challenges.cloudflare.com/turnstile/v0/api.js',
			array(),
			null,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// phpcs:enable WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}

	/**
	 * Keeps the booking form out of page caches: it contains a nonce and the remaining seats.
	 *
	 * @return void
	 */
	public static function prevent_caching() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check.
		if ( ! isset( $_GET['seb_event'] ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Name read by cache plugins.
		}
		nocache_headers();
	}

	/**
	 * Renders [seb_booking_form] for the session chosen on the calendar.
	 *
	 * @return string
	 */
	public static function render_booking_form(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
		$event_id = isset( $_GET['seb_event'] ) ? absint( $_GET['seb_event'] ) : 0;
		$date     = isset( $_GET['seb_date'] ) ? sanitize_text_field( wp_unslash( $_GET['seb_date'] ) ) : '';
		$time     = isset( $_GET['seb_time'] ) ? sanitize_text_field( wp_unslash( $_GET['seb_time'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		wp_enqueue_style( 'seb-booking' );
		if ( 0 === $event_id ) {
			return '<p id="seb-booking">' . esc_html__( 'Please choose a date and time on the calendar.', 'simple-event-booking' ) . '</p>';
		}

		$session = SEB_Schedule::get_session( $event_id, $date, $time );
		$message = SEB_Booking::status_message( $session['status'] ?? null );
		if ( '' !== $message ) {
			return '<p id="seb-booking" class="seb-booking-message">' . esc_html( $message ) . '</p>';
		}

		wp_enqueue_script( 'seb-booking' );
		$turnstile = SEB_Settings::turnstile_enabled() ? SEB_Settings::get()['turnstile_site_key'] : '';
		if ( '' !== $turnstile ) {
			wp_enqueue_script( 'seb-turnstile' );
		}

		return self::render_template(
			'booking-form.php',
			array(
				'event'     => get_post( $event_id ),
				'settings'  => SEB_Event_Type::get_settings( $event_id ),
				'datetime'  => SEB_Booking::format_datetime( $session['date'], $session['time'] ),
				'remaining' => $session['remaining'],
				'fields'    => SEB_Form_Fields::get_visible_fields(),
				'turnstile' => $turnstile,
				'config'    => array(
					'api'   => rest_url( SEB_Rest::API_NAMESPACE . '/bookings' ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
					'event' => $event_id,
					'date'  => $session['date'],
					'time'  => $session['time'],
					'text'  => array(
						'inquiry' => __( 'Contact us', 'simple-event-booking' ),
						'expired' => __( 'This page has expired. Please reload it and try again.', 'simple-event-booking' ),
						'error'   => __( 'Your booking could not be sent. Please check your connection and try again.', 'simple-event-booking' ),
					),
				),
			)
		);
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

		$event_ids = '' === trim( $atts['events'] ) ? self::get_event_ids() : SEB_Event_Type::sort_by_display_order( wp_parse_id_list( $atts['events'] ) );
		// The calendar asks for at most SEB_Rest::MAX_EVENTS events: the first ones in the display order.
		$event_ids = array_slice( array_values( array_filter( $event_ids, array( 'SEB_Schedule', 'is_bookable_event' ) ) ), 0, SEB_Rest::MAX_EVENTS );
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
	 * Published events, in the display order.
	 *
	 * @return int[]
	 */
	private static function get_event_ids(): array {
		return get_posts(
			array(
				'post_type'      => SEB_Event_Type::POST_TYPE,
				'post_status'    => 'publish',
				// All of them: some may not take bookings, and the first bookable ones are kept.
				'posts_per_page' => -1,
				'orderby'        => SEB_Event_Type::DISPLAY_ORDER,
				'fields'         => 'ids',
				'no_found_rows'  => true,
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
