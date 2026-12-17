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
 * - `rest` (bool): whether answers that go nowhere are added to the remarks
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
	 * Key of a service of a form, safe for form fields.
	 *
	 * @param int    $form    Form ID.
	 * @param string $service Service name.
	 * @return string
	 */
	public static function service_key( int $form, string $service ): string {
		return 's' . substr( md5( $form . '|' . $service ), 0, 16 );
	}

	/**
	 * Services in the submissions with the number of appointments.
	 *
	 * @param array<int, array<string, mixed>> $orders Orders from SEB_AHB_Source::read().
	 * @return array<string, array{form: int, service: string, count: int}> Keyed by service_key().
	 */
	public static function services( array $orders ): array {
		$services = array();
		foreach ( $orders as $order ) {
			foreach ( $order['apps'] as $app ) {
				$key = self::service_key( $order['form'], $app['service'] );
				if ( ! isset( $services[ $key ] ) ) {
					$services[ $key ] = array(
						'form'    => $order['form'],
						'service' => $app['service'],
						'count'   => 0,
					);
				}
				++$services[ $key ]['count'];
			}
		}

		return $services;
	}

	/**
	 * What would be imported. Saves nothing.
	 *
	 * @param array<int, array<string, mixed>> $orders  Orders from SEB_AHB_Source::read().
	 * @param array<string, mixed>             $mapping Mapping (see class description).
	 * @param array<int, array<string, mixed>> $forms   Forms from SEB_AHB_Source::forms().
	 * @param DateTimeImmutable|null           $now     Current time (for tests).
	 * @return array<int, array<string, mixed>> Entries: `order`, `key`, `input` (for SEB_Booking), `status`,
	 *         `received`, `moved` (labels of answers moved to the remarks), `people` (text), `result`
	 *         (ready, warning, error, done) and `message`.
	 */
	public static function plan( array $orders, array $mapping, array $forms, ?DateTimeImmutable $now = null ): array {
		$entries  = array();
		$imported = self::imported_keys();
		$reserved = array();

		foreach ( $orders as $order ) {
			foreach ( self::group( $order, $mapping ) as $entry ) {
				$entry = self::add_answers( $entry, $order, $mapping, $forms[ $order['form'] ]['fields'] ?? array() );
				if ( isset( $imported[ $entry['key'] ] ) ) {
					$entry['result']  = 'done';
					$entry['message'] = '';
					$entry['moved']   = array();
					$entries[]        = $entry;
					continue;
				}
				if ( '' === $entry['message'] ) {
					$slot    = implode( '|', array( $entry['input']['event'], $entry['input']['date'], $entry['input']['time'] ) );
					$checked = SEB_Booking::check_imported( $entry['input'], $reserved[ $slot ] ?? 0, $now );
					if ( is_wp_error( $checked ) ) {
						$entry['message'] = self::error_text( $checked );
					} else {
						$entry['result']  = '' === $checked['warning'] ? 'ready' : 'warning';
						$entry['message'] = $checked['warning'];
						if ( 'ready' === $entry['result'] ) {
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
	 * Saves the entries that are ready.
	 *
	 * @param array<int, array<string, mixed>> $entries  Entries from plan().
	 * @param int                              $user_id  Administrator who imports.
	 * @param bool                             $warnings Whether entries with a warning are saved too.
	 * @param DateTimeImmutable|null           $now      Current time (for tests).
	 * @return array{saved: int, failed: int} Entries that were left because of the limit are in neither.
	 */
	public static function run( array $entries, int $user_id, bool $warnings, ?DateTimeImmutable $now = null ): array {
		$counts = array(
			'saved'  => 0,
			'failed' => 0,
		);
		foreach ( $entries as $entry ) {
			if ( 'ready' !== $entry['result'] && ! ( $warnings && 'warning' === $entry['result'] ) ) {
				continue;
			}
			if ( array_sum( $counts ) >= self::LIMIT ) {
				break;
			}
			$saved = SEB_Booking::create_imported( $entry['input'], $user_id, $entry['key'], $entry['status'], $entry['received'], $warnings, $now );
			++$counts[ is_wp_error( $saved ) ? 'failed' : 'saved' ];
		}

		return $counts;
	}

	/**
	 * Appointments of one submission as bookings: one for each event, date and time.
	 *
	 * @param array<string, mixed> $order   Order.
	 * @param array<string, mixed> $mapping Mapping.
	 * @return array<int, array<string, mixed>> Entries with an error, or with an empty message.
	 */
	private static function group( array $order, array $mapping ): array {
		$groups = array();
		foreach ( $order['apps'] as $app ) {
			$service = $mapping['services'][ self::service_key( $order['form'], $app['service'] ) ] ?? array();
			$event   = (int) ( $service['event'] ?? 0 );
			if ( 0 === $event ) {
				continue;
			}

			$key = sprintf( 'ahb:%d:%s:%s:%d', $order['id'], $app['date'], $app['time'] ?? '?', $event );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'order'    => $order['id'],
					'key'      => $key,
					'input'    => array(
						'event'      => $event,
						'date'       => $app['date'],
						'time'       => (string) $app['time'],
						'quantities' => array(),
						'fields'     => array(),
					),
					'status'   => 'approved',
					'received' => $order['received'],
					'moved'    => array(),
					'people'   => '',
					'result'   => 'error',
					'message'  => null === $app['time'] ? __( 'The start time could not be read.', 'simple-event-booking' ) : '',
					'sources'  => array(),
				);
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
	 * remarks, so it is not lost. Only the name must be right.
	 *
	 * @param array<string, mixed>  $entry   Entry.
	 * @param array<string, mixed>  $order   Order.
	 * @param array<string, mixed>  $mapping Mapping.
	 * @param array<string, string> $labels  Labels of the fields of the old form, keyed by field name.
	 * @return array<string, mixed>
	 */
	private static function add_answers( array $entry, array $order, array $mapping, array $labels ): array {
		$fields  = SEB_Form_Fields::get_staff_fields();
		$sources = (array) ( $mapping['forms'][ $order['form'] ] ?? array() );
		$answers = array();
		$used    = array();
		foreach ( $fields as $key => $field ) {
			$source = (string) ( $sources[ $key ] ?? '' );
			if ( '' !== $source ) {
				$answers[ $key ] = self::EMAIL === $source ? $order['email'] : ( $order['answers'][ $source ] ?? '' );
				$used[ $source ] = true;
			}
		}

		if ( isset( $fields['note'] ) ) {
			$notes = array_filter( array( $answers['note'] ?? '' ), 'strlen' );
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
					$notes[] = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $labels[ $name ] ?? $name, $answer );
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
