<?php
/**
 * Imports bookings from another booking system.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns the submissions of SEB_AHB_Source into bookings.
 *
 * What goes where is chosen by the administrator (the mapping):
 * - `services`: keyed by service_key(): `event` (int, 0 = do not import) and `people` (source keyed by
 *   category key: '' = nobody, 'quantity', or 'field:' and a field name)
 * - `forms`: keyed by form ID: field name (or EMAIL) keyed by the key of a booking form field
 * - `checks`: what the old answers mean for a checkbox: 'yes', 'no' or '' (undecided), keyed by form ID,
 *   field key and value_key()
 * - `rest` (bool): whether answers that go nowhere are added to the remarks
 * - `add` (bool): whether a session is added on the day of a booking whose date and time have none
 */
final class SEB_Importer {

	/**
	 * Most bookings saved in one run.
	 */
	const LIMIT = 200;

	/**
	 * Source of an answer: the address the submission was confirmed to.
	 */
	const EMAIL = '@email';

	/**
	 * Most different answers an old field may have to be used for a checkbox.
	 */
	const MAX_VALUES = 20;

	/**
	 * Key of a service of a form, safe for form fields.
	 *
	 * The ID of a service stays the same when it is renamed. Its position does not when services are
	 * sorted, so for old appointments without an ID the name counts too.
	 *
	 * @param int                   $form Form ID.
	 * @param array<string, string> $app  Appointment with `service`, `field`, `sid` and `index`.
	 * @return string
	 */
	public static function service_key( int $form, array $app ): string {
		$id = array( $form, $app['field'], $app['sid'], $app['index'], $app['service'] );
		if ( '' !== $app['field'] && '' !== $app['sid'] ) {
			$id = array( $form, $app['field'], $app['sid'] );
		}

		return 's' . substr( md5( (string) wp_json_encode( $id ) ), 0, 16 );
	}

	/**
	 * Services in the submissions with the number of appointments.
	 *
	 * @param array<int, array<string, mixed>> $orders Orders from SEB_AHB_Source::read().
	 * @param array<int, array<string, mixed>> $forms  Forms from SEB_AHB_Source::forms().
	 * @return array<string, array<string, mixed>> Keyed by service_key(): `form` (int), `service` (latest name),
	 *         `names` (older names), `label` (name that differs from the others of the form), `count` (int) and
	 *         `unclear` (bool: it could be one of several services with this name).
	 */
	public static function services( array $orders, array $forms ): array {
		$services = array();
		foreach ( $orders as $order ) {
			foreach ( $order['apps'] as $app ) {
				$key = self::service_key( $order['form'], $app );
				if ( ! isset( $services[ $key ] ) ) {
					$services[ $key ] = array(
						'form'  => $order['form'],
						'names' => array(),
						'count' => 0,
					);
				}
				++$services[ $key ]['count'];
				$services[ $key ]['app']                      = $app;
				$services[ $key ]['names'][ $app['service'] ] = true;
			}
		}

		// The services behind each name: those of the form as it is now, and those in the submissions.
		$known = array();
		foreach ( $forms as $form => $details ) {
			foreach ( $details['services'] as $app ) {
				$known[ $form ][ $app['service'] ][ self::identity( $app, $details['services'] ) ] = true;
			}
		}
		$same = array();
		foreach ( $services as $service ) {
			$name     = $service['app']['service'];
			$identity = self::identity( $service['app'], $forms[ $service['form'] ]['services'] ?? array() );
			if ( '' !== $identity ) {
				$known[ $service['form'] ][ $name ][ $identity ] = true;
			}
			$same[ $service['form'] ][ $name ] = ( $same[ $service['form'] ][ $name ] ?? 0 ) + 1;
		}

		foreach ( $services as $key => $service ) {
			$app        = $service['app'];
			$candidates = array_filter(
				array_keys( $known[ $service['form'] ][ $app['service'] ] ?? array() ),
				static fn( $identity ) => '' === $app['field'] || str_starts_with( (string) $identity, $app['field'] . '|' )
			);
			unset( $service['names'][ $app['service'] ], $service['app'] );

			$services[ $key ] = array_merge(
				$service,
				array(
					'service' => $app['service'],
					'names'   => array_map( 'strval', array_keys( $service['names'] ) ),
					'label'   => $same[ $service['form'] ][ $app['service'] ] > 1 ? self::service_label( $app, $forms[ $service['form'] ]['calendars'] ?? array() ) : $app['service'],
					'unclear' => '' === self::identity( $app, array() ) && count( $candidates ) > 1,
				)
			);
		}

		return $services;
	}

	/**
	 * Tells services with the same name apart.
	 *
	 * @param array<string, string>             $app      Appointment.
	 * @param array<int, array<string, string>> $services Services of the form as it is now.
	 * @return string Empty if only the name is known.
	 */
	private static function identity( array $app, array $services ): string {
		if ( '' === $app['field'] || ( '' === $app['sid'] && '' === $app['index'] ) ) {
			return '';
		}
		if ( '' === $app['sid'] ) {
			foreach ( $services as $service ) {
				if ( '' !== $service['sid'] && array( $service['field'], $service['index'], $service['service'] ) === array( $app['field'], $app['index'], $app['service'] ) ) {
					return $service['field'] . '|' . $service['sid'];
				}
			}
		}

		return $app['field'] . '|' . ( '' !== $app['sid'] ? $app['sid'] : '#' . $app['index'] );
	}

	/**
	 * Name of a service with what tells it apart from others with the same name.
	 *
	 * @param array<string, string> $app       Appointment.
	 * @param array<string, string> $calendars Names of the calendars, keyed by field name.
	 * @return string
	 */
	private static function service_label( array $app, array $calendars ): string {
		$details = array();
		if ( '' !== $app['field'] ) {
			$name = $calendars[ $app['field'] ] ?? '';
			/* translators: %s: name of a calendar on the form. */
			$details[] = sprintf( __( 'calendar: %s', 'simple-event-booking' ), trim( $name . ' ' . $app['field'] ) );
		}
		if ( '' !== $app['sid'] ) {
			/* translators: %s: ID. */
			$details[] = sprintf( __( 'service ID: %s', 'simple-event-booking' ), $app['sid'] );
		} elseif ( '' !== $app['index'] ) {
			/* translators: %d: position in the list of services. */
			$details[] = sprintf( __( 'position %d, no service ID', 'simple-event-booking' ), (int) $app['index'] + 1 );
		} else {
			$details[] = __( 'no service ID', 'simple-event-booking' );
		}

		/* translators: 1: name of a service, 2: details. */
		return sprintf( __( '%1$s (%2$s)', 'simple-event-booking' ), $app['service'], implode( ', ', $details ) );
	}

	/**
	 * Key of an answer, so the answer itself is not put into a form field.
	 *
	 * @param string $source Field name (or EMAIL).
	 * @param string $answer Answer.
	 * @return string
	 */
	public static function value_key( string $source, string $answer ): string {
		return 'v' . wp_hash( $source . '|' . $answer );
	}

	/**
	 * The different answers that go to checkboxes.
	 *
	 * @param array<int, array<string, mixed>> $orders  Orders.
	 * @param array<string, mixed>             $mapping Mapping; `services` and `forms` are used.
	 * @return array<int, array<string, array<string, string>|null>> Answers keyed by form ID, field key and
	 *         value_key(); null instead of the answers if there are more than MAX_VALUES.
	 */
	public static function check_values( array $orders, array $mapping ): array {
		$checkboxes = array_filter( SEB_Form_Fields::get_staff_fields(), static fn( $field ) => 'checkbox' === $field['type'] );
		$values     = array();
		foreach ( $orders as $order ) {
			$events = array_map( static fn( $app ) => $mapping['services'][ self::service_key( $order['form'], $app ) ]['event'] ?? 0, $order['apps'] );
			if ( array() === array_filter( $events ) ) {
				continue;
			}
			foreach ( array_keys( $checkboxes ) as $key ) {
				$source = (string) ( $mapping['forms'][ $order['form'] ][ $key ] ?? '' );
				if ( '' === $source || ( isset( $values[ $order['form'] ] ) && array_key_exists( $key, $values[ $order['form'] ] ) && null === $values[ $order['form'] ][ $key ] ) ) {
					continue;
				}
				$answer = self::answer( $order, $source );

				$values[ $order['form'] ][ $key ][ self::value_key( $source, $answer ) ] = $answer;
				if ( count( $values[ $order['form'] ][ $key ] ) > self::MAX_VALUES ) {
					$values[ $order['form'] ][ $key ] = null;
				}
			}
		}

		return $values;
	}

	/**
	 * Answer of a submission.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param string               $source Field name or EMAIL.
	 * @return string
	 */
	private static function answer( array $order, string $source ): string {
		return self::EMAIL === $source ? $order['email'] : ( $order['answers'][ $source ] ?? '' );
	}

	/**
	 * What would be imported. Saves nothing.
	 *
	 * @param array<int, array<string, mixed>> $orders   Orders from SEB_AHB_Source::read().
	 * @param array<string, mixed>             $mapping  Mapping (see class description).
	 * @param array<int, array<string, mixed>> $forms    Forms from SEB_AHB_Source::forms().
	 * @param bool                             $warnings Whether entries with a warning are imported too, so
	 *                                                   their seats are not free for the entries after them.
	 * @param DateTimeImmutable|null           $now      Current time (for tests).
	 * @return array<int, array<string, mixed>> Entries: `order`, `key`, `input` (for SEB_Booking), `status`,
	 *         `received`, `moved` (labels of answers moved to the remarks), `undecided` (labels of checkboxes
	 *         whose answer is unknown), `people` (text), `result` (ready, warning, error, done), `message`,
	 *         `warning` (the part of the message that SEB_Booking checks again), `added` (bool: its session is
	 *         added, with `capacity`) and `missing` (bool: it has no session, and none is added).
	 */
	public static function plan( array $orders, array $mapping, array $forms, bool $warnings = false, ?DateTimeImmutable $now = null ): array {
		$services = self::services( $orders, $forms );
		$entries  = array();
		$imported = self::imported_keys();
		$reserved = array();
		$add      = ! empty( $mapping['add'] );

		foreach ( $orders as $order ) {
			foreach ( self::group( $order, $mapping, $services ) as $entry ) {
				$entry = self::add_answers( $entry, $order, $mapping );
				if ( isset( $imported[ $entry['key'] ] ) ) {
					$entry['result']    = 'done';
					$entry['message']   = '';
					$entry['moved']     = array();
					$entry['undecided'] = array();
					$entries[]          = $entry;
					continue;
				}
				if ( '' === $entry['message'] ) {
					$slot    = implode( '|', array( $entry['input']['event'], $entry['input']['date'], $entry['input']['time'] ) );
					$checked = SEB_Booking::check_imported( $entry['input'], $reserved[ $slot ] ?? 0, $now, $add );
					if ( is_wp_error( $checked ) ) {
						$entry['message'] = self::error_text( $checked );
						$entry['missing'] = 'seb_unavailable' === $checked->get_error_code();
						if ( $entry['missing'] && ! $add ) {
							/* translators: %s: why the booking cannot be imported. */
							$entry['message'] = sprintf( __( '%s To import it, choose "Add a session on that day only" above.', 'simple-event-booking' ), $entry['message'] );
						}
					} else {
						$entry['added']    = $checked['added'];
						$entry['capacity'] = $checked['capacity'];
						$entry['warning']  = $checked['warning'];
						$entry['message']  = trim( $checked['warning'] . ' ' . implode( ' ', $entry['doubts'] ) );
						$entry['result']   = '' === $entry['message'] ? 'ready' : 'warning';
						if ( 'ready' === $entry['result'] || $warnings ) {
							$reserved[ $slot ] = ( $reserved[ $slot ] ?? 0 ) + $checked['counted'];
						}
					}
				}
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * The entries of the next run, in the order they are saved.
	 *
	 * @param array<int, array<string, mixed>> $entries  Entries from plan().
	 * @param bool                             $warnings The same as for plan().
	 * @return array<int, array<string, mixed>> At most LIMIT entries.
	 */
	public static function batch( array $entries, bool $warnings ): array {
		$results = $warnings ? array( 'ready', 'warning' ) : array( 'ready' );

		return array_slice( array_values( array_filter( $entries, static fn( $entry ) => in_array( $entry['result'], $results, true ) ) ), 0, self::LIMIT );
	}

	/**
	 * Text that changes when anything in a batch changes. The entries cannot be read from it.
	 *
	 * @param array<int, array<string, mixed>> $batch Entries from batch().
	 * @return string
	 */
	public static function digest( array $batch ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed. Unlike JSON, it never fails because of broken characters.
		return hash_hmac( 'sha256', serialize( $batch ), wp_salt( 'nonce' ) );
	}

	/**
	 * Saves a batch.
	 *
	 * @param array<int, array<string, mixed>> $batch   Entries from batch() that the administrator has seen.
	 * @param int                              $user_id Administrator who imports.
	 * @param DateTimeImmutable|null           $now     Current time (for tests).
	 * @return array{saved: int, failed: array<int, array{order: int, message: string}>}
	 */
	public static function run( array $batch, int $user_id, ?DateTimeImmutable $now = null ): array {
		$result = array(
			'saved'  => 0,
			'failed' => array(),
		);
		foreach ( $batch as $entry ) {
			$saved = SEB_Booking::create_imported( $entry['input'], $user_id, $entry['key'], $entry['status'], $entry['received'], $entry['warning'], $now, ! empty( $entry['added'] ) );
			if ( is_wp_error( $saved ) ) {
				$result['failed'][] = array(
					'order'   => $entry['order'],
					'message' => 'seb_not_saved' === $saved->get_error_code() ? __( 'Error while writing to the database. Nothing of this booking was saved, so it can be imported again.', 'simple-event-booking' ) : self::error_text( $saved ),
				);
			} else {
				++$result['saved'];
			}
		}

		return $result;
	}

	/**
	 * Appointments of one submission as bookings: one for each event, date and time.
	 *
	 * @param array<string, mixed>                $order    Order.
	 * @param array<string, mixed>                $mapping  Mapping.
	 * @param array<string, array<string, mixed>> $services Services from services().
	 * @return array<int, array<string, mixed>> Entries with an error, or with an empty message.
	 */
	private static function group( array $order, array $mapping, array $services ): array {
		$groups = array();
		foreach ( $order['apps'] as $app ) {
			$service_key = self::service_key( $order['form'], $app );
			$service     = $mapping['services'][ $service_key ] ?? array();
			$event       = (int) ( $service['event'] ?? 0 );
			if ( 0 === $event ) {
				continue;
			}

			$key = sprintf( 'ahb:%d:%s:%s:%d', $order['id'], $app['date'], $app['time'] ?? '?', $event );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'order'     => $order['id'],
					'key'       => $key,
					'input'     => array(
						'event'      => $event,
						'date'       => $app['date'],
						'time'       => (string) $app['time'],
						'quantities' => array(),
						'fields'     => array(),
						'unanswered' => array(),
					),
					'status'    => 'approved',
					'received'  => $order['received'],
					'moved'     => array(),
					'undecided' => array(),
					'people'    => '',
					'result'    => 'error',
					'message'   => null === $app['time'] ? __( 'The start time could not be read.', 'simple-event-booking' ) : '',
					'warning'   => '',
					'added'     => false,
					'capacity'  => 0,
					'missing'   => false,
					'doubts'    => array(),
					'sources'   => array(),
				);
			}
			if ( ! empty( $services[ $service_key ]['unclear'] ) ) {
				/* translators: %s: name of a service. */
				$groups[ $key ]['doubts']['service'] = sprintf( __( 'Several services are called "%s", and the submission does not tell which one it is. Check the event.', 'simple-event-booking' ), $app['service'] );
			}
			if ( 'pending' === $app['status'] ) {
				$groups[ $key ]['status'] = 'pending';
			}
			foreach ( (array) ( $service['people'] ?? array() ) as $category => $source ) {
				if ( 'quantity' === $source ) {
					$groups[ $key ]['input']['quantities'][ $category ] = ( $groups[ $key ]['input']['quantities'][ $category ] ?? 0 ) + $app['quantity'];
				} elseif ( '' !== $source ) {
					// An answer belongs to the whole submission, so it is counted once.
					$groups[ $key ]['sources'][ $category ][ substr( $source, strlen( 'field:' ) ) ] = true;
				}
			}
		}

		return array_map( static fn( $entry ) => self::add_people( $entry, $order['answers'] ), array_values( $groups ) );
	}

	/**
	 * Adds the people read from answers.
	 *
	 * @param array<string, mixed>  $entry   Entry.
	 * @param array<string, string> $answers Answers of the submission.
	 * @return array<string, mixed>
	 */
	private static function add_people( array $entry, array $answers ): array {
		foreach ( $entry['sources'] as $category => $names ) {
			foreach ( array_keys( $names ) as $name ) {
				$number = self::read_number( $answers[ $name ] ?? '' );
				if ( null === $number ) {
					/* translators: %s: answer such as "two adults". */
					$entry['message'] = '' !== $entry['message'] ? $entry['message'] : sprintf( __( 'The number of people could not be read from "%s".', 'simple-event-booking' ), $answers[ $name ] );
					continue;
				}
				$entry['input']['quantities'][ $category ] = ( $entry['input']['quantities'][ $category ] ?? 0 ) + $number;
			}
		}

		$people = array();
		foreach ( SEB_Event_Type::get_settings( $entry['input']['event'] )['categories'] as $category ) {
			$quantity = $entry['input']['quantities'][ $category['key'] ] ?? 0;
			if ( $quantity > 0 ) {
				/* translators: 1: category such as "Adult", 2: number of people. */
				$people[] = sprintf( __( '%1$s: %2$d', 'simple-event-booking' ), $category['label'], $quantity );
			}
		}
		$entry['people'] = implode( ' / ', $people );

		return $entry;
	}

	/**
	 * Number of people in an answer such as "2" or "2 people".
	 *
	 * @param string $text Answer.
	 * @return int|null Null if it has text without exactly one number: guessing could give wrong seats.
	 */
	public static function read_number( string $text ): ?int {
		$text = function_exists( 'mb_convert_kana' ) ? mb_convert_kana( $text, 'as', 'UTF-8' ) : $text;
		if ( '' === trim( $text ) ) {
			return 0;
		}
		// "-1" and "1.5" are not numbers of people either.
		if ( 1 !== preg_match_all( '/\d+/', $text, $numbers ) || preg_match( '/-\s*\d|\d\s*[.,]/', $text ) || strlen( $numbers[0][0] ) > 4 ) {
			return null;
		}

		return (int) $numbers[0][0];
	}

	/**
	 * Adds the answers for the booking form fields.
	 *
	 * An answer the field does not accept (such as a telephone number with a name) is moved to the
	 * remarks, so it is not lost. Only the name must be right. What an answer means for a checkbox is
	 * never guessed: the administrator decides, and until then it goes to the remarks too.
	 *
	 * @param array<string, mixed> $entry   Entry.
	 * @param array<string, mixed> $order   Order.
	 * @param array<string, mixed> $mapping Mapping.
	 * @return array<string, mixed>
	 */
	private static function add_answers( array $entry, array $order, array $mapping ): array {
		$fields  = SEB_Form_Fields::get_staff_fields();
		$sources = (array) ( $mapping['forms'][ $order['form'] ] ?? array() );
		$answers = array();
		$used    = array();
		$open    = array();
		foreach ( $fields as $key => $field ) {
			$source = (string) ( $sources[ $key ] ?? '' );
			$answer = '' !== $source ? self::answer( $order, $source ) : '';
			if ( '' !== $source ) {
				$used[ $source ] = true;
			}
			if ( 'checkbox' !== $field['type'] ) {
				$answers[ $key ] = $answer;
				continue;
			}

			$meaning         = '' !== $source ? (string) ( $mapping['checks'][ $order['form'] ][ $key ][ self::value_key( $source, $answer ) ] ?? '' ) : '';
			$answers[ $key ] = 'yes' === $meaning ? '1' : '';
			if ( ! in_array( $meaning, array( 'yes', 'no' ), true ) ) {
				$entry['input']['unanswered'][] = $key;
				if ( '' !== $answer ) {
					/* translators: 1: name of a form field, 2: answer. */
					$open[]               = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $field['label'], $answer );
					$entry['undecided'][] = $field['label'];
				}
			}
		}
		if ( array() !== $open && ! isset( $fields['note'] ) ) {
			/* translators: %s: names of form fields. */
			$entry['doubts']['answers'] = sprintf( __( 'These answers will be lost, because it is not decided whether they mean "Yes" or "No" and the remarks field is hidden: %s', 'simple-event-booking' ), implode( ', ', $entry['undecided'] ) );
		}

		if ( isset( $fields['note'] ) ) {
			$notes = array_merge( array_filter( array( $answers['note'] ?? '' ), 'strlen' ), $open );
			foreach ( SEB_Form_Fields::validate( $answers, $fields )['errors'] as $key => $error ) {
				if ( in_array( $key, array( 'name', 'note' ), true ) ) {
					continue;
				}
				/* translators: 1: name of a form field, 2: answer. */
				$notes[]          = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $fields[ $key ]['label'], $answers[ $key ] );
				$entry['moved'][] = $fields[ $key ]['label'];
				$answers[ $key ]  = '';
			}
			if ( ! empty( $mapping['rest'] ) ) {
				foreach ( $order['answers'] as $name => $answer ) {
					$people = false;
					foreach ( $entry['sources'] as $names ) {
						$people = $people || isset( $names[ $name ] );
					}
					if ( '' === $answer || $people || isset( $used[ $name ] ) || ( isset( $used[ self::EMAIL ] ) && $answer === $order['email'] ) ) {
						continue;
					}
					/* translators: 1: name of a form field, 2: answer. */
					$notes[] = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $order['labels'][ $name ] ?? $name, $answer );
				}
			}
			$answers['note'] = implode( "\n", $notes );
		}
		$entry['input']['fields'] = $answers;

		return $entry;
	}

	/**
	 * Why an entry cannot be saved, with the names of the fields.
	 *
	 * @param WP_Error $error Error from SEB_Booking.
	 * @return string
	 */
	private static function error_text( WP_Error $error ): string {
		$data   = $error->get_error_data();
		$errors = is_array( $data ) ? (array) ( $data['fields'] ?? array() ) : array();
		if ( array() === $errors ) {
			return $error->get_error_message();
		}

		$fields = SEB_Form_Fields::get_fields();
		$texts  = array();
		foreach ( $errors as $key => $message ) {
			$label = 'quantities' === $key ? __( 'People', 'simple-event-booking' ) : ( $fields[ $key ]['label'] ?? '' );
			/* translators: 1: name of a form field, 2: what is wrong. */
			$texts[] = '' === $label ? $message : sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $label, $message );
		}

		return implode( ' ', $texts );
	}

	/**
	 * Keys of the bookings that were imported before.
	 *
	 * @return array<string, int>
	 */
	private static function imported_keys(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$keys = $wpdb->get_col( $wpdb->prepare( 'SELECT source_key FROM %i WHERE source_key LIKE %s', SEB_Install::table_name( 'bookings' ), 'ahb:%' ) );

		return array_flip( $keys );
	}
}
