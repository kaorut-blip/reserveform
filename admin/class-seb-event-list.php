<?php
/**
 * Events list: the shared calendar shortcode, help on installing it, and the display order.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows how to install the main booking calendar on the "Booking Events" list, and lets
 * administrators change the display order of the events with up and down buttons.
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
	 * Action for admin-post.php that moves an event up or down.
	 */
	const MOVE_ACTION = 'seb_move_event';

	/**
	 * Column of the display order.
	 */
	const ORDER_COLUMN = 'seb_order';

	/**
	 * Whether the list is shown in the display order (no other sorting was chosen).
	 *
	 * @var bool
	 */
	private static $in_display_order = false;

	/**
	 * Every event in the display order, read once for the column.
	 *
	 * @var int[]|null
	 */
	private static $ordered_ids = null;

	/**
	 * Hooks the events list.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'load-edit.php', array( __CLASS__, 'load' ) );
		add_action( 'admin_post_' . self::MOVE_ACTION, array( __CLASS__, 'handle_move' ) );
	}

	/**
	 * Moves an event one place up or down in the display order. Every event is numbered again
	 * from 1, so events that still have the same number get their own place.
	 *
	 * @param int    $event_id  Event to move.
	 * @param string $direction "up" or "down".
	 * @return bool Whether the order changed.
	 */
	public static function move( int $event_id, string $direction ): bool {
		global $wpdb;

		$ids   = SEB_Event_Type::ordered_ids();
		$index = array_search( $event_id, $ids, true );
		if ( false === $index ) {
			return false;
		}
		$target = 'down' === $direction ? $index + 1 : $index - 1;
		if ( ! isset( $ids[ $target ] ) ) {
			return false;
		}

		$ids[ $index ]  = $ids[ $target ];
		$ids[ $target ] = $event_id;
		foreach ( $ids as $position => $id ) {
			if ( (int) get_post_field( 'menu_order', $id ) !== $position + 1 ) {
				// Only the number changes, so the save hooks of the event (and of other plugins) do not run.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cache cleared below.
				$wpdb->update( $wpdb->posts, array( 'menu_order' => $position + 1 ), array( 'ID' => $id ), array( '%d' ), array( '%d' ) );
				clean_post_cache( $id );
			}
		}

		return true;
	}

	/**
	 * Handles the up and down buttons, then goes back to the list at the moved event.
	 *
	 * @return void
	 */
	public static function handle_move() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked below with check_admin_referer().
		$event_id  = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$direction = isset( $_GET['direction'] ) && 'down' === sanitize_key( wp_unslash( $_GET['direction'] ) ) ? 'down' : 'up';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( SEB_Event_Type::POST_TYPE !== get_post_type( $event_id ) || ! current_user_can( 'edit_post', $event_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change the order of events.', 'simple-event-booking' ), 403 );
		}
		check_admin_referer( self::move_nonce_action( $event_id ) );

		self::move( $event_id, $direction );

		$back = wp_get_referer();
		$back = $back ? strtok( $back, '#' ) : admin_url( SEB_Event_Type::MENU_SLUG );
		wp_safe_redirect( $back . '#post-' . $event_id );
		exit;
	}

	/**
	 * Nonce action of the buttons of one event.
	 *
	 * @param int $event_id Event ID.
	 * @return string
	 */
	public static function move_nonce_action( int $event_id ): string {
		return self::MOVE_ACTION . '_' . $event_id;
	}

	/**
	 * Link of an up or down button.
	 *
	 * @param int    $event_id  Event ID.
	 * @param string $direction "up" or "down".
	 * @return string Not escaped for HTML.
	 */
	public static function move_url( int $event_id, string $direction ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::MOVE_ACTION,
					'id'        => $event_id,
					'direction' => $direction,
				),
				admin_url( 'admin-post.php' )
			),
			self::move_nonce_action( $event_id )
		);
	}

	/**
	 * Shows the list in the display order, unless another sorting was chosen.
	 *
	 * @param WP_Query $query Query of the list.
	 * @return void
	 */
	public static function sort_list( WP_Query $query ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
		if ( ! $query->is_main_query() || isset( $_GET['orderby'] ) ) {
			return;
		}

		$query->set( 'orderby', SEB_Event_Type::DISPLAY_ORDER );
		self::$in_display_order = true;
	}

	/**
	 * Adds the display order column after the title.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function add_order_column( $columns ) {
		$result = array();
		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'title' === $key ) {
				$result[ self::ORDER_COLUMN ] = __( 'Display order', 'simple-event-booking' );
			}
		}

		return $result;
	}

	/**
	 * Prints the number and the up and down buttons of an event.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Event ID.
	 * @return void
	 */
	public static function render_order_column( $column, $post_id ) {
		if ( self::ORDER_COLUMN !== $column ) {
			return;
		}

		self::$ordered_ids = self::$ordered_ids ?? SEB_Event_Type::ordered_ids();
		$index             = array_search( (int) $post_id, self::$ordered_ids, true );
		if ( false === $index ) {
			echo '&mdash;';
			return;
		}

		echo '<span class="seb-order-number">' . esc_html( number_format_i18n( $index + 1 ) ) . '</span>';
		if ( ! self::$in_display_order ) {
			return;
		}

		$title   = wp_strip_all_tags( get_the_title( $post_id ) );
		$buttons = array(
			'up'   => array(
				'symbol'  => '↑',
				/* translators: %s: event title. */
				'label'   => sprintf( __( 'Move "%s" up', 'simple-event-booking' ), $title ),
				'enabled' => $index > 0,
			),
			'down' => array(
				'symbol'  => '↓',
				/* translators: %s: event title. */
				'label'   => sprintf( __( 'Move "%s" down', 'simple-event-booking' ), $title ),
				'enabled' => $index < count( self::$ordered_ids ) - 1,
			),
		);
		foreach ( $buttons as $direction => $button ) {
			if ( $button['enabled'] ) {
				printf(
					' <a class="button button-small seb-order-button" href="%1$s" aria-label="%2$s" title="%2$s">%3$s</a>',
					esc_url( self::move_url( (int) $post_id, $direction ) ),
					esc_attr( $button['label'] ),
					esc_html( $button['symbol'] )
				);
			} else {
				printf( ' <span class="button button-small seb-order-button disabled" aria-hidden="true">%s</span>', esc_html( $button['symbol'] ) );
			}
		}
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
		add_action( 'pre_get_posts', array( __CLASS__, 'sort_list' ) );
		add_filter( 'manage_' . SEB_Event_Type::POST_TYPE . '_posts_columns', array( __CLASS__, 'add_order_column' ) );
		add_action( 'manage_' . SEB_Event_Type::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'render_order_column' ), 10, 2 );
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
