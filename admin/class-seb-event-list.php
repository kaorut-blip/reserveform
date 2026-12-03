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
	 * A shortcode in a read-only box with a "Copy" button (admin/js/seb-copy.js).
	 *
	 * A text box is used instead of `<code>`: text copied from `<code>` can be pasted into the block
	 * editor as inline code, which breaks the layout of the calendar and the form in some themes.
	 *
	 * @param string $shortcode Shortcode.
	 * @return string HTML.
	 */
	public static function copy_field( string $shortcode ): string {
		return sprintf(
			'<span class="seb-copy" data-copied="%1$s" data-manual="%2$s"><input type="text" class="code seb-copy-text" value="%3$s" size="%4$d" readonly aria-label="%5$s"> <button type="button" class="button button-small seb-copy-button">%6$s</button> <span class="seb-copy-result" role="status"></span></span>',
			esc_attr__( 'Copied. Paste it into a "Shortcode" block.', 'simple-event-booking' ),
			esc_attr__( 'The shortcode is selected. Press Ctrl+C (Command+C on a Mac) to copy it.', 'simple-event-booking' ),
			esc_attr( $shortcode ),
			strlen( $shortcode ) + 2,
			esc_attr__( 'Shortcode', 'simple-event-booking' ),
			esc_html__( 'Copy', 'simple-event-booking' )
		);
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
				<?php echo self::copy_field( self::MAIN_SHORTCODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copy_field(). ?>
			</p>
			<p><?php esc_html_e( 'Add this shortcode once to a page. All published events that can take bookings appear in this calendar with their own booking buttons.', 'simple-event-booking' ); ?></p>
		</div>
		<?php
	}

	/**
	 * On the events list, adds the main calendar shortcode, help, and the copy buttons.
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
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_copy' ) );
	}

	/**
	 * Loads the script and styles of copy_field(). Also used by the booking form fields screen.
	 *
	 * @return void
	 */
	public static function enqueue_copy() {
		wp_enqueue_script( 'seb-copy', plugins_url( 'admin/js/seb-copy.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
		wp_add_inline_style( 'wp-admin', '.seb-copy { display: inline-flex; flex-wrap: wrap; gap: 0.4em; align-items: center; } .seb-copy-text { max-width: 100%; } .seb-copy-result { color: #00a32a; }' );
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
			$html .= '<dt>' . self::copy_field( $row[0] ) . '</dt><dd>' . esc_html( $row[1] ) . '</dd>';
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
