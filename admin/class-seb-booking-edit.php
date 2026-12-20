<?php
/**
 * Changing the details of a booking from the bookings list, such as a new date asked for by phone.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * The "Change the booking" screen (view=edit&id=…).
 *
 * Built like the "Add manually" screen: the event and the date at the top (GET), the session, the
 * people and the answers below (POST). "Update the preview" checks the input without saving and shows
 * what changes and the email to the customer; "Save the change" saves it by SEB_Booking::update() and
 * sends the email if the staff member chose to.
 */
final class SEB_Booking_Edit {

	/**
	 * Value of the `view` parameter of the bookings screen.
	 */
	const VIEW = 'edit';

	/**
	 * Error of the last submission, shown with the form.
	 *
	 * @var WP_Error|null
	 */
	private static $error = null;

	/**
	 * Submitted input, shown again after an error or a preview.
	 *
	 * @var array<string, mixed>
	 */
	private static $input = array();

	/**
	 * Result of "Update the preview": `changes`, `warning`, `confirm` (key of the warning) and `mail` (null if none is sent).
	 *
	 * @var array<string, mixed>|null
	 */
	private static $preview = null;

	/**
	 * After someone else changed the booking first: what the staff member entered, as differences
	 * from the booking as it is now (item, now, entered). The form then shows the booking as it is now.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string}>|null
	 */
	private static $conflict = null;

	/**
	 * URL of the screen.
	 *
	 * @param int                       $id   Booking ID.
	 * @param array<string, string|int> $args More query arguments (event, date).
	 * @return string
	 */
	public static function url( int $id, array $args = array() ): string {
		return SEB_Bookings_Page::url(
			array(
				'view' => self::VIEW,
				'id'   => $id,
			) + $args
		);
	}

	/**
	 * Nonce action of the form of a booking.
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	public static function nonce_action( int $id ): string {
		return 'seb_edit_booking_' . $id;
	}

	/**
	 * Saves the submitted change and goes to the booking, or keeps the result for the form.
	 * The permission must already be checked.
	 *
	 * @return void
	 */
	public static function handle_post() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce of this booking is checked next.
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( self::nonce_action( $id ) );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized value by value in process().
		$result = self::process( $id, wp_unslash( $_POST ) );
		if ( is_array( $result ) ) {
			wp_safe_redirect( SEB_Bookings_Page::url( $result ) );
			exit;
		}
	}

	/**
	 * Previews or saves a submitted change. The permission and the nonce must already be checked.
	 *
	 * @param int          $id   Booking ID.
	 * @param array<mixed> $post Unslashed form data. `seb_save` saves; otherwise only the preview is made.
	 * @return array<string, string|int>|null Query arguments of the booking to go to, or null when the
	 *                                        form is shown again (see render()).
	 */
	public static function process( int $id, array $post ): ?array {
		$input = SEB_Manual_Booking::read_input( $post ) + array(
			'version' => sanitize_key( is_scalar( $post['seb_version'] ?? '' ) ? (string) ( $post['seb_version'] ?? '' ) : '' ),
			'send'    => ! empty( $post['seb_send'] ),
			'message' => sanitize_textarea_field( is_scalar( $post['seb_message'] ?? '' ) ? (string) ( $post['seb_message'] ?? '' ) : '' ),
		);

		self::$input = $input;
		if ( empty( $post['seb_save'] ) ) {
			self::preview( $id, $input );

			return null;
		}

		$result = SEB_Booking::update( $id, $input, $input['version'], get_current_user_id(), SEB_Manual_Booking::confirmed_key( $post ) );
		if ( is_wp_error( $result ) ) {
			self::$error = $result;
			$current     = SEB_Booking::get( $id );
			if ( 'seb_changed' === $result->get_error_code() && null !== $current ) {
				self::reload( $current, $input );
			}

			return null;
		}

		// The notice tells what this change saved, to the address it saved.
		$booking = $result['booking'];
		$mail    = 'none';
		if ( $input['send'] && null !== $booking && is_email( (string) $booking['email'] ) ) {
			$mail = SEB_Mailer::send( $id, 'changed', $input['message'], null, $booking ) ? 'sent' : 'failed';
		}

		return array(
			'view'       => 'booking',
			'id'         => $id,
			'seb_result' => 'changed',
			'seb_mail'   => $mail,
		);
	}

	/**
	 * After someone else changed the booking first: the form is filled again with the booking as it is
	 * now (and its version), and what the staff member entered is shown next to it. The old input is
	 * not kept in the form, so saving again cannot overwrite the other change by mistake.
	 *
	 * @param array<string, mixed> $current Booking as it is now.
	 * @param array<string, mixed> $input   What the staff member entered.
	 * @return void
	 */
	private static function reload( array $current, array $input ) {
		$checked        = SEB_Booking::prepare_edit( $current, $input );
		self::$conflict = is_wp_error( $checked ) ? array() : SEB_Booking::changes( $current, $checked['after'] );
		self::$input    = array();
		self::$preview  = null;
	}

	/**
	 * Checks the input without saving it, for the preview.
	 *
	 * @param int                  $id    Booking ID.
	 * @param array<string, mixed> $input Input.
	 * @return void
	 */
	private static function preview( int $id, array $input ) {
		$current = SEB_Booking::get( $id );
		if ( null === $current ) {
			return;
		}

		$checked = SEB_Booking::prepare_edit( $current, $input );
		if ( is_wp_error( $checked ) ) {
			self::$error = self::$error ?? $checked;
			return;
		}

		self::$preview = array(
			'changes' => SEB_Booking::changes( $current, $checked['after'] ),
			'warning' => $checked['warning'],
			'confirm' => $checked['confirm'],
			'mail'    => $input['send'] && is_email( (string) $checked['after']['email'] ) ? SEB_Mailer::compose( $checked['after'], 'changed', $input['message'] ) : null,
		);
	}

	/**
	 * Forgets the last submission (for tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$error    = null;
		self::$input    = array();
		self::$preview  = null;
		self::$conflict = null;
	}

	/**
	 * Answers of a saved booking, keyed by field key, as the form sends them.
	 *
	 * @param array<string, mixed> $booking Booking from SEB_Booking::get().
	 * @return array<string, string>
	 */
	public static function answers( array $booking ): array {
		$answers = array();
		foreach ( SEB_Booking::COLUMNS as $column ) {
			$answers[ $column ] = (string) $booking[ $column ];
		}
		foreach ( $booking['extra_fields'] as $extra ) {
			$answers[ (string) ( $extra['key'] ?? '' ) ] = (string) ( $extra['value'] ?? '' );
		}

		return $answers;
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only choice of the booking, the event and the date.
		$id       = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$event_id = (int) ( self::$input['event'] ?? ( isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0 ) );
		$date     = (string) ( self::$input['date'] ?? ( isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$current = SEB_Booking::get( $id );
		if ( null !== self::$conflict && null !== $current ) {
			// The form starts again from the booking as it is now.
			$event_id = (int) $current['event_id'];
			$date     = (string) $current['event_date'];
		}
		$back_url = SEB_Bookings_Page::booking_url( $id );
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Change the booking', 'simple-event-booking' ); ?></h1>
		<a class="page-title-action" href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Back to the booking', 'simple-event-booking' ); ?></a>
		<hr class="wp-header-end">
		<?php
		if ( null === $current ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This booking was not found.', 'simple-event-booking' ) . '</p></div>';
			return;
		}
		if ( ! SEB_Booking::can_edit( (string) $current['status'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Only pending and confirmed bookings can be changed.', 'simple-event-booking' ) . '</p></div>';
			return;
		}
		if ( SEB_Privacy::is_anonymized( $current ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The personal data of this booking has been anonymized, so it cannot be changed.', 'simple-event-booking' ) . '</p></div>';
			return;
		}

		$events = SEB_Manual_Booking::events();
		if ( ! in_array( (int) $current['event_id'], $events, true ) ) {
			// The booking keeps its event even if the event can no longer take bookings.
			$events[] = (int) $current['event_id'];
		}
		if ( ! in_array( $event_id, $events, true ) ) {
			$event_id = (int) $current['event_id'];
		}
		if ( null === SEB_Schedule::parse_date( $date ) ) {
			$date = (string) $current['event_date'];
		}
		?>
		<p>
			<?php
			echo esc_html( (string) $current['booking_number'] ) . ' &nbsp; ';
			printf(
				/* translators: 1: customer name, 2: date and time, 3: event. */
				esc_html__( '%1$s — %2$s, %3$s', 'simple-event-booking' ),
				esc_html( (string) $current['name'] ),
				esc_html( SEB_Booking::format_datetime( (string) $current['event_date'], (string) $current['start_time'] ) ),
				esc_html( SEB_Rest::plain_title( (int) $current['event_id'] ) )
			);
			echo ' ' . wp_kses_post( SEB_Bookings_Page::status_badge( (string) $current['status'] ) );
			?>
		</p>
		<p class="description"><?php esc_html_e( 'Change the session, the number of people or the answers. Only the session, the number of people and the name are required.', 'simple-event-booking' ); ?></p>
		<?php
		self::render_error_notice();
		self::render_conflict();
		SEB_Manual_Booking::render_picker(
			$events,
			$event_id,
			$date,
			array(
				'view' => self::VIEW,
				'id'   => $id,
			)
		);

		$is_current = (int) $current['event_id'] === $event_id && (string) $current['event_date'] === $date;
		$sessions   = self::sessions( $current, $event_id, $date, $is_current );
		if ( array() === $sessions ) {
			echo '<p class="seb-add-no-session">' . esc_html__( 'There are no sessions on this day. You can still save a booking at a time that is not in the schedule.', 'simple-event-booking' ) . '</p>';
		}

		self::render_form( $current, $event_id, $date, $sessions, $is_current );
	}

	/**
	 * Sessions of the chosen day. The current session of the booking is marked, and added if it is no
	 * longer in the schedule.
	 *
	 * @param array<string, mixed> $current    Booking from SEB_Booking::get().
	 * @param int                  $event_id   Chosen event.
	 * @param string               $date       Chosen date.
	 * @param bool                 $is_current Whether the event and the date are those of the booking.
	 * @return array<int, array<string, mixed>>
	 */
	private static function sessions( array $current, int $event_id, string $date, bool $is_current ): array {
		$sessions = SEB_Schedule::get_sessions( $event_id, $date, $date )[ $date ] ?? array();
		if ( ! $is_current ) {
			return $sessions;
		}

		$time  = (string) $current['start_time'];
		$found = false;
		foreach ( array_keys( $sessions ) as $index ) {
			if ( $time === $sessions[ $index ]['time'] ) {
				$sessions[ $index ]['note'] = __( 'Current session of this booking', 'simple-event-booking' );
				$found                      = true;
			}
		}
		if ( ! $found ) {
			$sessions[] = array(
				'time' => $time,
				'note' => __( 'Current session of this booking (not in the schedule)', 'simple-event-booking' ),
			);
			usort( $sessions, static fn( $a, $b ) => strcmp( $a['time'], $b['time'] ) );
		}

		return $sessions;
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
	 * After someone else changed the booking first: what the staff member entered, next to the booking
	 * as it is now.
	 *
	 * @return void
	 */
	private static function render_conflict() {
		if ( null === self::$conflict ) {
			return;
		}
		?>
		<div class="notice notice-info inline seb-edit-conflict">
			<p><?php esc_html_e( 'The form below now shows the booking as it is now. Your input was not saved. Compare it with the booking as it is now, enter again the changes you want to keep, and save.', 'simple-event-booking' ); ?></p>
			<?php if ( array() !== self::$conflict ) : ?>
				<table class="widefat striped seb-edit-changes">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Item', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Now', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Your input (not saved)', 'simple-event-booking' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( self::$conflict as $change ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $change[0] ); ?></th>
								<td><?php echo nl2br( esc_html( $change[1] ) ); ?></td>
								<td><?php echo nl2br( esc_html( $change[2] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the form: the session, the people, the answers, the notice to the customer and the preview.
	 *
	 * @param array<string, mixed>             $current    Booking from SEB_Booking::get().
	 * @param int                              $event_id   Chosen event.
	 * @param string                           $date       Chosen date.
	 * @param array<int, array<string, mixed>> $sessions   Sessions to choose from.
	 * @param bool                             $is_current Whether the event and the date are those of the booking.
	 * @return void
	 */
	private static function render_form( array $current, int $event_id, string $date, array $sessions, bool $is_current ) {
		$submitted = array() !== self::$input;
		$errors    = self::$error ? (array) ( self::$error->get_error_data()['fields'] ?? array() ) : array();
		$time      = (string) ( self::$input['time'] ?? '' );
		// Only when the form is first shown; after a submission the submitted choice is shown.
		if ( ! $submitted && $is_current ) {
			$time = (string) $current['start_time'];
		} elseif ( ! $submitted ) {
			$open = wp_list_filter( $sessions, array( 'status' => SEB_Schedule::STATUS_AVAILABLE ) );
			$time = (string) ( array() === $open ? '' : reset( $open )['time'] );
		}
		$send    = $submitted ? ! empty( self::$input['send'] ) : (bool) is_email( (string) $current['email'] );
		$message = (string) ( self::$input['message'] ?? '' );
		$warned  = null !== self::$error && 'seb_warning' === self::$error->get_error_code();
		$warning = $warned ? self::$error->get_error_message() : (string) ( self::$preview['warning'] ?? '' );
		$key     = $warned ? (string) ( self::$error->get_error_data()['confirm'] ?? '' ) : (string) ( self::$preview['confirm'] ?? '' );
		$action  = self::url(
			(int) $current['id'],
			array(
				'event' => $event_id,
				'date'  => $date,
			)
		);
		?>
		<form method="post" action="<?php echo esc_url( $action ); ?>" class="seb-add-form seb-edit-form">
			<?php wp_nonce_field( self::nonce_action( (int) $current['id'] ) ); ?>
			<input type="hidden" name="seb_event" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<input type="hidden" name="seb_date" value="<?php echo esc_attr( $date ); ?>">
			<input type="hidden" name="seb_version" value="<?php echo esc_attr( (string) ( self::$input['version'] ?? SEB_Booking::version( $current ) ) ); ?>">
			<?php
			SEB_Manual_Booking::render_fields(
				$event_id,
				$sessions,
				$time,
				$submitted ? (array) self::$input['quantities'] : $current['quantities'],
				$submitted ? (array) self::$input['fields'] : self::answers( $current ),
				$errors,
				$submitted && ! empty( self::$input['other'] )
			);
			$removed = (int) $current['event_id'] === $event_id ? SEB_Booking::removed_people( $current ) : array();
			if ( array() !== $removed ) {
				echo '<p class="description seb-edit-removed-people">';
				printf(
					/* translators: %s: people such as "senior: 2". */
					esc_html__( 'This booking also has people in categories the event no longer has: %s. They are kept when the booking is changed.', 'simple-event-booking' ),
					esc_html( SEB_Booking::format_people( (int) $current['event_id'], $removed ) )
				);
				echo '</p>';
			}
			?>

			<h2><?php esc_html_e( 'Notice to the customer', 'simple-event-booking' ); ?></h2>
			<p>
				<label><input type="checkbox" name="seb_send" value="1" <?php checked( $send ); ?>> <?php esc_html_e( 'Send a notice of the change to the customer by email', 'simple-event-booking' ); ?></label><br>
				<span class="description"><?php esc_html_e( 'Sent to the email address above. If it is empty, no notice is sent.', 'simple-event-booking' ); ?></span>
			</p>
			<p>
				<label for="seb-message"><strong><?php esc_html_e( 'Message to add to the email (optional)', 'simple-event-booking' ); ?></strong></label><br>
				<textarea id="seb-message" name="seb_message" class="large-text" rows="4"><?php echo esc_textarea( $message ); ?></textarea>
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

			<?php
			if ( null !== self::$preview ) {
				self::render_preview( self::$preview, $send );
			}
			if ( '' !== $warning ) {
				SEB_Manual_Booking::render_warning( $warning, $key );
			}
			?>
			<p class="submit">
				<button type="submit" name="seb_preview" value="1" class="button"><?php esc_html_e( 'Update the preview', 'simple-event-booking' ); ?></button>
				<button type="submit" name="seb_save" value="1" class="button button-primary"><?php esc_html_e( 'Save the change', 'simple-event-booking' ); ?></button>
				<a class="button" href="<?php echo esc_url( SEB_Bookings_Page::booking_url( (int) $current['id'] ) ); ?>"><?php esc_html_e( 'Back to the booking', 'simple-event-booking' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Renders what changes and the email that will be sent.
	 *
	 * @param array<string, mixed> $preview Result of preview().
	 * @param bool                 $send    Whether the notice is to be sent.
	 * @return void
	 */
	private static function render_preview( array $preview, bool $send ) {
		?>
		<h2><?php esc_html_e( 'Changes', 'simple-event-booking' ); ?></h2>
		<?php if ( array() === $preview['changes'] ) : ?>
			<p><?php esc_html_e( 'Nothing is changed yet.', 'simple-event-booking' ); ?></p>
		<?php else : ?>
			<table class="widefat striped seb-edit-changes">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Item', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Before', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'After', 'simple-event-booking' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $preview['changes'] as $change ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $change[0] ); ?></th>
							<td><?php echo nl2br( esc_html( $change[1] ) ); ?></td>
							<td><?php echo nl2br( esc_html( $change[2] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( null !== $preview['mail'] ) : ?>
			<h2><?php esc_html_e( 'Email preview', 'simple-event-booking' ); ?></h2>
			<table class="widefat seb-mail-preview">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html_x( 'To', 'email recipient', 'simple-event-booking' ); ?></th>
						<td><?php echo esc_html( implode( ', ', $preview['mail']['to'] ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Subject', 'simple-event-booking' ); ?></th>
						<td><?php echo esc_html( $preview['mail']['subject'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Body', 'simple-event-booking' ); ?></th>
						<td><pre><?php echo esc_html( $preview['mail']['body'] ); ?></pre></td>
					</tr>
				</tbody>
			</table>
		<?php elseif ( $send ) : ?>
			<p><?php esc_html_e( 'No notice will be sent, because there is no email address.', 'simple-event-booking' ); ?></p>
		<?php endif; ?>
		<?php
	}
}
