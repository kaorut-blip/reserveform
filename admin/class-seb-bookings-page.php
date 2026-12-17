<?php
/**
 * Admin screen: list of bookings, booking details, approval, declining and cancelling.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * The bookings screen.
 *
 * Administrators find it under "Booking Events". Booking staff, who cannot open that menu,
 * get it as a menu of its own. The screen has three views: the list, one booking, and the
 * confirmation before approving, declining or cancelling (with a preview of the email).
 */
final class SEB_Bookings_Page {

	/**
	 * Menu slug.
	 */
	const SLUG = 'seb-bookings';

	/**
	 * Capability for everything on this screen.
	 */
	const CAPABILITY = SEB_Install::CAP_MANAGE_BOOKINGS;

	/**
	 * Bulk action of the list: approve pending bookings and send the confirmation emails.
	 */
	const BULK_APPROVE = 'seb_approve';

	/**
	 * Bulk action of the list: delete bookings without sending emails (administrators only).
	 */
	const BULK_DELETE = 'seb_delete';

	/**
	 * Capability for deleting bookings, which cannot be undone.
	 */
	const DELETE_CAPABILITY = 'manage_options';

	/**
	 * Action for admin-post.php that opens a booking (see open_url()).
	 */
	const OPEN_ACTION = 'seb_open_booking';

	/**
	 * Message typed on the confirmation view, kept for the preview.
	 *
	 * @var string
	 */
	private static $message = '';

	/**
	 * Hooks the menu.
	 *
	 * @return void
	 */
	public static function init() {
		// Listed first among the plugin's screens.
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 5 );
		add_action( 'admin_post_' . self::OPEN_ACTION, array( __CLASS__, 'handle_open' ) );
		add_action( 'admin_post_nopriv_' . self::OPEN_ACTION, 'auth_redirect' );
	}

	/**
	 * Link for emails to the shop. It works for administrators and booking staff, whose screens
	 * have different URLs, and sends people who are not logged in to the login screen.
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	public static function open_url( int $id ): string {
		return add_query_arg(
			array(
				'action' => self::OPEN_ACTION,
				'id'     => $id,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Opens the booking from open_url() on the current user's screen.
	 *
	 * @return void
	 */
	public static function handle_open() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see bookings.', 'simple-event-booking' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only opens a screen.
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		wp_safe_redirect( self::booking_url( $id ) );
		exit;
	}

	/**
	 * URL of a booking's details on the current user's screen.
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	public static function booking_url( int $id ): string {
		return self::url(
			array(
				'view' => 'booking',
				'id'   => $id,
			)
		);
	}

	/**
	 * Whether the current user sees the "Booking Events" menu.
	 *
	 * @return bool
	 */
	public static function in_events_menu(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Adds the screen under "Booking Events", or as the first screen of the booking staff menu.
	 *
	 * @return void
	 */
	public static function add_menu() {
		$title = __( 'Bookings', 'simple-event-booking' );

		$hook = false;
		if ( self::in_events_menu() ) {
			$hook = add_submenu_page( SEB_Event_Type::MENU_SLUG, $title, $title, self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ) );
		} elseif ( current_user_can( self::CAPABILITY ) ) {
			// add_menu_page() does not check the capability itself.
			$hook = add_menu_page( $title, __( 'Booking Management', 'simple-event-booking' ), self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-list-view', 26 );
			// The first item of the menu, named after the screen. The booking status calendar follows.
			add_submenu_page( self::SLUG, $title, $title, self::CAPABILITY, self::SLUG );
		}

		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle_load' ) );
			add_action( 'admin_print_styles-' . $hook, array( __CLASS__, 'enqueue_assets' ) );
		}
	}

	/**
	 * Loads the screen's styles and the confirmation before bulk approval.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		wp_enqueue_style( 'seb-bookings', plugins_url( 'admin/css/seb-bookings.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_enqueue_script( 'seb-bookings', plugins_url( 'admin/js/seb-bookings.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array<string, string|int> $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		$base = self::in_events_menu() ? SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG : 'admin.php?page=' . self::SLUG;

		return add_query_arg( $args, admin_url( $base ) );
	}

	/**
	 * Status shown as a colored label.
	 *
	 * @param string $status Booking status.
	 * @return string HTML.
	 */
	public static function status_badge( string $status ): string {
		$labels = SEB_Booking_Query::status_labels();

		return sprintf( '<span class="seb-status seb-status-%1$s">%2$s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ?? $status ) );
	}

	/**
	 * Whether the current user may delete bookings.
	 *
	 * @return bool
	 */
	public static function can_delete(): bool {
		return current_user_can( self::DELETE_CAPABILITY );
	}

	/**
	 * Handles the bulk actions, deleting and the confirmation form before anything is shown.
	 *
	 * @return void
	 */
	public static function handle_load() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification -- Each branch checks its nonce before anything changes.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$post = self::is_post();

		$bulk = self::process_bulk_request();
		if ( null !== $bulk ) {
			self::redirect( $bulk );
		}

		if ( 'booking' === $view && $post && isset( $_POST['seb_delete'] ) ) {
			$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
			check_admin_referer( self::delete_nonce_action( $id ) );
			self::check_delete_permission();
			self::redirect( self::process_delete( array( $id ) ) );
		}

		if ( 'booking' === $view && $post && isset( $_POST['seb_resend'] ) ) {
			$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
			$log_id = absint( $_POST['seb_resend'] );
			check_admin_referer( self::resend_nonce_action( $log_id ) );
			self::redirect( self::process_resend( $log_id, $id ) );
		}

		if ( SEB_Manual_Booking::VIEW === $view && $post ) {
			// After an error the form is shown again with the input.
			SEB_Manual_Booking::handle_post();
			return;
		}

		if ( SEB_Booking_Edit::VIEW === $view && $post ) {
			// After a preview or an error the form is shown again with the input.
			SEB_Booking_Edit::handle_post();
			return;
		}

		if ( 'confirm' === $view && $post ) {
			$id        = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
			$operation = isset( $_GET['operation'] ) ? sanitize_key( wp_unslash( $_GET['operation'] ) ) : '';
			check_admin_referer( self::nonce_action( $id, $operation ) );

			self::$message = isset( $_POST['seb_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['seb_message'] ) ) : '';
			if ( isset( $_POST['seb_send'] ) ) {
				self::redirect( self::process_operation( $id, $operation, self::$message ) );
			}
			// Otherwise the confirmation view is shown again with the new preview.
			return;
		}

		// Filtering sends the bulk action fields too; drop them from the address.
		if ( ! empty( $_GET['_wp_http_referer'] ) ) {
			self::redirect( self::current_filter_args() );
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * Whether the current request was sent by POST.
	 *
	 * @return bool
	 */
	private static function is_post(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
	}

	/**
	 * Takes the bulk action of the list, if one was sent.
	 *
	 * The bulk action is taken only from a POST request with the nonce of the list: approving needs
	 * the capability of the list, deleting that of administrators. A bulk action in the address (GET),
	 * such as from filtering with a bulk action chosen, is ignored. The filters, sorting and page
	 * shown are kept from the address.
	 *
	 * @return array<string, string|int>|null Query arguments to go to, or null when no bulk action was sent.
	 */
	public static function process_bulk_request(): ?array {
		$bulk = self::requested_bulk_action();
		if ( '' === $bulk || ! self::is_post() ) {
			return null;
		}

		check_admin_referer( 'bulk-seb_bookings' );
		if ( self::BULK_DELETE === $bulk ) {
			self::check_delete_permission();
		} elseif ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to approve bookings.', 'simple-event-booking' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; cast to integers.
		$ids    = isset( $_POST['booking'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['booking'] ) ) : array();
		$result = self::BULK_DELETE === $bulk ? self::process_delete( $ids ) : self::process_bulk( $ids );

		return $result + self::current_filter_args();
	}

	/**
	 * Address the bulk action buttons send the list to: the list as it is filtered, sorted and paged now.
	 *
	 * @return string
	 */
	public static function bulk_action_url(): string {
		return self::url( self::current_filter_args() );
	}

	/**
	 * Bulk action chosen in the list (sent by POST): one of BULK_APPROVE and BULK_DELETE, or '' for none.
	 *
	 * The list has a bulk action menu above (action) and below (action2) the table. If they ask
	 * for different actions, nothing is done.
	 *
	 * @return string
	 */
	private static function requested_bulk_action(): string {
		$actions = array();
		foreach ( array( 'action', 'action2' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is checked before the action is taken.
			$value = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : '';
			if ( in_array( $value, array( self::BULK_APPROVE, self::BULK_DELETE ), true ) ) {
				$actions[ $value ] = true;
			}
		}

		return 1 === count( $actions ) ? (string) array_key_first( $actions ) : '';
	}

	/**
	 * Stops the request unless the current user may delete bookings.
	 *
	 * @return void
	 */
	private static function check_delete_permission() {
		if ( ! self::can_delete() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to delete bookings.', 'simple-event-booking' ), 403 );
		}
	}

	/**
	 * Redirects to the screen and stops.
	 *
	 * @param array<string, string|int> $args Query arguments.
	 * @return void
	 */
	private static function redirect( array $args ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Filters and sorting of the current request, as query arguments.
	 *
	 * @return array<string, string|int>
	 */
	private static function current_filter_args(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
		$filters = SEB_Booking_Query::sanitize_filters( wp_unslash( $_GET ) );
		$args    = SEB_Booking_Query::filter_args( $filters );
		if ( '' !== $filters['status'] ) {
			$args['status'] = $filters['status'];
		}
		foreach ( array( 'orderby', 'order', 'paged' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
				$args[ $key ] = sanitize_key( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $args;
	}

	/**
	 * Nonce action of the confirmation form.
	 *
	 * @param int    $id        Booking ID.
	 * @param string $operation Operation.
	 * @return string
	 */
	public static function nonce_action( int $id, string $operation ): string {
		return 'seb_booking_' . $operation . '_' . $id;
	}

	/**
	 * Nonce action of the delete button of a booking.
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	public static function delete_nonce_action( int $id ): string {
		return 'seb_delete_booking_' . $id;
	}

	/**
	 * Nonce action of a resend button.
	 *
	 * @param int $log_id Row of the mail log.
	 * @return string
	 */
	public static function resend_nonce_action( int $log_id ): string {
		return 'seb_resend_' . $log_id;
	}

	/**
	 * Sends a failed email again. Permission and nonce must already be checked.
	 *
	 * @param int $log_id Row of the mail log.
	 * @param int $id     Booking ID.
	 * @return array<string, string|int> Query arguments for the redirect.
	 */
	public static function process_resend( int $log_id, int $id ): array {
		$result = SEB_Mailer::resend( $log_id, $id );
		if ( is_wp_error( $result ) ) {
			$resent = 'invalid';
		} else {
			$resent = $result ? 'sent' : 'failed';
		}

		return array(
			'view'       => 'booking',
			'id'         => $id,
			'seb_resent' => $resent,
		);
	}

	/**
	 * Approves, declines or cancels one booking and sends the email.
	 * Permission and nonce must already be checked.
	 *
	 * @param int    $id        Booking ID.
	 * @param string $operation One of the keys of OPERATIONS.
	 * @param string $message   Message added to the email.
	 * @return array<string, string|int> Query arguments for the redirect.
	 */
	public static function process_operation( int $id, string $operation, string $message ): array {
		$args = array(
			'view' => 'booking',
			'id'   => $id,
		);
		if ( ! isset( SEB_Booking::OPERATIONS[ $operation ] ) ) {
			return $args + array( 'seb_result' => 'invalid' );
		}

		$result = SEB_Booking::change_status( $id, SEB_Booking::OPERATIONS[ $operation ], $message, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $args + array( 'seb_result' => 'seb_no_shop_phone' === $result->get_error_code() ? 'no_phone' : 'not_changed' );
		}

		return $args + array(
			'seb_result' => $operation,
			'seb_mail'   => $result['mail_sent'] ? 'sent' : 'failed',
		);
	}

	/**
	 * Approves pending bookings and sends the confirmation emails. Permission and nonce must already be checked.
	 *
	 * @param int[] $ids Booking IDs.
	 * @return array<string, int> Query arguments for the redirect: approved, skipped and failed emails.
	 */
	public static function process_bulk( array $ids ): array {
		if ( ! SEB_Settings::has_shop_phone() ) {
			// Nothing is approved; the screen explains why.
			return array( 'seb_no_phone' => 1 );
		}

		$counts = array(
			'seb_approved'    => 0,
			'seb_skipped'     => 0,
			'seb_mail_failed' => 0,
		);

		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			$result = SEB_Booking::change_status( $id, 'approved', '', get_current_user_id() );
			if ( is_wp_error( $result ) ) {
				++$counts['seb_skipped'];
				continue;
			}
			++$counts['seb_approved'];
			if ( ! $result['mail_sent'] ) {
				++$counts['seb_mail_failed'];
			}
		}

		return $counts;
	}

	/**
	 * Deletes bookings without sending emails. Permission and nonce must already be checked.
	 *
	 * @param int[] $ids Booking IDs.
	 * @return array<string, int> Query arguments for the redirect: the number of bookings deleted.
	 */
	public static function process_delete( array $ids ): array {
		$deleted = 0;
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			if ( SEB_Booking::delete( $id ) ) {
				++$deleted;
			}
		}

		return array( 'seb_deleted' => $deleted );
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
		$view      = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$id        = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$operation = isset( $_GET['operation'] ) ? sanitize_key( wp_unslash( $_GET['operation'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$booking = $id > 0 ? SEB_Booking::get( $id ) : null;
		echo '<div class="wrap seb-bookings">';
		if ( 'confirm' === $view && null !== $booking && isset( SEB_Booking::OPERATIONS[ $operation ] ) ) {
			self::render_confirm( $booking, $operation );
		} elseif ( in_array( $view, array( 'booking', 'confirm' ), true ) ) {
			self::render_booking( $booking );
		} elseif ( SEB_Manual_Booking::VIEW === $view ) {
			SEB_Manual_Booking::render();
		} elseif ( SEB_Booking_Edit::VIEW === $view ) {
			SEB_Booking_Edit::render();
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * Renders the list.
	 *
	 * @return void
	 */
	private static function render_list() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$filters = SEB_Booking_Query::sanitize_filters( wp_unslash( $_GET ) );
		require_once SEB_PLUGIN_DIR . 'admin/class-seb-bookings-list-table.php';
		$table = new SEB_Bookings_List_Table( $filters );
		$table->prepare_items();
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Bookings', 'simple-event-booking' ); ?></h1>
		<a href="<?php echo esc_url( SEB_Manual_Booking::url() ); ?>" class="page-title-action"><?php esc_html_e( 'Add manually', 'simple-event-booking' ); ?></a>
		<a href="<?php echo esc_url( SEB_Bookings_Export::url( self::current_filter_args() ) ); ?>" class="page-title-action"><?php esc_html_e( 'Download CSV', 'simple-event-booking' ); ?></a>
		<p class="description"><?php esc_html_e( 'The CSV file has every booking that matches the filters below, on all pages.', 'simple-event-booking' ); ?></p>
		<hr class="wp-header-end">
		<?php self::render_phone_notice(); ?>
		<?php self::render_bulk_notice(); ?>
		<?php self::render_delete_notice(); ?>
		<?php $table->views(); ?>
		<?php
		// Questions before each bulk action, keyed by the action.
		$confirm = array(
			self::BULK_APPROVE => array(
				/* translators: %d: number of bookings. Keep "%d". */
				'one'  => __( 'Approve %d booking and send the confirmation email to the customer?', 'simple-event-booking' ),
				/* translators: %d: number of bookings. Keep "%d". */
				'many' => __( 'Approve %d bookings and send the confirmation emails to the customers?', 'simple-event-booking' ),
				'none' => __( 'Select the bookings to approve.', 'simple-event-booking' ),
			),
		);
		if ( self::can_delete() ) {
			$confirm[ self::BULK_DELETE ] = array(
				'one'  => self::delete_question( false ),
				'many' => self::delete_question( true ),
				'none' => __( 'Select the bookings to delete.', 'simple-event-booking' ),
			);
		}
		?>
		<form method="get" action="<?php echo esc_url( admin_url( self::in_events_menu() ? 'edit.php' : 'admin.php' ) ); ?>" data-seb-bulk-confirm="<?php echo esc_attr( wp_json_encode( $confirm ) ); ?>">
			<?php if ( self::in_events_menu() ) : ?>
				<input type="hidden" name="post_type" value="<?php echo esc_attr( SEB_Event_Type::POST_TYPE ); ?>">
			<?php endif; ?>
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<?php if ( '' !== $filters['status'] ) : ?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $filters['status'] ); ?>">
			<?php endif; ?>
			<?php $table->search_box( __( 'Search bookings', 'simple-event-booking' ), 'seb-booking' ); ?>
			<p class="description seb-search-help"><?php esc_html_e( 'Search by name, reading, phone number, email address or booking number.', 'simple-event-booking' ); ?></p>
			<?php $table->display(); ?>
		</form>
		<?php
	}

	/**
	 * Explains that nothing can be approved while the shop phone number is missing.
	 *
	 * @return void
	 */
	private static function render_phone_notice() {
		if ( SEB_Settings::has_shop_phone() ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html__( 'Bookings cannot be approved until the shop phone number is set, because the confirmation email must include it.', 'simple-event-booking' ) . ' ';
		if ( current_user_can( SEB_Settings_Page::CAPABILITY ) ) {
			echo '<a href="' . esc_url( admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . SEB_Settings_Page::SLUG ) ) . '">' . esc_html__( 'Open Settings', 'simple-event-booking' ) . '</a>';
		} else {
			echo esc_html__( 'Please ask an administrator to set it in Settings.', 'simple-event-booking' );
		}
		echo '</p></div>';
	}

	/**
	 * Renders the result of a bulk approval.
	 *
	 * @return void
	 */
	private static function render_bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only result parameters.
		if ( ! isset( $_GET['seb_approved'] ) ) {
			return;
		}
		$approved = absint( $_GET['seb_approved'] );
		$skipped  = isset( $_GET['seb_skipped'] ) ? absint( $_GET['seb_skipped'] ) : 0;
		$failed   = isset( $_GET['seb_mail_failed'] ) ? absint( $_GET['seb_mail_failed'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		/* translators: %d: number of bookings. */
		$messages = array( sprintf( _n( 'Approved %d booking and sent the confirmation email.', 'Approved %d bookings and sent the confirmation emails.', $approved, 'simple-event-booking' ), $approved ) );
		if ( $skipped > 0 ) {
			/* translators: %d: number of bookings. */
			$messages[] = sprintf( _n( '%d booking was not approved because it is no longer pending.', '%d bookings were not approved because they are no longer pending.', $skipped, 'simple-event-booking' ), $skipped );
		}
		if ( $failed > 0 ) {
			/* translators: %d: number of emails. */
			$messages[] = sprintf( _n( '%d email could not be sent.', '%d emails could not be sent.', $failed, 'simple-event-booking' ), $failed );
		}

		$class = ( $skipped > 0 || $failed > 0 ) ? 'notice-warning' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible">';
		foreach ( $messages as $message ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Question before deleting bookings, with "%d" for the number.
	 *
	 * @param bool $many Whether more than one booking is deleted.
	 * @return string
	 */
	private static function delete_question( bool $many ): string {
		return $many
			/* translators: %d: number of bookings. Keep "%d". */
			? __( 'Delete %d bookings? No emails will be sent. This cannot be undone.', 'simple-event-booking' )
			/* translators: %d: number of bookings. Keep "%d". */
			: __( 'Delete %d booking? No email will be sent. This cannot be undone.', 'simple-event-booking' );
	}

	/**
	 * Renders the number of bookings deleted.
	 *
	 * @return void
	 */
	private static function render_delete_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only result parameter.
		if ( ! isset( $_GET['seb_deleted'] ) ) {
			return;
		}
		$deleted = absint( $_GET['seb_deleted'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		/* translators: %d: number of bookings. */
		$text = sprintf( _n( 'Deleted %d booking. No email was sent.', 'Deleted %d bookings. No emails were sent.', $deleted, 'simple-event-booking' ), $deleted );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Renders the button that deletes the booking (administrators only).
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return void
	 */
	private static function render_delete_form( array $booking ) {
		if ( ! self::can_delete() ) {
			return;
		}

		$id     = (int) $booking['id'];
		$action = self::url(
			array(
				'view' => 'booking',
				'id'   => $id,
			)
		);
		?>
		<h2><?php esc_html_e( 'Delete this booking', 'simple-event-booking' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Deletes the booking and its email history, for example a test booking. No email is sent to the customer or the shop. This cannot be undone.', 'simple-event-booking' ); ?></p>
		<form method="post" action="<?php echo esc_url( $action ); ?>" data-seb-confirm="<?php echo esc_attr( sprintf( self::delete_question( false ), 1 ) ); ?>">
			<?php wp_nonce_field( self::delete_nonce_action( $id ) ); ?>
			<p><button type="submit" name="seb_delete" value="1" class="button button-link-delete"><?php esc_html_e( 'Delete this booking', 'simple-event-booking' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Renders one booking with the buttons for the next step.
	 *
	 * @param array<string, mixed>|null $booking Booking from SEB_Booking::get().
	 * @return void
	 */
	private static function render_booking( ?array $booking ) {
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Booking', 'simple-event-booking' ); ?></h1>
		<a class="page-title-action" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Back to the list', 'simple-event-booking' ); ?></a>
		<hr class="wp-header-end">
		<?php
		if ( null === $booking ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This booking was not found.', 'simple-event-booking' ) . '</p></div>';
			return;
		}

		if ( 'pending' === $booking['status'] ) {
			self::render_phone_notice();
		}
		self::render_result_notice();
		self::render_details( $booking );

		$buttons = array(
			'approve' => __( 'Approve', 'simple-event-booking' ),
			'decline' => __( 'Decline', 'simple-event-booking' ),
			'cancel'  => __( 'Cancel booking', 'simple-event-booking' ),
		);
		echo '<p class="seb-actions">';
		foreach ( $buttons as $operation => $label ) {
			if ( SEB_Booking::can_change_status( (string) $booking['status'], SEB_Booking::OPERATIONS[ $operation ] ) ) {
				$url = self::url(
					array(
						'view'      => 'confirm',
						'id'        => (int) $booking['id'],
						'operation' => $operation,
					)
				);
				printf( '<a class="button%1$s" href="%2$s">%3$s</a> ', 'approve' === $operation ? ' button-primary' : '', esc_url( $url ), esc_html( $label ) );
			}
		}
		if ( SEB_Booking::can_edit( (string) $booking['status'] ) && ! SEB_Privacy::is_anonymized( $booking ) ) {
			printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( SEB_Booking_Edit::url( (int) $booking['id'] ) ), esc_html__( 'Change the booking', 'simple-event-booking' ) );
		}
		echo '</p>';

		self::render_mail_log( $booking );
		self::render_delete_form( $booking );
	}

	/**
	 * Renders the emails sent about a booking, with a resend button for failed ones.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return void
	 */
	private static function render_mail_log( array $booking ) {
		$log    = SEB_Mailer::get_log( (int) $booking['id'] );
		$types  = SEB_Mailer::type_labels();
		$action = self::url(
			array(
				'view' => 'booking',
				'id'   => (int) $booking['id'],
			)
		);
		?>
		<h2><?php esc_html_e( 'Emails', 'simple-event-booking' ); ?></h2>
		<?php if ( array() === $log ) : ?>
			<p><?php esc_html_e( 'No emails have been sent for this booking.', 'simple-event-booking' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped seb-mail-log">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Sent at', 'simple-event-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Email', 'simple-event-booking' ); ?></th>
					<th scope="col"><?php echo esc_html_x( 'To', 'email recipient', 'simple-event-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Result', 'simple-event-booking' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $log as $row ) : ?>
					<tr>
						<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', (string) $row['sent_at'] ) ); ?></td>
						<td>
							<?php echo esc_html( $types[ $row['mail_type'] ] ?? $row['mail_type'] ); ?>
							<?php if ( null !== $row['message'] ) : ?>
								<br><span class="seb-log-message"><?php echo esc_html( __( 'Message:', 'simple-event-booking' ) . ' ' . wp_trim_words( (string) $row['message'], 20 ) ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $row['recipient'] ); ?></td>
						<td>
							<?php if ( 'sent' === $row['result'] ) : ?>
								<span class="seb-log-sent"><?php esc_html_e( 'Sent', 'simple-event-booking' ); ?></span>
							<?php else : ?>
								<span class="seb-log-failed"><?php esc_html_e( 'Failed', 'simple-event-booking' ); ?></span>
								<br><span class="seb-log-error"><?php echo esc_html( (string) $row['error_message'] ); ?></span>
								<?php if ( $row['resent'] ) : ?>
									<br><?php esc_html_e( 'Sent again later.', 'simple-event-booking' ); ?>
								<?php elseif ( $row['resendable'] ) : ?>
									<form method="post" action="<?php echo esc_url( $action ); ?>">
										<?php wp_nonce_field( self::resend_nonce_action( $row['id'] ) ); ?>
										<button type="submit" name="seb_resend" value="<?php echo esc_attr( (string) $row['id'] ); ?>" class="button button-small"><?php esc_html_e( 'Send again', 'simple-event-booking' ); ?></button>
									</form>
								<?php elseif ( 'reminder' === $row['mail_type'] ) : ?>
									<br><?php esc_html_e( 'A reminder can be sent again only on the day before the event, while the booking is confirmed.', 'simple-event-booking' ); ?>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'An email sent again uses the current template and booking details.', 'simple-event-booking' ); ?></p>
		<?php
	}

	/**
	 * Renders the result of approving, declining or cancelling.
	 *
	 * @return void
	 */
	private static function render_result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only result parameters.
		$result = isset( $_GET['seb_result'] ) ? sanitize_key( wp_unslash( $_GET['seb_result'] ) ) : '';
		$mail   = isset( $_GET['seb_mail'] ) ? sanitize_key( wp_unslash( $_GET['seb_mail'] ) ) : '';
		$resent = isset( $_GET['seb_resent'] ) ? sanitize_key( wp_unslash( $_GET['seb_resent'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$resent_texts = array(
			'sent'    => array( 'notice-success is-dismissible', __( 'The email was sent again.', 'simple-event-booking' ) ),
			'failed'  => array( 'notice-error', __( 'The email could not be sent again. Check the mail settings of the site, or contact the customer in another way.', 'simple-event-booking' ) ),
			'invalid' => array( 'notice-error', __( 'This email cannot be sent again.', 'simple-event-booking' ) ),
		);
		if ( isset( $resent_texts[ $resent ] ) ) {
			printf( '<div class="notice %1$s"><p>%2$s</p></div>', esc_attr( $resent_texts[ $resent ][0] ), esc_html( $resent_texts[ $resent ][1] ) );
		}

		$texts = array(
			'added'       => __( 'The booking was added as confirmed. No email was sent to the customer.', 'simple-event-booking' ),
			'changed'     => __( 'The booking was changed.', 'simple-event-booking' ),
			'approve'     => __( 'The booking was approved.', 'simple-event-booking' ),
			'decline'     => __( 'The booking was declined.', 'simple-event-booking' ),
			'cancel'      => __( 'The booking was cancelled.', 'simple-event-booking' ),
			'not_changed' => __( 'The status was not changed, because someone else changed it first. Please check the booking again.', 'simple-event-booking' ),
			'invalid'     => __( 'This operation is not available.', 'simple-event-booking' ),
			'no_phone'    => __( 'The booking was not approved, because the shop phone number is not set.', 'simple-event-booking' ),
		);
		if ( ! isset( $texts[ $result ] ) ) {
			return;
		}

		$error = in_array( $result, array( 'not_changed', 'invalid', 'no_phone' ), true ) || 'failed' === $mail;
		$text  = $texts[ $result ];
		if ( 'sent' === $mail ) {
			$text .= ' ' . __( 'The email was sent to the customer.', 'simple-event-booking' );
		} elseif ( 'failed' === $mail ) {
			$text .= ' ' . __( 'The email could not be sent. Please contact the customer in another way.', 'simple-event-booking' );
		} elseif ( 'none' === $mail ) {
			$text .= ' ' . __( 'No email was sent to the customer.', 'simple-event-booking' );
		}

		printf( '<div class="notice %1$s"><p>%2$s</p></div>', $error ? 'notice-error' : 'notice-success is-dismissible', esc_html( $text ) );
	}

	/**
	 * Renders the booking as a table.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return void
	 */
	private static function render_details( array $booking ) {
		if ( preg_match( '/^ahb:(\d+):/', (string) ( $booking['source_key'] ?? '' ), $source ) ) {
			/* translators: %s: number of the submission in the other plugin. */
			$through = sprintf( __( 'Imported from Appointment Hour Booking (submission #%s)', 'simple-event-booking' ), $source[1] );
		} elseif ( empty( $booking['created_by'] ) ) {
			$through = __( 'Booking form', 'simple-event-booking' );
		} else {
			/* translators: %s: date and user, such as "January 5, 2027 10:00 by Staff". */
			$through = sprintf( __( 'Added manually (%s)', 'simple-event-booking' ), self::by_whom( (int) $booking['created_by'], (string) $booking['created_at'] ) );
		}

		$rows = array_merge(
			array(
				array( __( 'Booking number', 'simple-event-booking' ), (string) $booking['booking_number'] ),
			),
			SEB_Booking::detail_rows( $booking ),
			array(
				array( __( 'Received', 'simple-event-booking' ), mysql2date( get_option( 'date_format' ) . ' H:i', (string) $booking['created_at'] ) ),
				array( __( 'Received through', 'simple-event-booking' ), $through ),
			)
		);
		if ( null !== $booking['approved_at'] && null === $booking['approved_by'] && null !== $booking['source_key'] ) {
			$rows[] = array( __( 'Approved', 'simple-event-booking' ), __( 'Before the import (time and person are not known)', 'simple-event-booking' ) );
		} elseif ( null !== $booking['approved_at'] ) {
			$rows[] = array( __( 'Approved', 'simple-event-booking' ), self::by_whom( (int) $booking['approved_by'], (string) $booking['approved_at'] ) );
		}
		if ( null !== $booking['changed_at'] ) {
			$rows[] = array( __( 'Details changed', 'simple-event-booking' ), self::by_whom( (int) $booking['changed_by'], (string) $booking['changed_at'] ) );
		}
		if ( null !== $booking['updated_at'] && in_array( $booking['status'], array( 'declined', 'cancelled' ), true ) ) {
			$label  = 'declined' === $booking['status'] ? __( 'Declined', 'simple-event-booking' ) : __( 'Cancelled', 'simple-event-booking' );
			$rows[] = array( $label, self::by_whom( (int) $booking['updated_by'], (string) $booking['updated_at'] ) );
		}
		if ( SEB_Privacy::is_anonymized( $booking ) ) {
			$rows[] = array( __( 'Personal data anonymized', 'simple-event-booking' ), mysql2date( get_option( 'date_format' ) . ' H:i', (string) $booking['anonymized_at'] ) );
		}
		?>
		<table class="widefat striped seb-booking-details">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'simple-event-booking' ); ?></th>
					<td><?php echo wp_kses_post( self::status_badge( (string) $booking['status'] ) ); ?></td>
				</tr>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row[0] ); ?></th>
						<td><?php echo nl2br( esc_html( $row[1] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * "Date by user" for the details table.
	 *
	 * @param int    $user_id User ID.
	 * @param string $date    Date and time (site time zone).
	 * @return string
	 */
	private static function by_whom( int $user_id, string $date ): string {
		$user = get_userdata( $user_id );
		$name = $user ? $user->display_name : __( 'Unknown user', 'simple-event-booking' );

		/* translators: 1: date and time, 2: user name. */
		return sprintf( __( '%1$s by %2$s', 'simple-event-booking' ), mysql2date( get_option( 'date_format' ) . ' H:i', $date ), $name );
	}

	/**
	 * Renders the confirmation: a message field, the email preview and the send button.
	 *
	 * @param array<string, mixed> $booking   Booking from SEB_Booking::get().
	 * @param string               $operation One of the keys of OPERATIONS.
	 * @return void
	 */
	private static function render_confirm( array $booking, string $operation ) {
		$status   = SEB_Booking::OPERATIONS[ $operation ];
		$back_url = self::url(
			array(
				'view' => 'booking',
				'id'   => (int) $booking['id'],
			)
		);
		$titles   = array(
			'approve' => __( 'Approve this booking', 'simple-event-booking' ),
			'decline' => __( 'Decline this booking', 'simple-event-booking' ),
			'cancel'  => __( 'Cancel this booking', 'simple-event-booking' ),
		);
		$sends    = array(
			'approve' => __( 'Approve and send the email', 'simple-event-booking' ),
			'decline' => __( 'Decline and send the email', 'simple-event-booking' ),
			'cancel'  => __( 'Cancel and send the email', 'simple-event-booking' ),
		);
		?>
		<h1><?php echo esc_html( $titles[ $operation ] ); ?></h1>
		<?php
		if ( ! SEB_Booking::can_change_status( (string) $booking['status'], $status ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This operation is not available for the current status.', 'simple-event-booking' ) . '</p></div>';
			echo '<p><a class="button" href="' . esc_url( $back_url ) . '">' . esc_html__( 'Back to the booking', 'simple-event-booking' ) . '</a></p>';
			return;
		}

		if ( 'approved' === $status && ! SEB_Settings::has_shop_phone() ) {
			self::render_phone_notice();
			echo '<p><a class="button" href="' . esc_url( $back_url ) . '">' . esc_html__( 'Back to the booking', 'simple-event-booking' ) . '</a></p>';
			return;
		}

		$mail     = SEB_Mailer::compose( $booking, $status, self::$message );
		$form_url = self::url(
			array(
				'view'      => 'confirm',
				'id'        => (int) $booking['id'],
				'operation' => $operation,
			)
		);
		?>
		<p>
			<?php
			printf(
				/* translators: 1: customer name, 2: date and time, 3: event. */
				esc_html__( '%1$s — %2$s, %3$s', 'simple-event-booking' ),
				esc_html( (string) $booking['name'] ),
				esc_html( SEB_Booking::format_datetime( (string) $booking['event_date'], (string) $booking['start_time'] ) ),
				esc_html( SEB_Rest::plain_title( (int) $booking['event_id'] ) )
			);
			?>
		</p>
		<form method="post" action="<?php echo esc_url( $form_url ); ?>">
			<?php wp_nonce_field( self::nonce_action( (int) $booking['id'], $operation ) ); ?>
			<p>
				<label for="seb-message"><strong><?php esc_html_e( 'Message to add to the email (optional)', 'simple-event-booking' ); ?></strong></label><br>
				<textarea id="seb-message" name="seb_message" class="large-text" rows="4"><?php echo esc_textarea( self::$message ); ?></textarea>
				<span class="description">
					<?php
					printf(
						/* translators: %s: placeholder for the message. */
						esc_html__( 'Inserted where the email template has %s. The template can be changed in Settings.', 'simple-event-booking' ),
						'<code>' . esc_html( SEB_Mailer::tag( 'message' ) ) . '</code>'
					);
					?>
				</span>
			</p>
			<p><button type="submit" name="seb_preview" value="1" class="button"><?php esc_html_e( 'Update the preview', 'simple-event-booking' ); ?></button></p>

			<h2><?php esc_html_e( 'Email preview', 'simple-event-booking' ); ?></h2>
			<table class="widefat seb-mail-preview">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html_x( 'To', 'email recipient', 'simple-event-booking' ); ?></th>
						<td><?php echo esc_html( implode( ', ', $mail['to'] ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Subject', 'simple-event-booking' ); ?></th>
						<td><?php echo esc_html( $mail['subject'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Body', 'simple-event-booking' ); ?></th>
						<td><pre><?php echo esc_html( $mail['body'] ); ?></pre></td>
					</tr>
				</tbody>
			</table>

			<p class="submit">
				<button type="submit" name="seb_send" value="1" class="button button-primary"><?php echo esc_html( $sends[ $operation ] ); ?></button>
				<a class="button" href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Back to the booking', 'simple-event-booking' ); ?></a>
			</p>
		</form>
		<?php
	}
}
