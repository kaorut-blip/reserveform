<?php
/**
 * Events list: the shared calendar shortcode and help on installing it.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows how to install the main booking calendar on the "Booking Events" list.
 */
final class SEB_Event_List {

	/**
	 * Shortcode for all bookable events in one calendar.
	 */
	const MAIN_SHORTCODE = '[seb_calendar]';

	/**
	 * Help tab ID.
	 */
	const HELP_TAB = 'seb-shortcodes';

	/**
	 * Hooks the events list.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'load-edit.php', array( __CLASS__, 'load' ) );
	}

	/**
	 * Prints the shared shortcode above the events list.
	 *
	 * @return void
	 */
	public static function render_main_calendar() {
		?>
		<div class="notice notice-info seb-main-calendar">
			<p>
				<strong><?php esc_html_e( 'Main booking calendar', 'simple-event-booking' ); ?></strong>
				<code class="seb-shortcode" title="<?php esc_attr_e( 'Click to select, then copy it into a page.', 'simple-event-booking' ); ?>"><?php echo esc_html( self::MAIN_SHORTCODE ); ?></code>
			</p>
			<p><?php esc_html_e( 'Add this shortcode once to a page. All published events that can take bookings appear in this calendar with their own booking buttons.', 'simple-event-booking' ); ?></p>
		</div>
		<?php
	}

	/**
	 * On the events list, adds the main calendar shortcode, help, and shortcode styles.
	 *
	 * @return void
	 */
	public static function load() {
		$screen = get_current_screen();
		if ( ! $screen || SEB_Event_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		self::add_help_tab( $screen );
		add_action( 'admin_notices', array( __CLASS__, 'render_main_calendar' ) );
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
			array( self::MAIN_SHORTCODE, __( 'Calendar of every published event that can take bookings.', 'simple-event-booking' ) ),
			array( '[seb_calendar events="12,15"]', __( 'Calendar of several events, colored by event. Separate the event IDs with commas.', 'simple-event-booking' ) ),
			array( '[seb_booking_form]', __( 'Booking form. Put it on the same page as the calendar, or on its own page.', 'simple-event-booking' ) ),
			array( '[seb_calendar form="34"]', __( 'When the booking form is on another page, give that page\'s ID as "form". Without it, the form is expected on the same page as the calendar.', 'simple-event-booking' ) ),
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
