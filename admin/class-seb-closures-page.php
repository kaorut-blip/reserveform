<?php
/**
 * Admin screen: closures calendar and bulk registration.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Booking Events → Closures" screen for administrators.
 */
final class SEB_Closures_Page {

	/**
	 * Menu slug.
	 */
	const SLUG = 'seb-closures';

	/**
	 * Capability: the "Booking Events" menu is for administrators only.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Form action (admin-post.php) and nonce action for toggling one date.
	 */
	const TOGGLE_ACTION = 'seb_toggle_closure';

	/**
	 * Form action (admin-post.php) and nonce action for bulk changes.
	 */
	const BULK_ACTION = 'seb_bulk_closures';

	/**
	 * Form action (admin-post.php) and nonce action for removing all upcoming closures of a target.
	 */
	const CLEAR_ACTION = 'seb_clear_closures';

	/**
	 * Form action (admin-post.php) and nonce action for saving the booking window of a target.
	 */
	const WINDOW_ACTION = 'seb_save_booking_window';

	/**
	 * Hooks the menu, form handlers and styles.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_' . self::TOGGLE_ACTION, array( __CLASS__, 'handle_toggle' ) );
		add_action( 'admin_post_' . self::BULK_ACTION, array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_' . self::CLEAR_ACTION, array( __CLASS__, 'handle_clear' ) );
		add_action( 'admin_post_' . self::WINDOW_ACTION, array( __CLASS__, 'handle_window' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Adds the Closures screen under "Booking Events".
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_submenu_page(
			SEB_Event_Type::MENU_SLUG,
			__( 'Closures', 'simple-event-booking' ),
			__( 'Closures', 'simple-event-booking' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Loads the screen styles and the script that asks before removing all upcoming closures.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( SEB_Event_Type::POST_TYPE . '_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'seb-closures', plugins_url( 'admin/css/seb-closures.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_enqueue_script( 'seb-closures', plugins_url( 'admin/js/seb-closures.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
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
		$month    = self::parse_month( isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '' );
		$target   = SEB_Closures::parse_target( isset( $_GET['target'] ) ? sanitize_text_field( wp_unslash( $_GET['target'] ) ) : 'all' );
		$message  = isset( $_GET['seb_message'] ) ? sanitize_key( wp_unslash( $_GET['seb_message'] ) ) : '';
		$count    = isset( $_GET['seb_count'] ) ? absint( $_GET['seb_count'] ) : 0;
		$selected = isset( $_GET['seb_date'] ) ? sanitize_text_field( wp_unslash( $_GET['seb_date'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( false === $target ) {
			$target = null;
		}
		$events = self::get_events();
		?>
		<div class="wrap seb-closures-page">
			<h1><?php esc_html_e( 'Closures', 'simple-event-booking' ); ?></h1>

			<?php self::render_message( $message, $count, $selected ); ?>

			<form method="get" class="seb-closures-filter">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( SEB_Event_Type::POST_TYPE ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="seb-closures-target"><?php esc_html_e( 'Target', 'simple-event-booking' ); ?></label>
				<?php self::render_target_select( 'seb-closures-target', 'target', $target, $events ); ?>
				<label for="seb-closures-month"><?php esc_html_e( 'Month', 'simple-event-booking' ); ?></label>
				<input type="month" id="seb-closures-month" name="month" value="<?php echo esc_attr( $month->format( 'Y-m' ) ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'simple-event-booking' ); ?></button>
			</form>

			<?php self::render_calendar( $month, $target ); ?>

			<h2><?php esc_html_e( 'Booking period', 'simple-event-booking' ); ?></h2>
			<?php self::render_window_form( $target, $month ); ?>

			<h2><?php esc_html_e( 'Add or remove closures in bulk', 'simple-event-booking' ); ?></h2>
			<?php self::render_bulk_form( $target, $month, $events ); ?>

			<h2><?php esc_html_e( 'Remove all upcoming closures', 'simple-event-booking' ); ?></h2>
			<?php self::render_clear_form( $target, $month ); ?>
		</div>
		<?php
	}

	/**
	 * Renders the month calendar. Each date is a submit button that toggles the closure.
	 *
	 * @param DateTimeImmutable $month    First day of the month.
	 * @param int|null          $event_id Target event, or null for all events.
	 * @return void
	 */
	public static function render_calendar( DateTimeImmutable $month, ?int $event_id ) {
		global $wp_locale;

		$from          = $month->format( 'Y-m-01' );
		$to            = $month->format( 'Y-m-t' );
		$holidays      = SEB_Closures::get_holiday_names( $from, $to );
		$all_closed    = array();
		$event_closed  = array();
		$start_of_week = (int) get_option( 'start_of_week', 0 );
		$today         = wp_date( 'Y-m-d' );

		foreach ( SEB_Closures::get_closures( $from, $to ) as $closure ) {
			if ( null === $closure['event_id'] ) {
				$all_closed[ $closure['closure_date'] ] = true;
			} else {
				$event_closed[ $closure['closure_date'] ][ (int) $closure['event_id'] ] = true;
			}
		}

		$prev = add_query_arg( 'month', $month->modify( '-1 month' )->format( 'Y-m' ), self::page_url( $event_id ) );
		$next = add_query_arg( 'month', $month->modify( '+1 month' )->format( 'Y-m' ), self::page_url( $event_id ) );
		?>
		<div class="seb-closures-nav">
			<a class="button" href="<?php echo esc_url( $prev ); ?>"><?php esc_html_e( '&laquo; Previous month', 'simple-event-booking' ); ?></a>
			<h2 class="seb-closures-month"><?php echo esc_html( wp_date( _x( 'F Y', 'closures calendar month', 'simple-event-booking' ), $month->getTimestamp() ) ); ?></h2>
			<a class="button" href="<?php echo esc_url( $next ); ?>"><?php esc_html_e( 'Next month &raquo;', 'simple-event-booking' ); ?></a>
		</div>

		<p class="description"><?php esc_html_e( 'Click a date to switch it between open and closed for the selected target.', 'simple-event-booking' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::TOGGLE_ACTION ); ?>">
			<input type="hidden" name="target" value="<?php echo esc_attr( null === $event_id ? 'all' : (string) $event_id ); ?>">
			<?php wp_nonce_field( self::TOGGLE_ACTION ); ?>
			<table class="seb-closures-calendar">
				<thead>
					<tr>
						<?php for ( $i = 0; $i < 7; $i++ ) : ?>
							<th scope="col"><?php echo esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( ( $start_of_week + $i ) % 7 ) ) ); ?></th>
						<?php endfor; ?>
					</tr>
				</thead>
				<tbody>
					<tr>
						<?php
						$offset = ( (int) $month->format( 'w' ) - $start_of_week + 7 ) % 7;
						for ( $i = 0; $i < $offset; $i++ ) {
							echo '<td class="seb-day is-empty"></td>';
						}

						$days = (int) $month->format( 't' );
						for ( $d = 1; $d <= $days; $d++ ) {
							$day  = $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $d );
							$date = $day->format( 'Y-m-d' );

							self::render_day(
								$day,
								$event_id,
								isset( $all_closed[ $date ] ),
								$event_closed[ $date ] ?? array(),
								$holidays[ $date ] ?? '',
								$date === $today
							);

							if ( 0 === ( $offset + $d ) % 7 && $d < $days ) {
								echo '</tr><tr>';
							}
						}

						$trailing = ( 7 - ( $offset + $days ) % 7 ) % 7;
						for ( $i = 0; $i < $trailing; $i++ ) {
							echo '<td class="seb-day is-empty"></td>';
						}
						?>
					</tr>
				</tbody>
			</table>
		</form>
		<?php
	}

	/**
	 * Renders one date cell.
	 *
	 * @param DateTimeImmutable $day          Date.
	 * @param int|null          $event_id     Target event, or null for all events.
	 * @param bool              $all_closed   Closed for all events.
	 * @param array<int, true>  $event_closed Event-specific closures on this date, keyed by event ID.
	 * @param string            $holiday      Public holiday name, or ''.
	 * @param bool              $is_today     Whether the date is today.
	 * @return void
	 */
	private static function render_day( DateTimeImmutable $day, ?int $event_id, bool $all_closed, array $event_closed, string $holiday, bool $is_today ) {
		$classes  = array( 'seb-day' );
		$disabled = false;

		if ( null === $event_id ) {
			$pressed = $all_closed;
			if ( $all_closed ) {
				$state = __( 'Closed (all events)', 'simple-event-booking' );
			} elseif ( array() !== $event_closed ) {
				/* translators: %d: number of events */
				$state     = sprintf( _n( '%d event closed', '%d events closed', count( $event_closed ), 'simple-event-booking' ), count( $event_closed ) );
				$classes[] = 'is-partly-closed';
			} else {
				$state = '';
			}
		} elseif ( $all_closed ) {
			$pressed  = true;
			$disabled = true;
			$state    = __( 'Closed (all events)', 'simple-event-booking' );
		} else {
			$pressed = isset( $event_closed[ $event_id ] );
			$state   = $pressed ? __( 'Closed', 'simple-event-booking' ) : '';
		}

		if ( $pressed ) {
			$classes[] = 'is-closed';
		}
		if ( '' !== $holiday ) {
			$classes[] = 'is-holiday';
		}
		if ( $is_today ) {
			$classes[] = 'is-today';
		}

		?>
		<td class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>">
			<button type="submit" name="date" value="<?php echo esc_attr( $day->format( 'Y-m-d' ) ); ?>"
				aria-pressed="<?php echo esc_attr( $pressed ? 'true' : 'false' ); ?>"
				<?php disabled( $disabled ); ?>>
				<span class="seb-day-number" aria-hidden="true"><?php echo esc_html( $day->format( 'j' ) ); ?></span>
				<span class="screen-reader-text"><?php echo esc_html( wp_date( get_option( 'date_format' ), $day->getTimestamp() ) ); ?></span>
				<?php if ( '' !== $holiday ) : ?>
					<span class="seb-day-holiday"><?php echo esc_html( $holiday ); ?></span>
				<?php endif; ?>
				<?php if ( '' !== $state ) : ?>
					<span class="seb-day-state"><?php echo esc_html( $state ); ?></span>
				<?php endif; ?>
			</button>
		</td>
		<?php
	}

	/**
	 * Renders the bulk add/remove form.
	 *
	 * @param int|null          $event_id Default target.
	 * @param DateTimeImmutable $month    Month shown (used for defaults and returning to it).
	 * @param WP_Post[]         $events   Events for the target list.
	 * @return void
	 */
	private static function render_bulk_form( ?int $event_id, DateTimeImmutable $month, array $events ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="seb-closures-bulk">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::BULK_ACTION ); ?>">
			<input type="hidden" name="month" value="<?php echo esc_attr( $month->format( 'Y-m' ) ); ?>">
			<?php wp_nonce_field( self::BULK_ACTION ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="seb-bulk-target"><?php esc_html_e( 'Target', 'simple-event-booking' ); ?></label></th>
					<td><?php self::render_target_select( 'seb-bulk-target', 'target', $event_id, $events ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="seb-bulk-from"><?php esc_html_e( 'Period', 'simple-event-booking' ); ?></label></th>
					<td>
						<input type="date" id="seb-bulk-from" name="from" required value="<?php echo esc_attr( $month->format( 'Y-m-01' ) ); ?>">
						<span aria-hidden="true">&ndash;</span>
						<input type="date" id="seb-bulk-to" name="to" required value="<?php echo esc_attr( $month->format( 'Y-m-t' ) ); ?>" aria-label="<?php esc_attr_e( 'To', 'simple-event-booking' ); ?>">
						<p class="description"><?php esc_html_e( 'Up to 366 days.', 'simple-event-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Days', 'simple-event-booking' ); ?></th>
					<td>
						<fieldset class="seb-weekdays">
							<legend class="screen-reader-text"><?php esc_html_e( 'Days', 'simple-event-booking' ); ?></legend>
							<?php foreach ( SEB_Schedule_Meta_Box::day_labels() as $code => $label ) : ?>
								<label><input type="checkbox" name="days[]" value="<?php echo esc_attr( (string) $code ); ?>"> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Leave all unchecked to apply to every day in the period. "Holiday" means the public holidays in the holiday list.', 'simple-event-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="seb-bulk-reason"><?php esc_html_e( 'Reason (optional)', 'simple-event-booking' ); ?></label></th>
					<td><input type="text" id="seb-bulk-reason" name="reason" class="regular-text"></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Action', 'simple-event-booking' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="bulk_action" value="add" checked> <?php esc_html_e( 'Close these days', 'simple-event-booking' ); ?></label><br>
							<label><input type="radio" name="bulk_action" value="remove"> <?php esc_html_e( 'Open these days (remove closures)', 'simple-event-booking' ); ?></label>
						</fieldset>
					</td>
				</tr>
			</table>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Apply', 'simple-event-booking' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Renders the form that sets how far ahead the target can be booked.
	 *
	 * @param int|null          $event_id Target shown on the screen, or null for all events.
	 * @param DateTimeImmutable $month    Month shown (to return to it).
	 * @return void
	 */
	public static function render_window_form( ?int $event_id, DateTimeImmutable $month ) {
		$now    = new DateTimeImmutable( 'now', wp_timezone() );
		$global = SEB_Booking_Window::get_global();
		$own    = null === $event_id ? $global : SEB_Booking_Window::get_event( $event_id );

		if ( null === $event_id ) {
			$mode = 0 === $global ? 'none' : 'months';
		} elseif ( null === $own ) {
			$mode = 'inherit';
		} else {
			$mode = 0 === $own ? 'none' : 'months';
		}
		$months    = ( null !== $own && $own > 0 ) ? $own : 3;
		$effective = null === $event_id ? $global : SEB_Booking_Window::months_for( $event_id );
		$last_date = SEB_Booking_Window::last_date( $effective, $now );
		$day       = null === $last_date ? null : SEB_Schedule::parse_date( $last_date );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="seb-booking-window">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::WINDOW_ACTION ); ?>">
			<input type="hidden" name="target" value="<?php echo esc_attr( null === $event_id ? 'all' : (string) $event_id ); ?>">
			<input type="hidden" name="month" value="<?php echo esc_attr( $month->format( 'Y-m' ) ); ?>">
			<?php wp_nonce_field( self::WINDOW_ACTION ); ?>
			<p class="description"><?php esc_html_e( 'Customers can book sessions only up to this date. Sessions after it are not shown on the booking calendar. Staff can still add bookings after a warning.', 'simple-event-booking' ); ?></p>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Booking period', 'simple-event-booking' ); ?></legend>
				<?php if ( null !== $event_id ) : ?>
					<label>
						<input type="radio" name="window_mode" value="inherit" <?php checked( 'inherit', $mode ); ?>>
						<?php
						echo esc_html(
							0 === $global
								? __( 'Use the setting for all events (now: no limit)', 'simple-event-booking' )
								/* translators: %d: number of months */
								: sprintf( _n( 'Use the setting for all events (now: up to %d month from today)', 'Use the setting for all events (now: up to %d months from today)', $global, 'simple-event-booking' ), $global )
						);
						?>
					</label><br>
				<?php endif; ?>
				<label><input type="radio" name="window_mode" value="none" <?php checked( 'none', $mode ); ?>> <?php esc_html_e( 'No limit', 'simple-event-booking' ); ?></label><br>
				<label>
					<input type="radio" name="window_mode" value="months" <?php checked( 'months', $mode ); ?>>
					<?php echo esc_html_x( 'Up to', 'before the number of months of the booking period', 'simple-event-booking' ); ?>
				</label>
				<input type="number" name="window_months" min="1" max="<?php echo esc_attr( (string) SEB_Booking_Window::MAX_MONTHS ); ?>" step="1" class="small-text" value="<?php echo esc_attr( (string) $months ); ?>" aria-label="<?php esc_attr_e( 'Months', 'simple-event-booking' ); ?>">
				<?php echo esc_html_x( 'months from today, until the same day of that month (1 to 12)', 'after the number of months of the booking period', 'simple-event-booking' ); ?>
			</fieldset>
			<p>
				<?php
				echo esc_html(
					null === $day
						? __( 'Last date that can be booked now: no limit', 'simple-event-booking' )
						/* translators: %s: date */
						: sprintf( __( 'Last date that can be booked now: %s', 'simple-event-booking' ), wp_date( get_option( 'date_format' ), $day->getTimestamp() ) )
				);
				?>
			</p>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save the booking period', 'simple-event-booking' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Renders the form that removes every closure of the target from today on.
	 *
	 * @param int|null          $event_id Target shown on the screen, or null for all events.
	 * @param DateTimeImmutable $month    Month shown (to return to it).
	 * @return void
	 */
	public static function render_clear_form( ?int $event_id, DateTimeImmutable $month ) {
		$count = SEB_Closures::count_from( wp_date( 'Y-m-d' ), $event_id );

		if ( null === $event_id ) {
			$name = __( 'All events', 'simple-event-booking' );
			$note = __( 'Removes the closures for all events from today on. Closures of individual events, past closures and the public holiday list are kept.', 'simple-event-booking' );
		} else {
			$title = get_the_title( $event_id );
			$name  = '' !== $title ? $title : __( '(no title)', 'simple-event-booking' );
			$note  = __( 'Removes the closures of this event from today on. Closures for all events, past closures and the public holiday list are kept.', 'simple-event-booking' );
		}
		?>
		<div class="seb-closures-clear">
			<p>
				<?php
				/* translators: %s: target (all events or an event title) */
				echo esc_html( sprintf( __( 'Target: %s', 'simple-event-booking' ), $name ) );
				?>
			</p>
			<p class="description"><?php echo esc_html( $note ); ?></p>
			<?php if ( 0 === $count ) : ?>
				<p><?php esc_html_e( 'There are no closures from today on.', 'simple-event-booking' ); ?></p>
			<?php else : ?>
				<?php
				/* translators: %d: number of closures */
				$question = sprintf( _n( 'Remove %d closure. Are you sure?', 'Remove %d closures. Are you sure?', $count, 'simple-event-booking' ), $count );
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-seb-confirm="<?php echo esc_attr( $question ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR_ACTION ); ?>">
					<input type="hidden" name="target" value="<?php echo esc_attr( null === $event_id ? 'all' : (string) $event_id ); ?>">
					<input type="hidden" name="month" value="<?php echo esc_attr( $month->format( 'Y-m' ) ); ?>">
					<?php wp_nonce_field( self::CLEAR_ACTION ); ?>
					<p class="submit">
						<button type="submit" class="button">
							<?php
							/* translators: %d: number of closures */
							echo esc_html( sprintf( _n( 'Remove %d upcoming closure', 'Remove all %d upcoming closures', $count, 'simple-event-booking' ), $count ) );
							?>
						</button>
					</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the target select (all events or one event).
	 *
	 * @param string    $id       Element ID.
	 * @param string    $name     Field name.
	 * @param int|null  $selected Selected event, or null for all events.
	 * @param WP_Post[] $events   Events.
	 * @return void
	 */
	private static function render_target_select( string $id, string $name, ?int $selected, array $events ) {
		?>
		<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
			<option value="all" <?php selected( null === $selected ); ?>><?php esc_html_e( 'All events', 'simple-event-booking' ); ?></option>
			<?php foreach ( $events as $event ) : ?>
				<option value="<?php echo esc_attr( (string) $event->ID ); ?>" <?php selected( $selected, $event->ID ); ?>>
					<?php echo esc_html( '' !== $event->post_title ? $event->post_title : __( '(no title)', 'simple-event-booking' ) ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Renders the result message of the last action.
	 *
	 * @param string $code  Message code.
	 * @param int    $count Number of days changed.
	 * @param string $date  Date toggled.
	 * @return void
	 */
	private static function render_message( string $code, int $count, string $date ) {
		$day   = SEB_Schedule::parse_date( $date );
		$label = $day ? wp_date( get_option( 'date_format' ), $day->getTimestamp() ) : '';

		switch ( $code ) {
			case 'closed':
				/* translators: %s: date */
				$text = sprintf( __( '%s is now closed.', 'simple-event-booking' ), $label );
				$type = 'success';
				break;
			case 'opened':
				/* translators: %s: date */
				$text = sprintf( __( '%s is now open.', 'simple-event-booking' ), $label );
				$type = 'success';
				break;
			case 'bulk_added':
				/* translators: %d: number of days */
				$text = sprintf( _n( 'Closed %d day.', 'Closed %d days.', $count, 'simple-event-booking' ), $count );
				$type = 'success';
				break;
			case 'bulk_removed':
				/* translators: %d: number of days */
				$text = sprintf( _n( 'Opened %d day.', 'Opened %d days.', $count, 'simple-event-booking' ), $count );
				$type = 'success';
				break;
			case 'cleared':
				/* translators: %d: number of closures */
				$text = sprintf( _n( 'Removed %d closure.', 'Removed %d closures.', $count, 'simple-event-booking' ), $count );
				$type = 'success';
				break;
			case 'window_saved':
				$text = __( 'The booking period was saved.', 'simple-event-booking' );
				$type = 'success';
				break;
			case 'error_months':
				$text = __( 'Enter the number of months from 1 to 12.', 'simple-event-booking' );
				$type = 'error';
				break;
			case 'error_dates':
				$text = __( 'Enter a valid period. The start date must not be after the end date.', 'simple-event-booking' );
				$type = 'error';
				break;
			case 'error_range':
				$text = __( 'The period can be up to 366 days.', 'simple-event-booking' );
				$type = 'error';
				break;
			case 'error_target':
				$text = __( 'The selected event was not found.', 'simple-event-booking' );
				$type = 'error';
				break;
			default:
				return;
		}
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible"><p><?php echo esc_html( $text ); ?></p></div>
		<?php
	}

	/**
	 * Handles a date click: checks permission and nonce, toggles, and returns to the calendar.
	 *
	 * @return void
	 */
	public static function handle_toggle() {
		self::verify_request( self::TOGGLE_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_*().
		$args = self::process_toggle( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( $args, admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Handles the bulk form: checks permission and nonce, applies, and returns to the calendar.
	 *
	 * @return void
	 */
	public static function handle_bulk() {
		self::verify_request( self::BULK_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_*().
		$args = self::process_bulk( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( $args, admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Handles "Remove all upcoming closures": checks permission and nonce, removes, and returns to the calendar.
	 *
	 * @return void
	 */
	public static function handle_clear() {
		self::verify_request( self::CLEAR_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_*().
		$args = self::process_clear( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( $args, admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Handles the booking period form: checks permission and nonce, saves, and returns to the calendar.
	 *
	 * @return void
	 */
	public static function handle_window() {
		self::verify_request( self::WINDOW_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_*().
		$args = self::process_window( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( $args, admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Stops the request unless the user may manage bookings and the nonce is valid.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	public static function verify_request( string $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change closures.', 'simple-event-booking' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Toggles one date from (unslashed) form data. Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: date, target.
	 * @return array<string, string|int> Query arguments for the redirect.
	 */
	public static function process_toggle( array $request ): array {
		$target = SEB_Closures::parse_target( $request['target'] ?? 'all' );
		$date   = sanitize_text_field( (string) ( $request['date'] ?? '' ) );
		$day    = SEB_Schedule::parse_date( $date );
		$args   = array(
			'target' => null === $target || false === $target ? 'all' : $target,
			'month'  => $day ? $day->format( 'Y-m' ) : '',
		);

		if ( false === $target ) {
			return $args + array( 'seb_message' => 'error_target' );
		}
		if ( ! $day ) {
			return $args + array( 'seb_message' => 'error_dates' );
		}
		if ( null !== $target && SEB_Closures::exists( $date, null ) ) {
			// Closed for all events; it can only be changed from the "All events" view.
			return $args;
		}

		$closed = SEB_Closures::toggle( $date, $target );

		return $args + array(
			'seb_message' => $closed ? 'closed' : 'opened',
			'seb_date'    => $date,
		);
	}

	/**
	 * Applies the bulk form from (unslashed) form data. Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: target, from, to, days[], reason, bulk_action, month.
	 * @return array<string, string|int> Query arguments for the redirect.
	 */
	public static function process_bulk( array $request ): array {
		$target = SEB_Closures::parse_target( $request['target'] ?? 'all' );
		$month  = self::parse_month( sanitize_text_field( (string) ( $request['month'] ?? '' ) ) );
		$args   = array(
			'target' => null === $target || false === $target ? 'all' : $target,
			'month'  => $month->format( 'Y-m' ),
		);

		if ( false === $target ) {
			return $args + array( 'seb_message' => 'error_target' );
		}

		$days   = is_array( $request['days'] ?? null ) ? array_map( 'intval', array_filter( $request['days'], 'is_scalar' ) ) : array();
		$action = 'remove' === ( $request['bulk_action'] ?? '' ) ? 'remove' : 'add';
		$result = SEB_Closures::bulk(
			$action,
			sanitize_text_field( (string) ( $request['from'] ?? '' ) ),
			sanitize_text_field( (string) ( $request['to'] ?? '' ) ),
			$days,
			$target,
			sanitize_text_field( (string) ( $request['reason'] ?? '' ) )
		);

		if ( is_wp_error( $result ) ) {
			return $args + array( 'seb_message' => 'error_' . $result->get_error_code() );
		}

		return $args + array(
			'seb_message' => 'add' === $action ? 'bulk_added' : 'bulk_removed',
			'seb_count'   => $result,
		);
	}

	/**
	 * Removes every closure of the target from today on, from (unslashed) form data.
	 * Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: target, month.
	 * @return array<string, string|int> Query arguments for the redirect.
	 */
	public static function process_clear( array $request ): array {
		$target = SEB_Closures::parse_target( $request['target'] ?? 'all' );
		$month  = self::parse_month( sanitize_text_field( (string) ( $request['month'] ?? '' ) ) );
		$args   = array(
			'target' => null === $target || false === $target ? 'all' : $target,
			'month'  => $month->format( 'Y-m' ),
		);

		if ( false === $target ) {
			return $args + array( 'seb_message' => 'error_target' );
		}

		return $args + array(
			'seb_message' => 'cleared',
			'seb_count'   => SEB_Closures::remove_from( wp_date( 'Y-m-d' ), $target ),
		);
	}

	/**
	 * Saves the booking period of the target from (unslashed) form data.
	 * Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: target, window_mode (inherit, none or months), window_months, month.
	 * @return array<string, string|int> Query arguments for the redirect.
	 */
	public static function process_window( array $request ): array {
		$target = SEB_Closures::parse_target( $request['target'] ?? 'all' );
		$month  = self::parse_month( sanitize_text_field( (string) ( $request['month'] ?? '' ) ) );
		$mode   = sanitize_key( (string) ( $request['window_mode'] ?? '' ) );
		$args   = array(
			'target' => null === $target || false === $target ? 'all' : $target,
			'month'  => $month->format( 'Y-m' ),
		);

		if ( false === $target ) {
			return $args + array( 'seb_message' => 'error_target' );
		}

		if ( 'inherit' === $mode && null !== $target ) {
			SEB_Booking_Window::save( $target, null );
		} elseif ( 'none' === $mode ) {
			SEB_Booking_Window::save( $target, 0 );
		} elseif ( 'months' === $mode ) {
			$months = SEB_Booking_Window::parse_months( $request['window_months'] ?? '' );
			if ( null === $months ) {
				return $args + array( 'seb_message' => 'error_months' );
			}
			SEB_Booking_Window::save( $target, $months );
		} else {
			return $args + array( 'seb_message' => 'error_months' );
		}

		return $args + array( 'seb_message' => 'window_saved' );
	}

	/**
	 * Parses "Y-m" into the first day of that month; defaults to the current month.
	 *
	 * @param string $value Typed month.
	 * @return DateTimeImmutable
	 */
	public static function parse_month( string $value ): DateTimeImmutable {
		$day = preg_match( '/^\d{4}-\d{2}$/', $value ) ? SEB_Schedule::parse_date( $value . '-01' ) : null;

		return $day ?? SEB_Schedule::parse_date( wp_date( 'Y-m-01' ) );
	}

	/**
	 * Events for the target lists, by title.
	 *
	 * @return WP_Post[]
	 */
	private static function get_events(): array {
		return get_posts(
			array(
				'post_type'      => SEB_Event_Type::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * URL of the screen for a target.
	 *
	 * @param int|null $event_id Target event, or null for all events.
	 * @return string
	 */
	private static function page_url( ?int $event_id ): string {
		return add_query_arg(
			array(
				'page'   => self::SLUG,
				'target' => null === $event_id ? 'all' : $event_id,
			),
			admin_url( SEB_Event_Type::MENU_SLUG )
		);
	}
}
