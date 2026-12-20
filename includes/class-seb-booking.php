<?php
/**
 * Booking processing: validation, seat check and saving.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * The only place where bookings are created.
 *
 * Input is an array with keys `event` (int), `date` (Y-m-d), `time` (H:i),
 * `quantities` (people keyed by category key) and `fields` (answers keyed by field key).
 */
final class SEB_Booking {

	/**
	 * Seconds to wait while another booking for the same session is being saved.
	 */
	const LOCK_TIMEOUT = 5;

	/**
	 * Most people one category accepts.
	 */
	const MAX_QUANTITY = 99;

	/**
	 * Status changes staff can make: new status => status it must have now.
	 */
	const TRANSITIONS = array(
		'approved'  => 'pending',
		'declined'  => 'pending',
		'cancelled' => 'approved',
	);

	/**
	 * Staff operations and the status they lead to.
	 */
	const OPERATIONS = array(
		'approve' => 'approved',
		'decline' => 'declined',
		'cancel'  => 'cancelled',
	);

	/**
	 * Statuses in which staff can change the details of a booking.
	 */
	const EDITABLE = array( 'pending', 'approved' );

	/**
	 * Characters used in booking numbers (without look-alikes such as 0 and O).
	 */
	const NUMBER_CHARACTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/**
	 * Answers with their own column in the bookings table. Other answers are saved in `extra_fields`.
	 */
	const COLUMNS = array( 'name', 'name_kana', 'email', 'phone', 'note' );

	/**
	 * Checks whether a booking would be accepted, without saving it.
	 *
	 * @param array<string, mixed>   $input Input (see class description).
	 * @param DateTimeImmutable|null $now   Current time (for tests).
	 * @return array<string, mixed>|WP_Error Validated booking.
	 */
	public static function check( array $input, ?DateTimeImmutable $now = null ) {
		$booking = self::validate( $input );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		return self::check_session( $booking, $now ) ?? $booking;
	}

	/**
	 * Saves a booking as pending.
	 *
	 * The seats are counted again while the session is locked, so two customers
	 * cannot both get the last seat. After saving, the action `seb_booking_created`
	 * runs with the booking ID (emails are sent there).
	 *
	 * @param array<string, mixed>   $input Input (see class description).
	 * @param DateTimeImmutable|null $now   Current time (for tests).
	 * @return string|WP_Error Booking number.
	 */
	public static function create( array $input, ?DateTimeImmutable $now = null ) {
		global $wpdb;

		$booking = self::validate( $input );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		$lock = self::lock_name( $booking['event_id'], $booking['event_date'], $booking['start_time'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) );
		if ( 1 !== (int) $locked ) {
			return self::error( 'busy', __( 'The site is busy. Please try again in a moment.', 'simple-event-booking' ), 503 );
		}

		try {
			$saved = self::check_session( $booking, $now ) ?? self::insert( $booking, $now );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		/**
		 * Runs after a booking is saved, outside the lock.
		 *
		 * @param int $booking_id Booking ID.
		 */
		do_action( 'seb_booking_created', $saved['id'] );

		return $saved['number'];
	}

	/**
	 * Saves a booking that staff received in another way, such as by phone, as confirmed.
	 *
	 * Only the session, the people and the name are required. No email is sent. A closed day, a
	 * passed deadline or too few seats only stop the saving until the staff member confirms it
	 * ($confirmed: the key of the warning they saw, see warning_key()); this is checked again while
	 * the session is locked, and a warning that differs from the confirmed one is shown again. The
	 * limit per booking does
	 * not apply. A time without a session can be saved the same way: only the booking is saved, and no
	 * session is made (see unscheduled_warning()).
	 *
	 * @param array<string, mixed>   $input     Input (see class description).
	 * @param int                    $user_id   Staff member who adds the booking.
	 * @param string                 $confirmed Key of the warning that the staff member confirmed
	 *                                          (`confirm` of the warning error); empty if none.
	 * @param DateTimeImmutable|null $now       Current time (for tests).
	 * @return array{id: int, number: string}|WP_Error The error `seb_warning` asks for the confirmation;
	 *                                                 its data has the key to confirm it (`confirm`).
	 */
	public static function create_manual( array $input, int $user_id, string $confirmed = '', ?DateTimeImmutable $now = null ) {
		global $wpdb;

		$booking = self::validate( $input, true );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		$lock = self::lock_name( $booking['event_id'], $booking['event_date'], $booking['start_time'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) );
		if ( 1 !== (int) $locked ) {
			return self::error( 'busy', __( 'The site is busy. Please try again in a moment.', 'simple-event-booking' ), 503 );
		}

		try {
			$session = SEB_Schedule::get_session( $booking['event_id'], $booking['event_date'], $booking['start_time'], $now );
			$warning = null === $session ? self::unscheduled_warning( $booking, $now ) : self::manual_warning( $session, $booking['counted_people'] );
			$key     = self::warning_key( 'add', $booking, $warning );
			$saved   = '' !== $warning && ! hash_equals( $key, $confirmed ) ? self::error( 'warning', $warning, 409, array( 'confirm' => $key ) ) : self::insert( $booking, $now, $user_id );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return $saved;
	}

	/**
	 * Checks a booking from another booking system without saving it.
	 *
	 * @param array<string, mixed>   $input    Input (see class description).
	 * @param int                    $reserved Seats that other bookings to be imported will use.
	 * @param DateTimeImmutable|null $now      Current time (for tests).
	 * @param bool                   $add      Whether a session may be added when there is none at that time.
	 * @return array{warning: string, counted: int, added: bool, capacity: int}|WP_Error The warning is empty if
	 *         nothing stands in the way. `added` tells that the session does not exist yet and will be added
	 *         with this capacity.
	 */
	public static function check_imported( array $input, int $reserved = 0, ?DateTimeImmutable $now = null, bool $add = false ) {
		$booking = self::validate( $input, true );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		$checked = self::import_warning( $booking, $reserved, $add, $now );

		return is_wp_error( $checked ) ? $checked : $checked + array( 'counted' => $booking['counted_people'] );
	}

	/**
	 * Saves a booking that another booking system has already accepted. No email is sent.
	 *
	 * Like create_manual(), but the deadline and the booking period do not matter, and the same booking
	 * ($source_key) is never saved twice.
	 *
	 * @param array<string, mixed>   $input      Input (see class description). `unanswered` can list keys of
	 *                                           fields without an answer; they are not saved as empty ones.
	 * @param int                    $user_id    Administrator who imports.
	 * @param string                 $source_key Identifies the booking in the other system.
	 * @param string                 $status     Either pending or approved.
	 * @param string                 $received   When the other system received it, Y-m-d H:i:s in the site time zone.
	 * @param string                 $accepted   Warning from check_imported() that the administrator accepted;
	 *                                           the booking is not saved if there is another one by now.
	 * @param DateTimeImmutable|null $now        Current time (for tests).
	 * @param bool                   $add        Whether to add the session if there is none at that time (only
	 *                                           when check_imported() told the administrator so).
	 * @return array{id: int, number: string}|WP_Error
	 */
	public static function create_imported( array $input, int $user_id, string $source_key, string $status, string $received, string $accepted = '', ?DateTimeImmutable $now = null, bool $add = false ) {
		global $wpdb;

		$booking = self::validate( $input, true );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		// "No answer" is not the same as an unchecked checkbox.
		$booking['answers'] = array_diff_key( $booking['answers'], array_flip( (array) ( $input['unanswered'] ?? array() ) ) );

		$changes = array( 'source_key' => $source_key );
		$time    = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $received, wp_timezone() );
		if ( $time && $time->format( 'Y-m-d H:i:s' ) === $received ) {
			// The other system does not tell when and by whom it was confirmed. With the time of the import,
			// a booking for tomorrow could miss its reminder as if the customer had just been told.
			$changes['created_at']  = $received;
			$changes['approved_at'] = $received;
			$changes['approved_by'] = null;
		}
		if ( 'pending' === $status ) {
			$changes['status'] = 'pending';
			foreach ( array( 'approved_by', 'approved_at', 'updated_by', 'updated_at' ) as $column ) {
				$changes[ $column ] = null;
			}
		}

		$lock = self::lock_name( $booking['event_id'], $booking['event_date'], $booking['start_time'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) );
		if ( 1 !== (int) $locked ) {
			return self::error( 'busy', __( 'The site is busy. Please try again in a moment.', 'simple-event-booking' ), 503 );
		}

		try {
			// The key is unique in the table too; asking first avoids a database error in the log.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_key = %s', SEB_Install::table_name( 'bookings' ), $source_key ) );
			if ( null !== $exists ) {
				$saved = self::error( 'already_imported', __( 'This booking was already imported.', 'simple-event-booking' ), 409 );
			} else {
				$checked = self::import_warning( $booking, 0, $add, $now );
				if ( is_wp_error( $checked ) ) {
					$saved = $checked;
				} elseif ( '' !== $checked['warning'] && $checked['warning'] !== $accepted ) {
					$saved = self::error( 'warning', $checked['warning'], 409 );
				} else {
					$saved = self::insert_with_session( $booking, $now, $user_id, $changes, $checked['added'] );
				}
			}
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return $saved;
	}

	/**
	 * Saves an imported booking, after adding its session if needed. The lock of the session must be held.
	 *
	 * @param array<string, mixed>   $booking Validated booking.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @param int                    $user_id Administrator who imports.
	 * @param array<string, mixed>   $changes Columns for insert().
	 * @param bool                   $add     Whether the session must be added first.
	 * @return array{id: int, number: string}|WP_Error
	 */
	private static function insert_with_session( array $booking, ?DateTimeImmutable $now, int $user_id, array $changes, bool $add ) {
		$override = $add ? SEB_Rules::add_session( $booking['event_id'], $booking['event_date'], $booking['start_time'] ) : 0;
		if ( $add && 0 === $override ) {
			return self::error( 'not_saved', __( 'Your booking could not be saved. Please try again.', 'simple-event-booking' ), 500 );
		}

		$saved = self::insert( $booking, $now, $user_id, $changes );
		if ( is_wp_error( $saved ) && $override > 0 ) {
			// Without its booking, the session would only be a surprise in the schedule.
			SEB_Rules::delete_override( $override );
		}

		return $saved;
	}

	/**
	 * Why an administrator should think twice before importing a booking: a closed day or too few
	 * seats. The deadline and the booking period only matter for new bookings.
	 *
	 * @param array<string, mixed>   $booking  Validated booking.
	 * @param int                    $reserved Seats that other bookings to be imported will use.
	 * @param bool                   $add      Whether a session may be added when there is none at that time.
	 * @param DateTimeImmutable|null $now      Current time.
	 * @return array{warning: string, added: bool, capacity: int}|WP_Error The warning is empty if nothing stands
	 *         in the way; an error if there is no session (and none can be added).
	 */
	private static function import_warning( array $booking, int $reserved, bool $add, ?DateTimeImmutable $now ) {
		$session = SEB_Schedule::get_session( $booking['event_id'], $booking['event_date'], $booking['start_time'], $now );
		$added   = false;
		if ( null === $session && SEB_Schedule::is_stopped( $booking['event_id'], $booking['event_date'], $booking['start_time'] ) ) {
			return self::error( 'stopped', __( 'This session is stopped on this day (on the Closures screen or by an override of the event). Remove the stop to import it.', 'simple-event-booking' ), 409 );
		}
		if ( null === $session && $add ) {
			$session = SEB_Schedule::get_added_session( $booking['event_id'], $booking['event_date'], $booking['start_time'], $now );
			$added   = null !== $session;
		}
		if ( null === $session ) {
			return self::error( 'unavailable', __( 'There is no session at this date and time.', 'simple-event-booking' ), 409 );
		}
		if ( SEB_Schedule::STATUS_CLOSED !== $session['status'] ) {
			$session['status'] = SEB_Schedule::STATUS_AVAILABLE;
		}
		$session['remaining'] = max( 0, $session['remaining'] - $reserved );

		return array(
			'warning'  => self::manual_warning( $session, $booking['counted_people'] ),
			'added'    => $added,
			'capacity' => (int) $session['capacity'],
		);
	}

	/**
	 * Why staff should think twice before saving a booking at a time without a session. Such a booking
	 * is saved alone: no session is made, so customers cannot book the time and the seats are not
	 * counted against a capacity. A closed day and a passed deadline are told as for a session.
	 *
	 * @param array<string, mixed>   $booking Validated booking.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @return string Never empty.
	 */
	private static function unscheduled_warning( array $booking, ?DateTimeImmutable $now ): string {
		$warnings = array( __( 'This time is not in the schedule. Only the booking is saved, and no session is made (it is not shown on the booking calendar for customers, and the capacity is not checked).', 'simple-event-booking' ) );
		if ( SEB_Schedule::is_stopped( $booking['event_id'], $booking['event_date'], $booking['start_time'] ) ) {
			$warnings[] = __( 'The session at this time is stopped (on the Closures screen or by an override of the event).', 'simple-event-booking' );
		}

		$warnings[] = self::unscheduled_status_warning( $booking, $now );

		return implode( ' ', array_filter( $warnings ) );
	}

	/**
	 * Closed day or passed deadline (start time included) at a time without a session, as for a
	 * session. There is no capacity, so the seats are not told.
	 *
	 * @param array<string, mixed>   $booking Validated booking.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @return string Empty if neither.
	 */
	private static function unscheduled_status_warning( array $booking, ?DateTimeImmutable $now ): string {
		$status = SEB_Schedule::get_unscheduled_status( $booking['event_id'], $booking['event_date'], $booking['start_time'], $now );
		if ( ! in_array( $status, array( SEB_Schedule::STATUS_CLOSED, SEB_Schedule::STATUS_DEADLINE ), true ) ) {
			return '';
		}

		return self::manual_warning(
			array(
				'status'    => $status,
				'remaining' => PHP_INT_MAX,
				'capacity'  => 0,
			),
			0
		);
	}

	/**
	 * Key that ties the confirmation of a warning to what the staff member saw: the action (with the
	 * booking and its version when it is changed), the event, the date, the start time, the people
	 * and the warning itself. Saving checks it again while locked, so a confirmation never covers
	 * another session, other people or a warning that changed in the meantime.
	 *
	 * @param string               $action  "add", or "edit:<booking ID>:<version>".
	 * @param array<string, mixed> $booking Validated booking.
	 * @param string               $warning Warning.
	 * @return string Empty when there is no warning.
	 */
	private static function warning_key( string $action, array $booking, string $warning ): string {
		if ( '' === $warning ) {
			return '';
		}

		return wp_hash(
			(string) wp_json_encode(
				array(
					$action,
					(int) $booking['event_id'],
					(string) $booking['event_date'],
					(string) $booking['start_time'],
					$booking['quantities'],
					$warning,
				)
			),
			'nonce'
		);
	}

	/**
	 * Why staff should think twice before adding a booking to a session.
	 *
	 * @param array<string, mixed> $session Session from SEB_Schedule.
	 * @param int                  $counted People who use seats.
	 * @return string Empty if nothing stands in the way.
	 */
	public static function manual_warning( array $session, int $counted ): string {
		$warnings = array();
		if ( SEB_Schedule::STATUS_CLOSED === $session['status'] ) {
			$warnings[] = __( 'This day is a closed day.', 'simple-event-booking' );
		} elseif ( SEB_Schedule::STATUS_DEADLINE === $session['status'] ) {
			$warnings[] = __( 'Booking for this session has closed (deadline or start time passed).', 'simple-event-booking' );
		} elseif ( SEB_Schedule::STATUS_OUTSIDE === $session['status'] ) {
			$warnings[] = __( 'This session is after the booking period, so customers cannot book it yet.', 'simple-event-booking' );
		}
		if ( $session['remaining'] < $counted ) {
			$warnings[] = sprintf(
				/* translators: 1: seats left, 2: capacity. */
				_n( 'Only %1$d seat is left (capacity %2$d). Saving goes over the capacity.', 'Only %1$d seats are left (capacity %2$d). Saving goes over the capacity.', (int) $session['remaining'], 'simple-event-booking' ),
				(int) $session['remaining'],
				(int) $session['capacity']
			);
		}

		return implode( ' ', $warnings );
	}

	/**
	 * Whether staff can change the details of a booking in this status.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function can_edit( string $status ): bool {
		return in_array( $status, self::EDITABLE, true );
	}

	/**
	 * A fingerprint of a saved booking. The edit screen sends it back, so a change made by someone
	 * else in the meantime is noticed.
	 *
	 * @param array<string, mixed> $booking Booking from get().
	 * @return string
	 */
	public static function version( array $booking ): string {
		return md5( (string) wp_json_encode( $booking ) );
	}

	/**
	 * Checks a change of a booking without saving it.
	 *
	 * @param array<string, mixed>   $current Booking from get().
	 * @param array<string, mixed>   $input   Input (see class description).
	 * @param DateTimeImmutable|null $now     Current time (for tests).
	 * @return array{after: array<string, mixed>, warning: string, rescheduled: bool}|WP_Error The booking
	 *         as it would be after the change, and why staff should think twice.
	 */
	public static function prepare_edit( array $current, array $input, ?DateTimeImmutable $now = null ) {
		if ( ! self::can_edit( (string) $current['status'] ) ) {
			return self::error( 'status', __( 'Only pending and confirmed bookings can be changed.', 'simple-event-booking' ), 409 );
		}
		if ( SEB_Privacy::is_anonymized( $current ) ) {
			return self::error( 'anonymized', __( 'The personal data of this booking has been anonymized, so it cannot be changed.', 'simple-event-booking' ), 409 );
		}

		$booking = self::validate( $input, true, $current );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		return self::check_edit( $current, $booking, $now );
	}

	/**
	 * Saves a change of a booking made by staff, such as a new date asked for by phone.
	 *
	 * Like adding a booking manually, only the session, the people and the name are required, and a
	 * closed day, a passed deadline or too few seats only stop the saving until the staff member
	 * confirms it. Changing only other details (or fewer people) gives no warning. The change is saved
	 * only if nobody changed the booking since the screen was opened ($version). No email is sent here.
	 *
	 * The booking and the new session are both locked while the version is checked and the row is
	 * written, so two changes made from the same version (even to different sessions) never both succeed.
	 *
	 * @param int                    $id        Booking ID.
	 * @param array<string, mixed>   $input     Input (see class description).
	 * @param string                 $version   version() of the booking when the screen was opened.
	 * @param int                    $user_id   Staff member who changes the booking.
	 * @param string                 $confirmed Key of the warning that the staff member confirmed
	 *                                          (`confirm` of the warning error or of prepare_edit()).
	 * @param DateTimeImmutable|null $now       Current time (for tests).
	 * @return array{rescheduled: bool, booking: array<string, mixed>}|WP_Error The booking as saved, for the
	 *                                           notice to the customer. The error `seb_warning` asks for
	 *                                           the confirmation; `seb_changed` means someone else changed it first.
	 */
	public static function update( int $id, array $input, string $version, int $user_id, string $confirmed = '', ?DateTimeImmutable $now = null ) {
		global $wpdb;

		$current = self::get( $id );
		if ( null === $current ) {
			return self::error( 'not_found', __( 'This booking was not found.', 'simple-event-booking' ), 404 );
		}
		if ( ! self::can_edit( (string) $current['status'] ) ) {
			return self::error( 'status', __( 'Only pending and confirmed bookings can be changed.', 'simple-event-booking' ), 409 );
		}
		if ( SEB_Privacy::is_anonymized( $current ) ) {
			return self::error( 'anonymized', __( 'The personal data of this booking has been anonymized, so it cannot be changed.', 'simple-event-booking' ), 409 );
		}

		$booking = self::validate( $input, true, $current );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		// The booking first, then the session: always in this order.
		$locks = array(
			self::booking_lock_name( $id ),
			self::lock_name( $booking['event_id'], $booking['event_date'], $booking['start_time'] ),
		);
		$taken = array();
		foreach ( $locks as $lock ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
			if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) ) ) {
				break;
			}
			$taken[] = $lock;
		}

		try {
			if ( count( $taken ) < count( $locks ) ) {
				$checked = self::error( 'busy', __( 'The site is busy. Please try again in a moment.', 'simple-event-booking' ), 503 );
			} else {
				// Read again while the booking and the session are locked: the seats are counted from here on.
				$current = self::get( $id );
				$checked = null === $current || self::version( $current ) !== $version ? self::conflict() : self::check_edit( $current, $booking, $now );
				if ( ! is_wp_error( $checked ) && '' !== $checked['warning'] && ! hash_equals( $checked['confirm'], $confirmed ) ) {
					$checked = self::error( 'warning', $checked['warning'], 409, array( 'confirm' => $checked['confirm'] ) );
				}
				if ( ! is_wp_error( $checked ) ) {
					$checked = self::save_edit( $current, $checked, $user_id, $now );
				}
				if ( ! is_wp_error( $checked ) ) {
					$checked['booking'] = self::get( $id );
				}
			}
		} finally {
			foreach ( array_reverse( $taken ) as $lock ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database lock.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		/**
		 * Runs after staff changed the details of a booking, outside the lock.
		 *
		 * @param int $id Booking ID.
		 */
		do_action( 'seb_booking_changed', $id );

		return $checked;
	}

	/**
	 * What changed: label, value before and value after, in the order of the details table.
	 *
	 * @param array<string, mixed> $before Booking from get().
	 * @param array<string, mixed> $after  The same booking after the change (see prepare_edit()).
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	public static function changes( array $before, array $after ): array {
		$old = array_column( self::detail_rows( $before ), 1, 0 );
		$new = array_column( self::detail_rows( $after ), 1, 0 );
		$out = array();

		foreach ( array_unique( array_merge( array_keys( $new ), array_keys( $old ) ) ) as $label ) {
			$was  = $old[ $label ] ?? '';
			$will = $new[ $label ] ?? '';
			if ( $was !== $will ) {
				$out[] = array( (string) $label, $was, $will );
			}
		}

		return $out;
	}

	/**
	 * Checks the session of a change and builds the booking as it would be after it.
	 *
	 * @param array<string, mixed>   $current Booking from get().
	 * @param array<string, mixed>   $booking Validated input.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @return array{after: array<string, mixed>, warning: string, rescheduled: bool}|WP_Error
	 */
	private static function check_edit( array $current, array $booking, ?DateTimeImmutable $now ) {
		$session = SEB_Schedule::get_session( $booking['event_id'], $booking['event_date'], $booking['start_time'], $now );
		$warning = '';

		$rescheduled = (int) $current['event_id'] !== $booking['event_id']
			|| (string) $current['event_date'] !== $booking['event_date']
			|| (string) $current['start_time'] !== $booking['start_time'];

		if ( $rescheduled ) {
			$warning = null === $session ? self::unscheduled_warning( $booking, $now ) : self::manual_warning( $session, $booking['counted_people'] );
		} elseif ( null === $session && $booking['counted_people'] > (int) $current['counted_people'] ) {
			// Not in the schedule: there is no capacity, but a closed day or a passed deadline is told.
			$warning = self::unscheduled_status_warning( $booking, $now );
		} elseif ( null !== $session && $booking['counted_people'] > (int) $current['counted_people'] ) {
			// The seats of this booking are free for itself. The remaining seats of the session are
			// never below 0, so they are counted again without this booking (it may be over the capacity).
			$session['remaining'] = max( 0, (int) $session['capacity'] - ( (int) $session['booked'] - (int) $current['counted_people'] ) );

			$warning = self::manual_warning( $session, $booking['counted_people'] );
		}

		return array(
			'after'       => self::apply_edit( $current, $booking ),
			'warning'     => $warning,
			'confirm'     => self::warning_key( 'edit:' . (int) $current['id'] . ':' . self::version( $current ), $booking, $warning ),
			'rescheduled' => $rescheduled,
		);
	}

	/**
	 * The booking with the new session, people and answers. Answers that were not asked (the consent
	 * checkbox, hidden or deleted fields) are kept.
	 *
	 * @param array<string, mixed> $current Booking from get().
	 * @param array<string, mixed> $booking Validated input.
	 * @return array<string, mixed> Like get() returns it.
	 */
	private static function apply_edit( array $current, array $booking ): array {
		$after = array_merge(
			$current,
			array(
				'event_id'       => $booking['event_id'],
				'event_date'     => $booking['event_date'],
				'start_time'     => $booking['start_time'],
				'quantities'     => $booking['quantities'],
				'total_people'   => $booking['total_people'],
				'counted_people' => $booking['counted_people'],
			)
		);
		foreach ( self::COLUMNS as $column ) {
			if ( array_key_exists( $column, $booking['answers'] ) ) {
				$after[ $column ] = $booking['answers'][ $column ];
			}
		}

		$old   = array_column( $current['extra_fields'], null, 'key' );
		$extra = array();
		foreach ( SEB_Form_Fields::get_visible_fields() as $key => $field ) {
			if ( in_array( $key, self::COLUMNS, true ) ) {
				continue;
			}
			if ( array_key_exists( $key, $booking['answers'] ) ) {
				$extra[] = array(
					'key'   => $key,
					'label' => $field['label'],
					'type'  => $field['type'],
					'value' => $booking['answers'][ $key ],
				);
			} elseif ( isset( $old[ $key ] ) ) {
				$extra[] = $old[ $key ];
			}
			unset( $old[ $key ] );
		}
		$after['extra_fields'] = array_merge( $extra, array_values( $old ) );

		return $after;
	}

	/**
	 * Writes a checked change. The session must be locked. The row is changed only if its status and
	 * the times of the last changes are still those that were read.
	 *
	 * @param array<string, mixed>   $current Booking from get().
	 * @param array<string, mixed>   $checked Result of check_edit().
	 * @param int                    $user_id Staff member.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @return array{rescheduled: bool}|WP_Error
	 */
	private static function save_edit( array $current, array $checked, int $user_id, ?DateTimeImmutable $now ) {
		global $wpdb;

		$after = $checked['after'];
		$time  = ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d H:i:s' );
		$data  = array(
			'event_id'       => $after['event_id'],
			'event_date'     => $after['event_date'],
			'start_time'     => $after['start_time'] . ':00',
			'quantities'     => wp_json_encode( $after['quantities'] ),
			'total_people'   => $after['total_people'],
			'counted_people' => $after['counted_people'],
			'extra_fields'   => wp_json_encode( $after['extra_fields'], JSON_UNESCAPED_UNICODE ),
			'changed_by'     => $user_id,
			'changed_at'     => $time,
		);
		foreach ( self::COLUMNS as $column ) {
			$data[ $column ] = (string) $after[ $column ];
		}
		if ( $checked['rescheduled'] ) {
			$data['rescheduled_at'] = $time;
		}

		$sets = array();
		$args = array( SEB_Install::table_name( 'bookings' ) );
		foreach ( $data as $column => $value ) {
			$sets[] = '%i = %s';
			array_push( $args, $column, (string) $value );
		}
		array_push( $args, (int) $current['id'], (string) $current['status'], (string) $current['updated_at'], (string) $current['changed_at'] );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table; the placeholders are built above, one per value.
		$query   = $wpdb->prepare(
			'UPDATE %i SET ' . implode( ', ', $sets ) . " WHERE id = %d AND status = %s AND COALESCE( updated_at, '' ) = %s AND COALESCE( changed_at, '' ) = %s",
			$args
		);
		$changed = SEB_DB::run_private( static fn() => $wpdb->query( $query ), 'booking_update', (int) $current['id'] );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( 0 === $changed ) {
			// Nothing was written: either someone else changed the row, or every value was already the same.
			$row     = self::get( (int) $current['id'] );
			$changed = null !== $row && self::version( $row ) === self::version( $current ) ? 1 : 0;
		}
		if ( 1 !== $changed ) {
			return self::conflict();
		}

		return array( 'rescheduled' => $checked['rescheduled'] );
	}

	/**
	 * The error for a booking that someone else changed first.
	 *
	 * @return WP_Error
	 */
	private static function conflict(): WP_Error {
		return self::error( 'changed', __( 'Someone else changed this booking first. Please check it again.', 'simple-event-booking' ), 409 );
	}

	/**
	 * Loads a saved booking.
	 *
	 * Returns the table row with `id`, `event_id`, `total_people` and `counted_people` as integers,
	 * `quantities` (people keyed by category key), `extra_fields` (list of `key`, `label`, `value`)
	 * and `start_time` as H:i.
	 *
	 * @param int $id Booking ID.
	 * @return array<string, mixed>|null Null if there is no such booking.
	 */
	public static function get( int $id ): ?array {
		global $wpdb;

		$table = SEB_Install::table_name( 'bookings' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; the name is not user input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * Deletes a booking and its mail log for good. No email is sent.
	 *
	 * Bookings of any status can be deleted; a pending or confirmed booking frees its seats.
	 *
	 * @param int $id Booking ID.
	 * @return bool True if the booking was deleted, false if there was no such booking.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$deleted = $wpdb->delete( SEB_Install::table_name( 'bookings' ), array( 'id' => $id ), array( '%d' ) );
		if ( ! $deleted ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$wpdb->delete( SEB_Install::table_name( 'mail_log' ), array( 'booking_id' => $id ), array( '%d' ) );

		return true;
	}

	/**
	 * Converts a row of the bookings table as get() returns it.
	 *
	 * @param array<string, mixed> $row Table row.
	 * @return array<string, mixed>
	 */
	public static function decode( array $row ): array {
		foreach ( array( 'id', 'event_id', 'total_people', 'counted_people' ) as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		foreach ( array( 'quantities', 'extra_fields' ) as $column ) {
			$value          = json_decode( (string) $row[ $column ], true );
			$row[ $column ] = is_array( $value ) ? $value : array();
		}
		$row['start_time'] = substr( (string) $row['start_time'], 0, 5 );

		return $row;
	}

	/**
	 * Everything about a booking that the customer chose or entered, as label and value.
	 * Empty answers are left out.
	 *
	 * @param array<string, mixed> $booking Booking from get().
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function detail_rows( array $booking ): array {
		$fields = SEB_Form_Fields::get_fields();
		$rows   = array(
			array( __( 'Event', 'simple-event-booking' ), SEB_Rest::plain_title( $booking['event_id'] ) ),
			array( __( 'Date and time', 'simple-event-booking' ), self::format_datetime( (string) $booking['event_date'], (string) $booking['start_time'] ) ),
			array( __( 'Number of people', 'simple-event-booking' ), self::format_people( $booking['event_id'], $booking['quantities'] ) ),
			array( __( 'Price', 'simple-event-booking' ), self::format_price( self::total_price( $booking['event_id'], $booking['quantities'] ) ) ),
		);

		foreach ( self::COLUMNS as $column ) {
			$rows[] = array( $fields[ $column ]['label'] ?? $column, (string) $booking[ $column ] );
		}
		foreach ( $booking['extra_fields'] as $extra ) {
			$rows[] = array( (string) ( $extra['label'] ?? '' ), self::extra_value( $extra ) );
		}

		return array_values( array_filter( $rows, static fn( $row ) => '' !== $row[1] ) );
	}

	/**
	 * An answer from `extra_fields` as people see it: a checkbox answer is "Yes" or "No".
	 *
	 * The type saved with the answer is used, so changing or deleting the field later does not change
	 * the meaning of old answers. Answers saved before the type was saved are shown as they are,
	 * except for the built-in fields, whose type cannot change. The type is not guessed from the
	 * current form or from the value.
	 *
	 * @param array<string, mixed> $extra One item of `extra_fields`.
	 * @return string
	 */
	public static function extra_value( array $extra ): string {
		$value = (string) ( $extra['value'] ?? '' );
		$type  = $extra['type'] ?? ( SEB_Form_Fields::built_in()[ (string) ( $extra['key'] ?? '' ) ]['type'] ?? '' );
		if ( 'checkbox' !== $type ) {
			return $value;
		}

		return '' === $value ? __( 'No', 'simple-event-booking' ) : __( 'Yes', 'simple-event-booking' );
	}

	/**
	 * Whether staff may change a booking from one status to another.
	 *
	 * @param string $from Current status.
	 * @param string $to   New status.
	 * @return bool
	 */
	public static function can_change_status( string $from, string $to ): bool {
		return ( self::TRANSITIONS[ $to ] ?? null ) === $from;
	}

	/**
	 * Approves, declines or cancels a booking, then emails the customer.
	 *
	 * The status is changed only if it has not been changed by someone else in the meantime.
	 * A failed email does not undo the change.
	 *
	 * @param int                    $id      Booking ID.
	 * @param string                 $status  New status: approved, declined or cancelled.
	 * @param string                 $message Message added to the email.
	 * @param int                    $user_id Staff member who made the change.
	 * @param DateTimeImmutable|null $now     Current time (for tests).
	 * @return array{status: string, mail_sent: bool}|WP_Error
	 */
	public static function change_status( int $id, string $status, string $message = '', int $user_id = 0, ?DateTimeImmutable $now = null ) {
		global $wpdb;

		$booking = self::get( $id );
		if ( null === $booking ) {
			return self::error( 'not_found', __( 'This booking was not found.', 'simple-event-booking' ), 404 );
		}
		if ( ! self::can_change_status( (string) $booking['status'], $status ) ) {
			return self::error( 'status', __( 'This operation is not available for the current status.', 'simple-event-booking' ), 409 );
		}
		if ( 'approved' === $status && ! SEB_Settings::has_shop_phone() ) {
			// The confirmation email must tell customers whom to call to cancel.
			return self::error( 'no_shop_phone', __( 'Bookings cannot be approved until the shop phone number is set in Settings.', 'simple-event-booking' ), 409 );
		}

		$time = ( $now ?? new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d H:i:s' );
		$data = array(
			'status'     => $status,
			'updated_by' => $user_id,
			'updated_at' => $time,
		);
		if ( 'approved' === $status ) {
			$data['approved_by'] = $user_id;
			$data['approved_at'] = $time;
		}

		// The current status is part of the condition, so only one of two simultaneous clicks changes it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$changed = $wpdb->update(
			SEB_Install::table_name( 'bookings' ),
			$data,
			array(
				'id'     => $id,
				'status' => self::TRANSITIONS[ $status ],
			)
		);
		if ( 1 !== $changed ) {
			return self::error( 'status', __( 'This operation is not available for the current status.', 'simple-event-booking' ), 409 );
		}

		/**
		 * Runs after staff changed the status of a booking.
		 *
		 * @param int    $id     Booking ID.
		 * @param string $status New status.
		 */
		do_action( 'seb_booking_status_changed', $id, $status );

		return array(
			'status'    => $status,
			'mail_sent' => SEB_Mailer::send( $id, $status, $message ),
		);
	}

	/**
	 * People per category, such as "Adult: 2 / Child: 1".
	 *
	 * @param int               $event_id   Event post ID.
	 * @param array<string,int> $quantities People keyed by category key.
	 * @return string
	 */
	public static function format_people( int $event_id, array $quantities ): string {
		$people     = array();
		$categories = SEB_Event_Type::get_settings( $event_id )['categories'];
		foreach ( $categories as $category ) {
			$quantity = (int) ( $quantities[ $category['key'] ] ?? 0 );
			if ( $quantity > 0 ) {
				/* translators: 1: category such as "Adult", 2: number of people. */
				$people[] = sprintf( __( '%1$s: %2$d', 'simple-event-booking' ), $category['label'], $quantity );
			}
		}
		// Categories the event no longer has are shown with their key, as in the CSV file.
		$removed = array_filter( array_diff_key( array_map( 'intval', $quantities ), array_flip( array_column( $categories, 'key' ) ) ) );
		if ( array() !== $removed ) {
			$people[] = self::format_quantities( $removed );
		}

		return implode( ' / ', $people );
	}

	/**
	 * Total price, using the current prices of the event.
	 *
	 * @param int               $event_id   Event post ID.
	 * @param array<string,int> $quantities People keyed by category key.
	 * @return int
	 */
	public static function total_price( int $event_id, array $quantities ): int {
		$price = 0;
		foreach ( SEB_Event_Type::get_settings( $event_id )['categories'] as $category ) {
			$price += (int) ( $quantities[ $category['key'] ] ?? 0 ) * (int) $category['price'];
		}

		return $price;
	}

	/**
	 * Name of the database lock for changing one booking.
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	public static function booking_lock_name( int $id ): string {
		return 'seb_' . md5( DB_NAME . SEB_Install::table_name( 'bookings' ) . "|booking|{$id}" );
	}

	/**
	 * Name of the database lock for a session.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $date     Date, Y-m-d.
	 * @param string $time     Start time, H:i.
	 * @return string
	 */
	public static function lock_name( int $event_id, string $date, string $time ): string {
		// Locks are shared by every site on the database server, so include this site's table name.
		return 'seb_' . md5( DB_NAME . SEB_Install::table_name( 'bookings' ) . "|{$event_id}|{$date}|{$time}" );
	}

	/**
	 * What the customer entered, for the confirmation step.
	 *
	 * @param array<string, mixed> $booking Booking from check().
	 * @return array<int, array{label: string, value: string}>
	 */
	public static function summary( array $booking ): array {
		$rows = array(
			array( __( 'Event', 'simple-event-booking' ), SEB_Rest::plain_title( $booking['event_id'] ) ),
			array( __( 'Date and time', 'simple-event-booking' ), self::format_datetime( $booking['event_date'], $booking['start_time'] ) ),
			array( __( 'Number of people', 'simple-event-booking' ), self::format_people( $booking['event_id'], $booking['quantities'] ) ),
			array( __( 'Price', 'simple-event-booking' ), self::format_price( self::total_price( $booking['event_id'], $booking['quantities'] ) ) ),
		);
		foreach ( SEB_Form_Fields::get_visible_fields() as $key => $field ) {
			$value = $booking['answers'][ $key ];
			if ( 'checkbox' === $field['type'] ) {
				$value = '' === $value ? __( 'No', 'simple-event-booking' ) : __( 'Yes', 'simple-event-booking' );
			}
			$rows[] = array( $field['label'], $value );
		}

		return array_map( static fn( $row ) => array_combine( array( 'label', 'value' ), $row ), $rows );
	}

	/**
	 * Why a session cannot be booked.
	 *
	 * @param string|null $status Session status, or null if there is no such session.
	 * @return string Empty if it can be booked.
	 */
	public static function status_message( ?string $status ): string {
		switch ( $status ) {
			case SEB_Schedule::STATUS_AVAILABLE:
				return '';
			case SEB_Schedule::STATUS_FULL:
				return __( 'Sorry, this session is now full. Please choose another date or time.', 'simple-event-booking' );
			case SEB_Schedule::STATUS_DEADLINE:
				return __( 'Booking for this session has closed. Please choose another date or time.', 'simple-event-booking' );
			case SEB_Schedule::STATUS_OUTSIDE:
				return __( 'This session is not open for booking yet. Please choose another date or time.', 'simple-event-booking' );
			default:
				return __( 'This session is not available. Please choose another date or time.', 'simple-event-booking' );
		}
	}

	/**
	 * Formats a price.
	 *
	 * @param int $price Price.
	 * @return string
	 */
	public static function format_price( int $price ): string {
		/* translators: %s: amount in yen. */
		return sprintf( __( '%s yen', 'simple-event-booking' ), number_format_i18n( $price ) );
	}

	/**
	 * Formats the date and start time of a session.
	 *
	 * @param string $date Date, Y-m-d.
	 * @param string $time Start time, H:i.
	 * @return string
	 */
	public static function format_datetime( string $date, string $time ): string {
		$day = self::format_date( $date );

		return '' !== $day ? $day . ' ' . $time : '';
	}

	/**
	 * Formats a date with the day of the week.
	 *
	 * @param string $date Date, Y-m-d.
	 * @return string
	 */
	public static function format_date( string $date ): string {
		$day = SEB_Schedule::parse_date( $date );

		return $day ? wp_date( get_option( 'date_format' ) . ' (D)', $day->getTimestamp() ) : '';
	}

	/**
	 * Validates everything that does not depend on the remaining seats.
	 *
	 * @param array<string, mixed> $input      Input (see class description).
	 * @param bool                 $staff      Whether staff add or change the booking: only the name is
	 *                                         required, and the limit per booking does not apply.
	 * @param array<string, mixed> $current    Booking being changed (from get()), or none. Its event may
	 *                                         stay even if it can no longer take bookings (such as an
	 *                                         event made private), and its people are kept (see edit_people()).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function validate( array $input, bool $staff = false, array $current = array() ) {
		$keep_event = (int) ( $current['event_id'] ?? 0 );
		$event_id   = absint( $input['event'] ?? 0 );
		$time       = SEB_Schedule::normalize_time( is_scalar( $input['time'] ?? '' ) ? (string) ( $input['time'] ?? '' ) : '' );
		$date       = is_scalar( $input['date'] ?? '' ) ? (string) ( $input['date'] ?? '' ) : '';
		if ( $staff && ( null === $time || null === SEB_Schedule::parse_date( $date ) ) ) {
			return self::error( 'invalid', __( 'Please check the highlighted fields.', 'simple-event-booking' ), 400, array( 'fields' => array( 'time' => __( 'Choose a session.', 'simple-event-booking' ) ) ) );
		}
		$kept = $keep_event > 0 && $keep_event === $event_id && array() !== SEB_Event_Type::get_settings( $event_id )['categories'];
		if ( null === $time || ! ( $kept || SEB_Schedule::is_bookable_event( $event_id ) ) ) {
			return self::error( 'unavailable', self::status_message( null ), 409 );
		}

		$settings = SEB_Event_Type::get_settings( $event_id );
		$answers  = SEB_Form_Fields::validate( (array) ( $input['fields'] ?? array() ), $staff ? SEB_Form_Fields::get_staff_fields() : null );
		$people   = self::validate_people( (array) ( $input['quantities'] ?? array() ), $settings, ! $staff );
		if ( $keep_event > 0 && $keep_event === $event_id ) {
			$people = self::edit_people( $current, $settings, $people );
		}
		$errors = $answers['errors'];
		if ( '' !== $people['error'] ) {
			$errors['quantities'] = $people['error'];
		}

		if ( array() !== $errors ) {
			return self::error(
				'invalid',
				__( 'Please check the highlighted fields.', 'simple-event-booking' ),
				400,
				array(
					'fields'  => $errors,
					'inquiry' => $people['counted'] > $settings['max_per_booking'] ? $settings['inquiry_url'] : '',
				)
			);
		}

		return array(
			'event_id'       => $event_id,
			'event_date'     => $date,
			'start_time'     => $time,
			'quantities'     => $people['quantities'],
			'total_people'   => $people['total'] ?? array_sum( $people['quantities'] ),
			'counted_people' => $people['counted'],
			'answers'        => $answers['values'],
		);
	}

	/**
	 * Validates the number of people.
	 *
	 * At least one person must use a seat (unless no category uses seats). People who do not count toward capacity
	 * (such as small children) are not part of the limit per booking.
	 *
	 * @param array<mixed>         $raw      People keyed by category key.
	 * @param array<string, mixed> $settings Event settings.
	 * @param bool                 $limit    Whether the limit per booking applies.
	 * @return array{quantities: array<string, int>, counted: int, error: string}
	 */
	private static function validate_people( array $raw, array $settings, bool $limit = true ): array {
		$quantities = array();
		$counted    = 0;
		$error      = '';
		$labels     = array();

		foreach ( $settings['categories'] as $category ) {
			$value    = $raw[ $category['key'] ] ?? 0;
			$quantity = '' === $value ? 0 : SEB_Event_Type::parse_int( $value );
			if ( null === $quantity || $quantity < 0 || $quantity > self::MAX_QUANTITY ) {
				$error    = __( 'Enter the number of people as a number.', 'simple-event-booking' );
				$quantity = 0;
			}

			$quantities[ $category['key'] ] = $quantity;
			if ( $category['counts'] ) {
				$counted += $quantity;
				$labels[] = $category['label'];
			}
		}

		$needed = $counted;
		if ( array() === $labels ) {
			$needed = array_sum( $quantities );
			$labels = array_column( $settings['categories'], 'label' );
		}

		$empty = '' === $error && 0 === $needed;
		if ( $empty ) {
			/* translators: %s: categories such as "Adult". */
			$error = sprintf( __( 'Enter at least 1 person for: %s', 'simple-event-booking' ), implode( ', ', $labels ) );
		} elseif ( $limit && $counted > $settings['max_per_booking'] ) {
			/* translators: %d: number of people. */
			$error = sprintf( __( 'Up to %d people can be booked here. Please contact us for larger groups.', 'simple-event-booking' ), $settings['max_per_booking'] );
		}

		return array(
			'quantities' => $quantities,
			'counted'    => $counted,
			'error'      => $error,
			'empty'      => $empty,
		);
	}

	/**
	 * People of a booking changed by staff without changing its event.
	 *
	 * - If the number of people of each category of the event is the same as saved, the saved people
	 *   are kept as they are: also categories the event no longer has, the total and the number of
	 *   people who use seats (even if a category was changed to use seats or not since).
	 * - If the number changes and the booking has people in categories the event no longer has, they
	 *   are kept, and so are the seats they used: the saved number of people who use seats, minus the
	 *   people of the current categories that use seats. If that cannot be right (fewer than 0, or
	 *   more than those people), the number of people cannot be changed.
	 *
	 * @param array<string, mixed> $current  Booking from get().
	 * @param array<string, mixed> $settings Event settings.
	 * @param array<string, mixed> $people   Result of validate_people().
	 * @return array{quantities: array<string, int>, counted: int, total?: int, error: string, empty?: bool}
	 */
	private static function edit_people( array $current, array $settings, array $people ): array {
		$saved   = array_map( 'intval', (array) $current['quantities'] );
		$keys    = array_column( $settings['categories'], 'key' );
		$removed = array_filter( array_diff_key( $saved, array_flip( $keys ) ) );

		$same = '' === $people['error'] || $people['empty'];
		foreach ( $keys as $key ) {
			$same = $same && ( $saved[ $key ] ?? 0 ) === $people['quantities'][ $key ];
		}
		if ( $same ) {
			return array(
				'quantities' => $saved,
				'counted'    => (int) $current['counted_people'],
				'total'      => (int) $current['total_people'],
				'error'      => '',
			);
		}
		if ( array() === $removed || ( '' !== $people['error'] && ! $people['empty'] ) ) {
			return $people;
		}

		$counted_now = 0;
		foreach ( $settings['categories'] as $category ) {
			$counted_now += $category['counts'] ? ( $saved[ $category['key'] ] ?? 0 ) : 0;
		}
		$removed_counted = (int) $current['counted_people'] - $counted_now;
		if ( $removed_counted < 0 || $removed_counted > array_sum( $removed ) ) {
			$people['error'] = sprintf(
				/* translators: %s: keys of the categories such as "senior: 2". */
				__( 'The number of people cannot be changed: this booking has people in categories the event no longer has (%s), and how many of them use seats is not known. Other details can be changed.', 'simple-event-booking' ),
				self::format_quantities( $removed )
			);

			return $people;
		}

		$counted = $people['counted'] + $removed_counted;
		if ( $people['empty'] && 0 === $counted && array() !== wp_list_filter( $settings['categories'], array( 'counts' => true ) ) ) {
			return $people;
		}

		return array(
			'quantities' => $people['quantities'] + $removed,
			'counted'    => $counted,
			'total'      => array_sum( $people['quantities'] ) + array_sum( $removed ),
			'error'      => '',
		);
	}

	/**
	 * People in categories that are not those of the event, such as "senior: 2".
	 *
	 * @param array<string, int> $quantities People keyed by category key.
	 * @return string
	 */
	private static function format_quantities( array $quantities ): string {
		$text = array();
		foreach ( $quantities as $key => $quantity ) {
			/* translators: 1: category such as "Adult", 2: number of people. */
			$text[] = sprintf( __( '%1$s: %2$d', 'simple-event-booking' ), (string) $key, (int) $quantity );
		}

		return implode( ' / ', $text );
	}

	/**
	 * People saved in categories the event no longer has, keyed by category key.
	 *
	 * @param array<string, mixed> $booking Booking from get().
	 * @return array<string, int>
	 */
	public static function removed_people( array $booking ): array {
		$keys = array_column( SEB_Event_Type::get_settings( (int) $booking['event_id'] )['categories'], 'key' );

		return array_filter( array_diff_key( array_map( 'intval', (array) $booking['quantities'] ), array_flip( $keys ) ) );
	}

	/**
	 * Checks that the session exists, is open and has enough seats.
	 *
	 * @param array<string, mixed>   $booking Validated booking.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @return WP_Error|null Null if it can be booked.
	 */
	private static function check_session( array $booking, ?DateTimeImmutable $now ): ?WP_Error {
		$session = SEB_Schedule::get_session( $booking['event_id'], $booking['event_date'], $booking['start_time'], $now );
		$message = self::status_message( $session['status'] ?? null );
		if ( '' !== $message ) {
			return self::error( 'unavailable', $message, 409 );
		}

		if ( $session['remaining'] < $booking['counted_people'] ) {
			/* translators: %d: number of seats. */
			$message = sprintf( _n( 'Only %d seat is left for this session.', 'Only %d seats are left for this session.', $session['remaining'], 'simple-event-booking' ), $session['remaining'] );

			return self::error( 'not_enough_seats', $message, 409 );
		}

		return null;
	}

	/**
	 * Inserts the booking. The session must be locked.
	 *
	 * @param array<string, mixed>   $booking Validated booking.
	 * @param DateTimeImmutable|null $now     Current time.
	 * @param int                    $user_id Staff member who adds a confirmed booking; 0 for a pending booking
	 *                                        from the booking form.
	 * @param array<string, mixed>   $changes Other values for the row (such as those of an imported booking).
	 * @return array{id: int, number: string}|WP_Error
	 */
	private static function insert( array $booking, ?DateTimeImmutable $now, int $user_id = 0, array $changes = array() ) {
		global $wpdb;

		$now    = $now ?? new DateTimeImmutable( 'now', wp_timezone() );
		$number = $now->format( 'ymd' ) . '-';
		for ( $i = 0; $i < 5; $i++ ) {
			$number .= self::NUMBER_CHARACTERS[ random_int( 0, strlen( self::NUMBER_CHARACTERS ) - 1 ) ];
		}

		$row = array(
			'booking_number' => $number,
			'event_id'       => $booking['event_id'],
			'event_date'     => $booking['event_date'],
			'start_time'     => $booking['start_time'] . ':00',
			'quantities'     => wp_json_encode( $booking['quantities'] ),
			'total_people'   => $booking['total_people'],
			'counted_people' => $booking['counted_people'],
			'status'         => 'pending',
			'token'          => bin2hex( random_bytes( 16 ) ),
			'created_at'     => $now->format( 'Y-m-d H:i:s' ),
		);
		if ( $user_id > 0 ) {
			$row['status'] = 'approved';
			foreach ( array( 'approved', 'updated', 'created' ) as $what ) {
				$row[ $what . '_by' ] = $user_id;
			}
			$row['approved_at'] = $row['created_at'];
			$row['updated_at']  = $row['created_at'];
		}
		foreach ( self::COLUMNS as $column ) {
			$row[ $column ] = $booking['answers'][ $column ] ?? '';
		}

		$extra = array();
		foreach ( SEB_Form_Fields::get_visible_fields() as $key => $field ) {
			// Fields that were not asked (the consent checkbox when staff add a booking) are left out.
			if ( ! in_array( $key, self::COLUMNS, true ) && array_key_exists( $key, $booking['answers'] ) ) {
				// Keep the label, so the answer stays readable after the form is changed.
				// Keep the type too, so a checkbox answer stays "Yes" or "No" after the field is changed.
				$extra[] = array(
					'key'   => $key,
					'label' => $field['label'],
					'type'  => $field['type'],
					'value' => $booking['answers'][ $key ],
				);
			}
		}
		$row['extra_fields'] = wp_json_encode( $extra, JSON_UNESCAPED_UNICODE );
		$row                 = array_merge( $row, $changes );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$inserted = SEB_DB::run_private( static fn() => $wpdb->insert( SEB_Install::table_name( 'bookings' ), $row ), 'booking_insert' );
		if ( ! $inserted ) {
			return self::error( 'not_saved', __( 'Your booking could not be saved. Please try again.', 'simple-event-booking' ), 500 );
		}

		return array(
			'id'     => (int) $wpdb->insert_id,
			'number' => $number,
		);
	}

	/**
	 * An error for the REST API.
	 *
	 * @param string               $code    Code without prefix.
	 * @param string               $message Message for the customer.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    More data.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status, array $data = array() ): WP_Error {
		return new WP_Error( 'seb_' . $code, $message, array( 'status' => $status ) + $data );
	}
}
