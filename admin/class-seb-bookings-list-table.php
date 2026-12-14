<?php
/**
 * Table of bookings on the admin list screen.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists bookings with status links, filters, search, bulk approval and (for administrators) bulk deletion.
 */
final class SEB_Bookings_List_Table extends WP_List_Table {

	/**
	 * Bookings per page.
	 */
	const PER_PAGE = 20;

	/**
	 * Current filters.
	 *
	 * @var array{status: string, event: int, from: string, to: string, time: string, search: string}
	 */
	private $filters;

	/**
	 * Bookings on this page with an email that could not be sent.
	 *
	 * @var int[]
	 */
	private $failed_mail = array();

	/**
	 * Sets up the table.
	 *
	 * @param array{status: string, event: int, from: string, to: string, time: string, search: string} $filters Filters from SEB_Booking_Query::sanitize_filters().
	 */
	public function __construct( array $filters ) {
		parent::__construct(
			array(
				'singular' => 'seb_booking',
				'plural'   => 'seb_bookings',
				'ajax'     => false,
				'screen'   => get_current_screen(),
			)
		);
		$this->filters = $filters;
	}

	/**
	 * Loads the bookings of the current page.
	 *
	 * @return void
	 */
	public function prepare_items() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only sorting parameters.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result                = SEB_Booking_Query::find( $this->filters, $this->get_pagenum(), self::PER_PAGE, $orderby, $order );
		$this->items           = $result['items'];
		$this->failed_mail     = SEB_Mailer::failed_booking_ids( array_column( $this->items, 'id' ) );
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'name' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox">',
			'name'       => __( 'Name', 'simple-event-booking' ),
			'status'     => __( 'Status', 'simple-event-booking' ),
			'event_date' => __( 'Date and time', 'simple-event-booking' ),
			'event'      => __( 'Event', 'simple-event-booking' ),
			'people'     => __( 'Number of people', 'simple-event-booking' ),
			'phone'      => __( 'Phone number', 'simple-event-booking' ),
			'created_at' => __( 'Received', 'simple-event-booking' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'event_date' => array( 'event_date', false ),
			'created_at' => array( 'created_at', true ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		$actions = array(
			SEB_Bookings_Page::BULK_APPROVE => __( 'Approve and send confirmation emails', 'simple-event-booking' ),
		);
		if ( SEB_Bookings_Page::can_delete() ) {
			$actions[ SEB_Bookings_Page::BULK_DELETE ] = __( 'Delete (no emails are sent)', 'simple-event-booking' );
		}

		return $actions;
	}

	/**
	 * The bulk action menu. Its Apply button sends the form by POST to the list as it is shown now,
	 * while the Filter and Search buttons still send it by GET.
	 *
	 * @param string $which Above (top) or below (bottom) the table.
	 * @return void
	 */
	protected function bulk_actions( $which = '' ) {
		ob_start();
		parent::bulk_actions( $which );
		$html = (string) ob_get_clean();

		$attributes = ' formmethod="post" formaction="' . esc_url( SEB_Bookings_Page::bulk_action_url() ) . '"';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output of WP_List_Table; the added URL is escaped.
		echo preg_replace_callback(
			'/ id="doaction2?"/',
			static function ( array $m ) use ( $attributes ): string {
				return $m[0] . $attributes;
			},
			$html
		);
	}

	/**
	 * Links to each status with the number of bookings.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$counts = SEB_Booking_Query::count_by_status( $this->filters );
		$labels = array( 'all' => __( 'All', 'simple-event-booking' ) ) + SEB_Booking_Query::status_labels();
		$views  = array();

		foreach ( $labels as $status => $label ) {
			$url     = SEB_Bookings_Page::url( array_filter( array( 'status' => 'all' === $status ? '' : $status ) + SEB_Booking_Query::filter_args( $this->filters ) ) );
			$current = ( 'all' === $status ? '' : $status ) === $this->filters['status'];

			$views[ $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( $url ),
				$current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $counts[ $status ] ) )
			);
		}

		return $views;
	}

	/**
	 * Event, date and start time filters above the table.
	 *
	 * @param string $which "top" or "bottom".
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$events = get_posts(
			array(
				'post_type'      => SEB_Event_Type::POST_TYPE,
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="seb-filter-event"><?php esc_html_e( 'Event', 'simple-event-booking' ); ?></label>
			<select id="seb-filter-event" name="event">
				<option value="0"><?php echo esc_html_x( 'All events', 'bookings filter', 'simple-event-booking' ); ?></option>
				<?php foreach ( $events as $event ) : ?>
					<option value="<?php echo esc_attr( (string) $event->ID ); ?>" <?php selected( $this->filters['event'], $event->ID ); ?>><?php echo esc_html( SEB_Rest::plain_title( $event->ID ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="seb-filter-from"><?php esc_html_e( 'Date', 'simple-event-booking' ); ?></label>
			<input type="date" id="seb-filter-from" name="from" value="<?php echo esc_attr( $this->filters['from'] ); ?>">
			<label for="seb-filter-to"><?php echo esc_html_x( 'to', 'date range', 'simple-event-booking' ); ?></label>
			<input type="date" id="seb-filter-to" name="to" value="<?php echo esc_attr( $this->filters['to'] ); ?>">
			<label for="seb-filter-time"><?php esc_html_e( 'Start time', 'simple-event-booking' ); ?></label>
			<input type="time" id="seb-filter-time" name="time" value="<?php echo esc_attr( $this->filters['time'] ); ?>">
			<?php submit_button( __( 'Filter', 'simple-event-booking' ), '', 'seb_filter', false ); ?>
		</div>
		<?php
	}

	/**
	 * Message when nothing matches.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No bookings found.', 'simple-event-booking' );
	}

	/**
	 * Checkbox for bulk actions. Only pending bookings can be approved; administrators can delete
	 * bookings of any status.
	 *
	 * @param array<string, mixed> $item Booking row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		if ( 'pending' !== $item['status'] && ! SEB_Bookings_Page::can_delete() ) {
			return '';
		}

		return sprintf(
			'<label class="screen-reader-text" for="seb-booking-%1$d">%2$s</label><input type="checkbox" id="seb-booking-%1$d" name="booking[]" value="%1$d">',
			(int) $item['id'],
			/* translators: %s: customer name. */
			esc_html( sprintf( __( 'Select %s', 'simple-event-booking' ), SEB_Privacy::is_anonymized( $item ) ? $item['booking_number'] : $item['name'] ) )
		);
	}

	/**
	 * Name with a link to the booking, the booking number and the reading.
	 *
	 * @param array<string, mixed> $item Booking row.
	 * @return string
	 */
	protected function column_name( $item ) {
		$url  = SEB_Bookings_Page::url(
			array(
				'view' => 'booking',
				'id'   => (int) $item['id'],
			)
		);
		$name = SEB_Privacy::is_anonymized( $item ) ? __( '(Anonymized)', 'simple-event-booking' ) : (string) $item['name'];
		$html = sprintf( '<strong><a class="row-title" href="%1$s">%2$s</a></strong>', esc_url( $url ), esc_html( $name ) );
		if ( '' !== $item['name_kana'] ) {
			$html .= '<br><span class="seb-kana">' . esc_html( $item['name_kana'] ) . '</span>';
		}

		$html .= '<br><span class="seb-number">' . esc_html( $item['booking_number'] ) . '</span>';
		if ( in_array( (int) $item['id'], $this->failed_mail, true ) ) {
			$html .= '<br><span class="seb-mail-failed">' . esc_html__( 'An email could not be sent', 'simple-event-booking' ) . '</span>';
		}

		return $html;
	}

	/**
	 * Status label.
	 *
	 * @param array<string, mixed> $item Booking row.
	 * @return string
	 */
	protected function column_status( $item ) {
		return SEB_Bookings_Page::status_badge( (string) $item['status'] );
	}

	/**
	 * Other columns.
	 *
	 * @param array<string, mixed> $item        Booking row.
	 * @param string               $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'event_date':
				return esc_html( SEB_Booking::format_datetime( (string) $item['event_date'], substr( (string) $item['start_time'], 0, 5 ) ) );
			case 'event':
				return esc_html( SEB_Rest::plain_title( (int) $item['event_id'] ) );
			case 'people':
				$quantities = json_decode( (string) $item['quantities'], true );
				/* translators: %d: number of people. */
				$total = sprintf( _n( '%d person', '%d people', (int) $item['total_people'], 'simple-event-booking' ), (int) $item['total_people'] );

				return esc_html( $total ) . '<br><span class="seb-people">' . esc_html( SEB_Booking::format_people( (int) $item['event_id'], is_array( $quantities ) ? $quantities : array() ) ) . '</span>';
			case 'phone':
				return esc_html( (string) $item['phone'] );
			case 'created_at':
				return esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', (string) $item['created_at'] ) );
			default:
				return '';
		}
	}
}
