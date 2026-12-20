<?php
/**
 * Adding a booking from the bookings list, for bookings received by phone or in another way.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * The "Add manually" screen of the bookings list (view=add).
 *
 * Staff choose the event and the date at the top (GET), then the session, the people and the
 * answers below (POST). The booking is saved as confirmed by SEB_Booking::create_manual().
 */
final class SEB_Manual_Booking {

	/**
	 * Value of the `view` parameter of the bookings screen.
	 */
	const VIEW = 'add';

	/**
	 * Nonce action of the form.
	 */
	const NONCE_ACTION = 'seb_add_booking';

	/**
	 * Most events offered in the list.
	 */
	const MAX_EVENTS = 100;

	/**
	 * Error of the last submission, shown with the form.
	 *
	 * @var WP_Error|null
	 */
	private static $error = null;

	/**
	 * Submitted input, shown again after an error.
	 *
	 * @var array<string, mixed>
	 */
	private static $input = array();

	/**
	 * URL of the screen.
	 *
	 * @param array<string, string|int> $args More query arguments (event, date).
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return SEB_Bookings_Page::url( array( 'view' => self::VIEW ) + $args );
	}

	/**
	 * Events that can take bookings, in the display order.
	 *
	 * @return int[]
	 */
	public static function events(): array {
		$ids = get_posts(
			array(
				'post_type'      => SEB_Event_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_EVENTS,
				'orderby'        => SEB_Event_Type::DISPLAY_ORDER,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return array_values( array_filter( array_map( 'intval', $ids ), array( 'SEB_Schedule', 'is_bookable_event' ) ) );
	}

	/**
	 * Saves the submitted booking and goes to it, or keeps the error for the form.
	 * The permission must already be checked.
	 *
	 * @return void
	 */
	public static function handle_post() {
		check_admin_referer( self::NONCE_ACTION );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized value by value in process().
		$result = self::process( wp_unslash( $_POST ) );
		if ( is_array( $result ) ) {
			wp_safe_redirect( SEB_Bookings_Page::url( $result ) );
			exit;
		}
	}

	/**
	 * Saves a submitted booking. The permission and the nonce must already be checked.
	 *
	 * @param array<mixed> $post Unslashed form data.
	 * @return array<string, string|int>|null Query arguments of the booking to go to, or null after an
	 *                                        error (shown by render()).
	 */
	public static function process( array $post ): ?array {
		$input  = self::read_input( $post );
		$result = SEB_Booking::create_manual( $input, get_current_user_id(), self::confirmed_key( $post ) );
		if ( is_wp_error( $result ) ) {
			self::$error = $result;
			self::$input = $input;

			return null;
		}

		return array(
			'view'       => 'booking',
			'id'         => $result['id'],
			'seb_result' => 'added',
		);
	}

	/**
	 * Forgets the last submission (for tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$error = null;
		self::$input = array();
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		$events = self::events();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only choice of the event and the date.
		$event_id = (int) ( self::$input['event'] ?? ( isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0 ) );
		$date     = (string) ( self::$input['date'] ?? ( isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $event_id, $events, true ) ) {
			$event_id = $events[0] ?? 0;
		}
		if ( null === SEB_Schedule::parse_date( $date ) ) {
			$date = wp_date( 'Y-m-d' );
		}
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Add a booking', 'simple-event-booking' ); ?></h1>
		<a class="page-title-action" href="<?php echo esc_url( SEB_Bookings_Page::url() ); ?>"><?php esc_html_e( 'Back to the list', 'simple-event-booking' ); ?></a>
		<hr class="wp-header-end">
		<p class="description"><?php esc_html_e( 'Add a booking that you received by phone or in another way. It is saved as confirmed, and no email is sent to the customer. Only the session, the number of people and the name are required.', 'simple-event-booking' ); ?></p>
		<?php
		if ( 0 === $event_id ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There is no event that can take bookings. Publish an event and set its capacity, limit per booking and categories of people.', 'simple-event-booking' ) . '</p></div>';
			return;
		}

		self::render_error_notice();
		self::render_picker( $events, $event_id, $date );

		$sessions = SEB_Schedule::get_sessions( $event_id, $date, $date )[ $date ] ?? array();
		if ( array() === $sessions ) {
			echo '<p class="seb-add-no-session">' . esc_html__( 'There are no sessions on this day. You can still save a booking at a time that is not in the schedule.', 'simple-event-booking' ) . '</p>';
		}

		self::render_form( $event_id, $date, $sessions );
	}

	/**
	 * Shows why the last submission was not saved.
	 *
	 * @return void
	 */
	private static function render_error_notice() {
		if ( null === self::$error ) {
			return;
		}

		$class = 'seb_warning' === self::$error->get_error_code() ? 'notice-warning' : 'notice-error';
		printf( '<div class="notice %1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( self::$error->get_error_message() ) );
	}

	/**
	 * Renders the choice of the event and the date. Changing either one shows the sessions of the day
	 * (the script submits the form; the button does the same without the script).
	 *
	 * @param int[]                     $events   Events to choose from.
	 * @param int                       $event_id Chosen event.
	 * @param string                    $date     Chosen date.
	 * @param array<string, string|int> $args     Query arguments of the screen (view, and the booking ID
	 *                                            when a booking is changed).
	 * @return void
	 */
	public static function render_picker( array $events, int $event_id, string $date, array $args = array( 'view' => self::VIEW ) ) {
		$in_events_menu = SEB_Bookings_Page::in_events_menu();
		?>
		<form method="get" action="<?php echo esc_url( admin_url( $in_events_menu ? 'edit.php' : 'admin.php' ) ); ?>" class="seb-add-picker" data-seb-auto-submit>
			<?php if ( $in_events_menu ) : ?>
				<input type="hidden" name="post_type" value="<?php echo esc_attr( SEB_Event_Type::POST_TYPE ); ?>">
			<?php endif; ?>
			<input type="hidden" name="page" value="<?php echo esc_attr( SEB_Bookings_Page::SLUG ); ?>">
			<?php foreach ( $args as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<label for="seb-add-event"><?php esc_html_e( 'Event', 'simple-event-booking' ); ?></label>
			<select id="seb-add-event" name="event">
				<?php foreach ( $events as $id ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $id, $event_id ); ?>><?php echo esc_html( get_the_title( $id ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="seb-add-date"><?php esc_html_e( 'Date', 'simple-event-booking' ); ?></label>
			<input type="date" id="seb-add-date" name="date" value="<?php echo esc_attr( $date ); ?>" required>
			<button type="submit" class="button"><?php esc_html_e( 'Show sessions', 'simple-event-booking' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Renders the session, people and answers.
	 *
	 * @param int                              $event_id Event.
	 * @param string                           $date     Date.
	 * @param array<int, array<string, mixed>> $sessions Sessions of the day.
	 * @return void
	 */
	private static function render_form( int $event_id, string $date, array $sessions ) {
		$errors = self::$error ? (array) ( self::$error->get_error_data()['fields'] ?? array() ) : array();
		$time   = (string) ( self::$input['time'] ?? '' );
		if ( array() === self::$input ) {
			// Only when the form is first shown; after a submission the submitted choice is shown.
			$open = wp_list_filter( $sessions, array( 'status' => SEB_Schedule::STATUS_AVAILABLE ) );
			$time = (string) ( array() === $open ? '' : reset( $open )['time'] );
		}
		$action = self::url(
			array(
				'event' => $event_id,
				'date'  => $date,
			)
		);
		?>
		<form method="post" action="<?php echo esc_url( $action ); ?>" class="seb-add-form">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<input type="hidden" name="seb_event" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<input type="hidden" name="seb_date" value="<?php echo esc_attr( $date ); ?>">
			<?php
			self::render_fields(
				$event_id,
				$sessions,
				$time,
				(array) ( self::$input['quantities'] ?? array() ),
				(array) ( self::$input['fields'] ?? array() ),
				$errors,
				! empty( self::$input['other'] )
			);
			if ( null !== self::$error && 'seb_warning' === self::$error->get_error_code() ) {
				self::render_warning( self::$error->get_error_message(), (string) ( self::$error->get_error_data()['confirm'] ?? '' ) );
			}
			submit_button( __( 'Save as confirmed', 'simple-event-booking' ) );
			?>
		</form>
		<?php
	}

	/**
	 * Renders the table of the session, the people and the answers.
	 *
	 * The last choice is a time that is not in the schedule, typed in (`seb_time` is "other").
	 *
	 * @param int                              $event_id   Event.
	 * @param array<int, array<string, mixed>> $sessions   Sessions to choose from. A session may have a
	 *                                                     `note` shown after it.
	 * @param string                           $time       Chosen start time; one that is not in $sessions
	 *                                                     is shown as the time not in the schedule.
	 * @param array<mixed>                     $quantities People keyed by category key.
	 * @param array<mixed>                     $answers    Answers keyed by field key.
	 * @param array<string, string>            $errors     Errors keyed by field key.
	 * @param bool                             $other      Whether the time not in the schedule was chosen
	 *                                                     (when a submitted form is shown again; $time is
	 *                                                     then the typed time, maybe empty).
	 * @return void
	 */
	public static function render_fields( int $event_id, array $sessions, string $time, array $quantities, array $answers, array $errors, bool $other = false ) {
		$labels   = SEB_Calendar_Page::status_labels();
		$required = ' <span class="seb-required">' . esc_html__( '(required)', 'simple-event-booking' ) . '</span>';
		$other    = $other || ( '' !== $time && ! in_array( $time, array_column( $sessions, 'time' ), true ) ) || array() === $sessions;
		if ( $other && isset( $errors['time'] ) ) {
			$errors['time'] = __( 'Enter the time (for example, 16:30).', 'simple-event-booking' );
		}
		?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Session', 'simple-event-booking' ) . wp_kses_post( $required ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Session', 'simple-event-booking' ); ?></legend>
							<?php foreach ( $sessions as $session ) : ?>
								<label class="seb-add-session">
									<input type="radio" name="seb_time" value="<?php echo esc_attr( $session['time'] ); ?>" <?php checked( ! $other && $session['time'] === $time ); ?>>
									<strong><?php echo esc_html( $session['time'] ); ?></strong>
									<?php if ( isset( $session['capacity'] ) ) : ?>
										<?php
										/* translators: 1: seats left, 2: capacity. */
										echo esc_html( sprintf( __( '%1$d of %2$d seats left', 'simple-event-booking' ), $session['remaining'], $session['capacity'] ) );
										?>
										<?php echo wp_kses_post( sprintf( '<span class="seb-status seb-status-session-%1$s">%2$s</span>', esc_attr( $session['status'] ), esc_html( $labels[ $session['status'] ] ?? $session['status'] ) ) ); ?>
									<?php endif; ?>
									<?php if ( ! empty( $session['note'] ) ) : ?>
										<em class="seb-add-session-note"><?php echo esc_html( $session['note'] ); ?></em>
									<?php endif; ?>
								</label><br>
							<?php endforeach; ?>
							<label class="seb-add-session seb-add-other-time">
								<input type="radio" name="seb_time" value="other" id="seb-add-other-time-choice" <?php checked( $other ); ?>>
								<strong><?php esc_html_e( 'Time not in the schedule', 'simple-event-booking' ); ?></strong>
							</label>
							<input type="time" name="seb_other_time" value="<?php echo esc_attr( $other ? $time : '' ); ?>" aria-label="<?php esc_attr_e( 'Time not in the schedule', 'simple-event-booking' ); ?>" data-seb-other-time>
							<br><span class="description"><?php esc_html_e( 'Only the booking is saved. No session is made, so customers cannot book this time.', 'simple-event-booking' ); ?></span>
						</fieldset>
						<?php self::render_field_error( $errors, 'time' ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Number of people', 'simple-event-booking' ) . wp_kses_post( $required ); ?></th>
					<td>
						<?php foreach ( SEB_Event_Type::get_settings( $event_id )['categories'] as $category ) : ?>
							<?php $field_id = 'seb-add-quantity-' . $category['key']; ?>
							<p class="seb-add-quantity">
								<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $category['label'] ); ?></label>
								<input type="number" id="<?php echo esc_attr( $field_id ); ?>" name="seb_quantities[<?php echo esc_attr( $category['key'] ); ?>]" value="<?php echo esc_attr( is_scalar( $quantities[ $category['key'] ] ?? '' ) ? (string) ( $quantities[ $category['key'] ] ?? '' ) : '' ); ?>" min="0" max="<?php echo esc_attr( (string) SEB_Booking::MAX_QUANTITY ); ?>" class="small-text">
								<?php if ( ! $category['counts'] ) : ?>
									<span class="description"><?php esc_html_e( '(not counted toward capacity)', 'simple-event-booking' ); ?></span>
								<?php endif; ?>
							</p>
						<?php endforeach; ?>
						<?php self::render_field_error( $errors, 'quantities' ); ?>
					</td>
				</tr>
				<?php foreach ( SEB_Form_Fields::get_staff_fields() as $key => $field ) : ?>
					<?php
					$field_id = 'seb-add-field-' . $key;
					$value    = is_scalar( $answers[ $key ] ?? '' ) ? (string) ( $answers[ $key ] ?? '' ) : '';
					?>
					<tr>
						<th scope="row">
							<?php if ( 'checkbox' === $field['type'] ) : ?>
								<?php echo esc_html( $field['label'] ); ?>
							<?php else : ?>
								<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ) . ( $field['required'] ? wp_kses_post( $required ) : '' ); ?></label>
							<?php endif; ?>
						</th>
						<td>
							<?php self::render_input( $field, $field_id, 'seb_fields[' . $key . ']', $value ); ?>
							<?php self::render_field_error( $errors, $key ); ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders a warning with the checkbox that confirms it. The key ties the confirmation to this
	 * warning (see SEB_Booking::create_manual()); it is sent only with the checkbox (confirmed_key()).
	 *
	 * @param string $message Warning.
	 * @param string $key     Key of the warning.
	 * @return void
	 */
	public static function render_warning( string $message, string $key ) {
		?>
		<div class="notice notice-warning inline seb-add-warning">
			<p><?php echo esc_html( $message ); ?></p>
			<input type="hidden" name="seb_warning_key" value="<?php echo esc_attr( $key ); ?>">
			<p><label><input type="checkbox" name="seb_confirm_warning" value="1"> <?php esc_html_e( 'I checked the warning. Save the booking anyway.', 'simple-event-booking' ); ?></label></p>
		</div>
		<?php
	}

	/**
	 * Key of the warning that was confirmed with the checkbox; empty without the checkbox.
	 *
	 * @param array<mixed> $post Unslashed form data.
	 * @return string
	 */
	public static function confirmed_key( array $post ): string {
		if ( empty( $post['seb_confirm_warning'] ) || ! is_scalar( $post['seb_warning_key'] ?? null ) ) {
			return '';
		}

		return sanitize_text_field( (string) $post['seb_warning_key'] );
	}

	/**
	 * Reads the session, people and answers from the submitted form.
	 *
	 * @param array<mixed> $post Unslashed form data.
	 * @return array<string, mixed> Input for SEB_Booking. `other` tells that the time not in the schedule
	 *                              was chosen; `time` is then the typed time (maybe empty).
	 */
	public static function read_input( array $post ): array {
		$time  = sanitize_text_field( is_scalar( $post['seb_time'] ?? '' ) ? (string) ( $post['seb_time'] ?? '' ) : '' );
		$other = 'other' === $time;
		if ( $other ) {
			$time = sanitize_text_field( is_scalar( $post['seb_other_time'] ?? '' ) ? (string) ( $post['seb_other_time'] ?? '' ) : '' );
		}

		return array(
			'event'      => absint( $post['seb_event'] ?? 0 ),
			'date'       => sanitize_text_field( is_scalar( $post['seb_date'] ?? '' ) ? (string) ( $post['seb_date'] ?? '' ) : '' ),
			'time'       => $time,
			'other'      => $other,
			// Numbers are checked by SEB_Booking, answers are sanitized by SEB_Form_Fields::validate().
			'quantities' => is_array( $post['seb_quantities'] ?? null ) ? $post['seb_quantities'] : array(),
			'fields'     => is_array( $post['seb_fields'] ?? null ) ? $post['seb_fields'] : array(),
		);
	}

	/**
	 * Renders the input of a form field.
	 *
	 * @param array<string, mixed> $field    Field.
	 * @param string               $field_id HTML ID.
	 * @param string               $name     Input name.
	 * @param string               $value    Value.
	 * @return void
	 */
	private static function render_input( array $field, string $field_id, string $name, string $value ) {
		$max = SEB_Form_Fields::max_length( $field );
		switch ( $field['type'] ) {
			case 'textarea':
				printf( '<textarea id="%1$s" name="%2$s" rows="3" class="large-text" maxlength="%3$d">%4$s</textarea>', esc_attr( $field_id ), esc_attr( $name ), (int) $max, esc_textarea( $value ) );
				break;
			case 'select':
				printf( '<select id="%1$s" name="%2$s"><option value="">%3$s</option>', esc_attr( $field_id ), esc_attr( $name ), esc_html__( '(not chosen)', 'simple-event-booking' ) );
				foreach ( $field['options'] as $option ) {
					printf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $option ), selected( $option, $value, false ) );
				}
				echo '</select>';
				break;
			case 'checkbox':
				printf( '<label><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s> %4$s</label>', esc_attr( $field_id ), esc_attr( $name ), checked( '' !== $value, true, false ), esc_html__( 'Yes', 'simple-event-booking' ) );
				break;
			default:
				$type = in_array( $field['type'], array( 'email', 'tel' ), true ) ? $field['type'] : 'text';
				printf( '<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="regular-text" maxlength="%5$d">', esc_attr( $type ), esc_attr( $field_id ), esc_attr( $name ), esc_attr( $value ), (int) $max );
		}
	}

	/**
	 * Renders the error of one field, if any.
	 *
	 * @param array<string, string> $errors Errors keyed by field key.
	 * @param string                $key    Field key.
	 * @return void
	 */
	public static function render_field_error( array $errors, string $key ) {
		if ( isset( $errors[ $key ] ) ) {
			printf( '<p class="seb-field-error">%s</p>', esc_html( $errors[ $key ] ) );
		}
	}
}
