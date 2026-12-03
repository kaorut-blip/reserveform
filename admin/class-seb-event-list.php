<?php
/**
 * Events list: the calendar shortcode of each event, and help on the shortcodes.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Shortcode" column and a "Shortcodes" help tab to the "Booking Events" list.
 */
final class SEB_Event_List {

	/**
	 * Column key.
	 */
	const COLUMN = 'seb_shortcode';

	/**
	 * Help tab ID.
	 */
	const HELP_TAB = 'seb-shortcodes';

	/**
	 * Hooks the column and the help tab.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'manage_' . SEB_Event_Type::POST_TYPE . '_posts_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_' . SEB_Event_Type::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'load-edit.php', array( __CLASS__, 'load' ) );
	}

	/**
	 * Shortcode of the calendar of one event.
	 *
	 * @param int $event_id Event ID.
	 * @return string
	 */
	public static function shortcode( int $event_id ): string {
		return sprintf( '[seb_calendar events="%d"]', $event_id );
	}

	/**
	 * Adds the column after the title.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function add_column( $columns ) {
		$result = array();
		foreach ( (array) $columns as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'title' === $key ) {
				$result[ self::COLUMN ] = __( 'Shortcode', 'simple-event-booking' );
			}
		}
		if ( ! isset( $result[ self::COLUMN ] ) ) {
			$result[ self::COLUMN ] = __( 'Shortcode', 'simple-event-booking' );
		}

		return $result;
	}

	/**
	 * Prints the shortcode of an event.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Event ID.
	 * @return void
	 */
	public static function render_column( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}

		printf(
			'<code class="seb-shortcode" title="%1$s">%2$s</code>',
			esc_attr__( 'Click to select, then copy it into a page.', 'simple-event-booking' ),
			esc_html( self::shortcode( (int) $post_id ) )
		);
	}

	/**
	 * On the events list, adds the help tab and the style that selects a whole shortcode on click.
	 *
	 * @return void
	 */
	public static function load() {
		$screen = get_current_screen();
		if ( ! $screen || SEB_Event_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		self::add_help_tab( $screen );
		add_action(
			'admin_enqueue_scripts',
			static function () {
				wp_add_inline_style( 'wp-admin', '.seb-shortcode { user-select: all; cursor: text; white-space: nowrap; }' );
			}
		);
	}

	/**
	 * Adds the "Shortcodes" help tab.
	 *
	 * @param WP_Screen $screen Events list screen.
	 * @return void
	 */
	public static function add_help_tab( WP_Screen $screen ) {
		$rows = array(
			array( '[seb_calendar events="12"]', __( 'Calendar of one event. The "Shortcode" column shows it for each event.', 'simple-event-booking' ) ),
			array( '[seb_calendar events="12,15"]', __( 'Calendar of several events, colored by event. Separate the event IDs with commas.', 'simple-event-booking' ) ),
			array( '[seb_calendar]', __( 'Calendar of every published event that can take bookings.', 'simple-event-booking' ) ),
			array( '[seb_booking_form]', __( 'Booking form. Put it on the same page as the calendar, or on its own page.', 'simple-event-booking' ) ),
			array( '[seb_calendar events="12" form="34"]', __( 'When the booking form is on another page, give that page\'s ID as "form". Without it, the form is expected on the same page as the calendar.', 'simple-event-booking' ) ),
		);

		$html = '<p>' . esc_html__( 'Put these shortcodes in a page (for example in a "Shortcode" block) to show the calendar and the booking form.', 'simple-event-booking' ) . '</p><dl>';
		foreach ( $rows as $row ) {
			$html .= '<dt><code class="seb-shortcode">' . esc_html( $row[0] ) . '</code></dt><dd>' . esc_html( $row[1] ) . '</dd>';
		}
		$html .= '</dl><p>' . esc_html__( 'Events that are not published, or that have no capacity, maximum per booking or people category yet, are not shown in the calendar.', 'simple-event-booking' ) . '</p>';

		$screen->add_help_tab(
			array(
				'id'      => self::HELP_TAB,
				'title'   => __( 'Shortcodes', 'simple-event-booking' ),
				'content' => $html,
			)
		);
	}
}
