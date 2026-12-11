<?php
/**
 * Booking status calendar: the sessions of a month with their bookings.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Month calendar for staff. Each session shows its booked seats, capacity and pending bookings,
 * and links to the bookings list for that session.
 */
final class SEB_Calendar_Page {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'seb-calendar';

	/**
	 * Capability needed to see the screen.
	 */
	const CAPABILITY = SEB_Install::CAP_MANAGE_BOOKINGS;

	/**
	 * Status of a session that is no longer in the schedule but still has bookings.
	 */
	const STATUS_UNSCHEDULED = 'unscheduled';

	/**
	 * Hooks the menu.
	 *
	 * @return void
	 */
	public static function init() {
		// Right after the bookings list.
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 6 );
	}

	/**
	 * Whether the current user sees the "Booking Events" menu.
	 *
	 * @return bool
	 */
	private static function in_events_menu(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Adds the screen under "Booking Events", or under the booking staff menu.
	 *
	 * @return void
	 */
	public static function add_menu() {
		$title = __( 'Booking Status Calendar', 'simple-event-booking' );

		$hook = false;
		if ( self::in_events_menu() ) {
			$hook = add_submenu_page( SEB_Event_Type::MENU_SLUG, $title, $title, self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ) );
		} elseif ( current_user_can( self::CAPABILITY ) ) {
			$hook = add_submenu_page( SEB_Bookings_Page::SLUG, $title, $title, self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ) );
		}

		if ( $hook ) {
			add_action( 'admin_print_styles-' . $hook, array( __CLASS__, 'enqueue_assets' ) );
		}
	}

	/**
	 * Loads the screen's styles.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		wp_enqueue_style( 'seb-calendar-page', plugins_url( 'admin/css/seb-calendar-page.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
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
	 * Sessions of a month with their bookings.
	 *
	 * Sessions come from the schedule. Sessions that are no longer in the schedule (closed, stopped,
	 * changed rule, unpublished event) but still have pending or approved bookings are added with the
	 * status STATUS_UNSCHEDULED and no capacity, so that staff notice them.
	 *
	 * @param DateTimeImmutable      $month    First day of the month.
	 * @param int                    $event_id Event ID, or 0 for every event.
	 * @param DateTimeImmutable|null $now      Current time (for tests).
	 * @return array<string, array<int, array{event_id: int, time: string, capacity: int|null, seats: int, people: int, pending: int, bookings: int, status: string}>>
	 *         Sessions keyed by date (only dates that have sessions), sorted by time and event title.
	 */
	public static function get_sessions( DateTimeImmutable $month, int $event_id = 0, ?DateTimeImmutable $now = null ): array {
		$from   = $month->format( 'Y-m-01' );
		$to     = $month->format( 'Y-m-t' );
		$totals = SEB_Booking_Query::session_totals( $from, $to, $event_id );
		$order  = array_flip( $event_id > 0 ? array( $event_id ) : wp_list_pluck( self::get_events(), 'ID' ) );
		foreach ( array_keys( $totals ) as $id ) {
			$order += array( $id => count( $order ) );
		}

		$empty  = array(
			'seats'    => 0,
			'people'   => 0,
			'pending'  => 0,
			'bookings' => 0,
		);
		$result = array();
		foreach ( array_keys( $order ) as $id ) {
			$left = $totals[ $id ] ?? array();
			foreach ( SEB_Schedule::get_sessions( $id, $from, $to, $now ) as $date => $sessions ) {
				foreach ( $sessions as $session ) {
					$result[ $date ][] = array(
						'event_id' => $id,
						'time'     => $session['time'],
						'capacity' => $session['capacity'],
						'status'   => $session['status'],
					) + ( $left[ $date ][ $session['time'] ] ?? $empty );
					unset( $left[ $date ][ $session['time'] ] );
				}
			}

			foreach ( $left as $date => $times ) {
				foreach ( $times as $time => $total ) {
					if ( $total['people'] > 0 ) {
						$result[ $date ][] = array(
							'event_id' => $id,
							'time'     => $time,
							'capacity' => null,
							'status'   => self::STATUS_UNSCHEDULED,
						) + $total;
					}
				}
			}
		}

		foreach ( $result as &$sessions ) {
			usort(
				$sessions,
				static fn( array $a, array $b ) => array( $a['time'], $order[ $a['event_id'] ] ) <=> array( $b['time'], $order[ $b['event_id'] ] )
			);
		}
		unset( $sessions );
		ksort( $result );

		return $result;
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
		$month    = SEB_Closures_Page::parse_month( isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '' );
		$event_id = isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$events   = self::get_events();
		$sessions = self::get_sessions( $month, $event_id );
		$pending  = 0;
		foreach ( $sessions as $day ) {
			$pending += array_sum( array_column( $day, 'pending' ) );
		}
		?>
		<div class="wrap seb-calendar-page">
			<h1><?php esc_html_e( 'Booking Status Calendar', 'simple-event-booking' ); ?></h1>

			<form method="get" action="<?php echo esc_url( admin_url( self::in_events_menu() ? 'edit.php' : 'admin.php' ) ); ?>" class="seb-calendar-filter">
				<?php if ( self::in_events_menu() ) : ?>
					<input type="hidden" name="post_type" value="<?php echo esc_attr( SEB_Event_Type::POST_TYPE ); ?>">
				<?php endif; ?>
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="seb-calendar-event"><?php esc_html_e( 'Event', 'simple-event-booking' ); ?></label>
				<select id="seb-calendar-event" name="event">
					<option value="0"><?php echo esc_html_x( 'All events', 'bookings filter', 'simple-event-booking' ); ?></option>
					<?php foreach ( $events as $event ) : ?>
						<option value="<?php echo esc_attr( (string) $event->ID ); ?>" <?php selected( $event_id, $event->ID ); ?>><?php echo esc_html( SEB_Rest::plain_title( $event->ID ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="seb-calendar-month"><?php esc_html_e( 'Month', 'simple-event-booking' ); ?></label>
				<input type="month" id="seb-calendar-month" name="month" value="<?php echo esc_attr( $month->format( 'Y-m' ) ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'simple-event-booking' ); ?></button>
			</form>

			<?php
			$base = array_filter( array( 'event' => $event_id ) );
			$prev = self::url( $base + array( 'month' => $month->modify( '-1 month' )->format( 'Y-m' ) ) );
			$next = self::url( $base + array( 'month' => $month->modify( '+1 month' )->format( 'Y-m' ) ) );
			?>
			<div class="seb-calendar-nav">
				<a class="button" href="<?php echo esc_url( $prev ); ?>"><?php esc_html_e( '&laquo; Previous month', 'simple-event-booking' ); ?></a>
				<h2 class="seb-calendar-month"><?php echo esc_html( wp_date( _x( 'F Y', 'closures calendar month', 'simple-event-booking' ), $month->getTimestamp() ) ); ?></h2>
				<a class="button" href="<?php echo esc_url( $next ); ?>"><?php esc_html_e( 'Next month &raquo;', 'simple-event-booking' ); ?></a>
			</div>

			<?php if ( $pending > 0 ) : ?>
				<?php
				$pending_url = SEB_Bookings_Page::url(
					$base + array(
						'status' => 'pending',
						'from'   => $month->format( 'Y-m-01' ),
						'to'     => $month->format( 'Y-m-t' ),
					)
				);
				?>
				<div class="notice notice-warning inline">
					<p>
						<a href="<?php echo esc_url( $pending_url ); ?>">
							<?php
							/* translators: %s: number of bookings */
							echo esc_html( sprintf( _n( '%s booking in this month is waiting for approval.', '%s bookings in this month are waiting for approval.', $pending, 'simple-event-booking' ), number_format_i18n( $pending ) ) );
							?>
						</a>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( array() === $sessions ) : ?>
				<p><?php esc_html_e( 'There are no sessions in this month.', 'simple-event-booking' ); ?></p>
			<?php endif; ?>

			<?php self::render_calendar( $month, $sessions, 0 === $event_id ); ?>
		</div>
		<?php
	}

	/**
	 * Renders the month table.
	 *
	 * @param DateTimeImmutable                $month       First day of the month.
	 * @param array<string, array<int, array>> $sessions    Sessions from get_sessions().
	 * @param bool                             $show_titles Whether to show the event titles (more than one event).
	 * @return void
	 */
	private static function render_calendar( DateTimeImmutable $month, array $sessions, bool $show_titles ) {
		global $wp_locale;

		$holidays      = SEB_Closures::get_holiday_names( $month->format( 'Y-m-01' ), $month->format( 'Y-m-t' ) );
		$start_of_week = (int) get_option( 'start_of_week', 0 );
		$today         = wp_date( 'Y-m-d' );
		$offset        = ( (int) $month->format( 'w' ) - $start_of_week + 7 ) % 7;
		$days          = (int) $month->format( 't' );
		?>
		<table class="seb-status-calendar">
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
					for ( $i = 0; $i < $offset; $i++ ) {
						echo '<td class="seb-day is-empty"></td>';
					}

					for ( $d = 1; $d <= $days; $d++ ) {
						$day  = $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $d );
						$date = $day->format( 'Y-m-d' );
						self::render_day( $day, $sessions[ $date ] ?? array(), $holidays[ $date ] ?? '', $date === $today, $date < $today, $show_titles );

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
		<?php
	}

	/**
	 * Renders one date cell.
	 *
	 * @param DateTimeImmutable $day         Date.
	 * @param array<int, array> $sessions    Sessions of the date.
	 * @param string            $holiday     Public holiday name, or ''.
	 * @param bool              $is_today    Whether the date is today.
	 * @param bool              $is_past     Whether the date is before today.
	 * @param bool              $show_titles Whether to show the event titles.
	 * @return void
	 */
	private static function render_day( DateTimeImmutable $day, array $sessions, string $holiday, bool $is_today, bool $is_past, bool $show_titles ) {
		$classes = array( 'seb-day' );
		if ( array() === $sessions ) {
			$classes[] = 'has-no-sessions';
		}
		if ( '' !== $holiday ) {
			$classes[] = 'is-holiday';
		}
		if ( $is_today ) {
			$classes[] = 'is-today';
		}
		if ( $is_past ) {
			$classes[] = 'is-past';
		}
		?>
		<td class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>">
			<div class="seb-day-head">
				<span class="seb-day-number" aria-hidden="true"><?php echo esc_html( $day->format( 'j' ) ); ?></span>
				<span class="seb-day-date"><?php echo esc_html( wp_date( get_option( 'date_format' ), $day->getTimestamp() ) ); ?></span>
				<?php if ( '' !== $holiday ) : ?>
					<span class="seb-day-holiday"><?php echo esc_html( $holiday ); ?></span>
				<?php endif; ?>
			</div>
			<?php if ( array() !== $sessions ) : ?>
				<ul class="seb-sessions">
					<?php foreach ( $sessions as $session ) : ?>
						<li><?php self::render_session( $day->format( 'Y-m-d' ), $session, $show_titles ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</td>
		<?php
	}

	/**
	 * Renders one session. It links to its bookings when it has any.
	 *
	 * @param string              $date        Date, Y-m-d.
	 * @param array<string,mixed> $session     Session from get_sessions().
	 * @param bool                $show_titles Whether to show the event title.
	 * @return void
	 */
	private static function render_session( string $date, array $session, bool $show_titles ) {
		$labels = self::status_labels();
		$color  = SEB_Event_Type::get_settings( $session['event_id'] )['color'];
		$others = $session['people'] - $session['seats'];

		if ( null === $session['capacity'] ) {
			/* translators: %d: number of people */
			$seats = sprintf( _n( '%d person', '%d people', $session['seats'], 'simple-event-booking' ), $session['seats'] );
		} else {
			/* translators: 1: people counted toward the capacity, 2: capacity */
			$seats = sprintf( __( '%1$d of %2$d booked', 'simple-event-booking' ), $session['seats'], $session['capacity'] );
		}

		$link = $session['bookings'] > 0;
		if ( $link ) {
			$href = SEB_Bookings_Page::url(
				array(
					'event' => $session['event_id'],
					'from'  => $date,
					'to'    => $date,
					'time'  => $session['time'],
				)
			);
			printf( '<a class="seb-session is-%1$s" style="--seb-event-color: %2$s" href="%3$s">', esc_attr( $session['status'] ), esc_attr( $color ), esc_url( $href ) );
		} else {
			printf( '<span class="seb-session is-%1$s" style="--seb-event-color: %2$s">', esc_attr( $session['status'] ), esc_attr( $color ) );
		}
		?>
			<span class="seb-session-time"><?php echo esc_html( $session['time'] ); ?></span>
			<?php if ( $show_titles ) : ?>
				<span class="seb-session-title"><?php echo esc_html( SEB_Rest::plain_title( $session['event_id'] ) ); ?></span>
			<?php endif; ?>
			<span class="seb-session-seats"><?php echo esc_html( $seats ); ?></span>
			<?php if ( $others > 0 ) : ?>
				<span class="seb-session-others">
					<?php
					/* translators: %d: people not counted toward the capacity, such as small children */
					echo esc_html( sprintf( _n( '+%d not counted', '+%d not counted', $others, 'simple-event-booking' ), $others ) );
					?>
				</span>
			<?php endif; ?>
			<?php if ( $session['pending'] > 0 ) : ?>
				<span class="seb-session-pending">
					<?php
					/* translators: %d: number of bookings waiting for approval */
					echo esc_html( sprintf( _n( '%d pending', '%d pending', $session['pending'], 'simple-event-booking' ), $session['pending'] ) );
					?>
				</span>
			<?php endif; ?>
			<span class="seb-session-status"><?php echo esc_html( $labels[ $session['status'] ] ?? $session['status'] ); ?></span>
		<?php
		echo $link ? '</a>' : '</span>';
	}

	/**
	 * Labels of the session states for staff.
	 *
	 * @return array<string, string>
	 */
	public static function status_labels(): array {
		return array(
			SEB_Schedule::STATUS_AVAILABLE => _x( 'Open', 'session status', 'simple-event-booking' ),
			SEB_Schedule::STATUS_FULL      => _x( 'Full', 'session status', 'simple-event-booking' ),
			SEB_Schedule::STATUS_DEADLINE  => _x( 'Booking closed', 'session status', 'simple-event-booking' ),
			SEB_Schedule::STATUS_CLOSED    => _x( 'Closed day', 'session status', 'simple-event-booking' ),
			SEB_Schedule::STATUS_OUTSIDE   => _x( 'After the booking period', 'session status', 'simple-event-booking' ),
			self::STATUS_UNSCHEDULED       => _x( 'Not in schedule', 'session status', 'simple-event-booking' ),
		);
	}

	/**
	 * Events for the filter and the order of the sessions, by title.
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
}
