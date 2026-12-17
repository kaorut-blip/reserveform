<?php
/**
 * Reads the bookings of the plugin "Appointment Hour Booking" on the same site.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only access to the tables of Appointment Hour Booking (AHB).
 *
 * Nothing is changed in those tables and no code of that plugin is used, so this also works after the
 * plugin was deactivated.
 */
final class SEB_AHB_Source {

	/**
	 * Submissions read at a time.
	 */
	const BATCH = 200;

	/**
	 * Address AHB saves when an administrator blocked a time.
	 */
	const BLOCKED = 'BLOCKED@BY.ADMIN';

	/**
	 * AHB status => status of the imported booking. Other statuses are cancelled ones.
	 */
	const STATUSES = array(
		''         => 'approved',
		'Attended' => 'approved',
		'Pending'  => 'pending',
	);

	/**
	 * Text AHB saves instead of "@" in answers.
	 */
	const AT_SIGN = '[+arr1237]';

	/**
	 * Whether the site has submissions of AHB.
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		return self::has_table( 'cpappbk_messages' );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $name Name without the prefix.
	 * @return bool
	 */
	private static function has_table( string $name ): bool {
		global $wpdb;

		$table = $wpdb->prefix . $name;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table of another plugin.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Submissions with at least one appointment that can be imported.
	 *
	 * @param string $today First date to read, Y-m-d.
	 * @return array{orders: array<int, array<string, mixed>>, skipped: array<string, int>} Orders have
	 *         `id`, `form` (int), `received` (Y-m-d H:i:s), `email`, `answers` (text keyed by field name),
	 *         `labels` (of the answers, keyed by field name; a field that was deleted from the form has its
	 *         name at the time, or its field name if that is unknown) and `apps` (each with `service`,
	 *         `field` (the calendar), `sid` and `index` (ID and position of the service; text, empty if not
	 *         saved), `date`, `time` (H:i, or null if unreadable), `quantity` and `status` (pending or
	 *         approved)). `skipped` counts appointments from today on that were
	 *         left out (cancelled, blocked), and submissions that cannot be read (unreadable) or have no
	 *         personal data any more (anonymized).
	 */
	public static function read( string $today ): array {
		global $wpdb;

		$result = array(
			'orders'  => array(),
			'skipped' => array_fill_keys( array( 'cancelled', 'blocked', 'anonymized', 'unreadable' ), 0 ),
		);
		if ( ! self::exists() ) {
			return $result;
		}

		$forms = self::forms();
		$none  = array_fill_keys( array( 'fields', 'titles', 'calendars' ), array() );
		$last  = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table of another plugin.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, formid, time, notifyto, data, posted_data FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $wpdb->prefix . 'cpappbk_messages', $last, self::BATCH ),
				ARRAY_A
			);
			$more = count( $rows ) === self::BATCH;
			foreach ( $rows as $row ) {
				$last  = (int) $row['id'];
				$order = self::read_row( $row, $today, $forms[ (int) $row['formid'] ] ?? $none, $result['skipped'] );
				if ( null !== $order ) {
					$result['orders'][] = $order;
				}
			}
		} while ( $more );

		return $result;
	}

	/**
	 * Reads one submission.
	 *
	 * @param array<string, string> $row     Table row.
	 * @param string                $today   First date to read.
	 * @param array<string, mixed>  $form    Form from forms().
	 * @param array<string, int>    $skipped Counts, changed here.
	 * @return array<string, mixed>|null Null if there is nothing to import.
	 */
	private static function read_row( array $row, string $today, array $form, array &$skipped ): ?array {
		$data = self::unserialize( (string) $row['posted_data'] );
		if ( null === $data ) {
			++$skipped['unreadable'];
			return null;
		}

		$apps    = array();
		$blocked = self::BLOCKED === $row['notifyto'];
		foreach ( is_array( $data['apps'] ?? null ) ? $data['apps'] : array() as $app ) {
			$app  = is_array( $app ) ? $app : array();
			$date = self::text( $app['date'] ?? '' );
			if ( null === SEB_Schedule::parse_date( $date ) ) {
				++$skipped['unreadable'];
				continue;
			}
			if ( $date < $today ) {
				continue;
			}
			$status = self::STATUSES[ self::text( $app['cancelled'] ?? '' ) ] ?? null;
			if ( $blocked || null === $status ) {
				++$skipped[ $blocked ? 'blocked' : 'cancelled' ];
				continue;
			}

			$apps[] = array(
				'service'  => self::text( $app['service'] ?? '' ),
				'field'    => self::text( $app['field'] ?? '' ),
				'sid'      => self::text( $app['sid'] ?? '' ),
				'index'    => self::text( $app['serviceindex'] ?? '' ),
				'date'     => $date,
				'time'     => SEB_Schedule::normalize_time( explode( '/', self::text( $app['slot'] ?? '' ) )[0] ),
				'quantity' => max( 1, (int) self::text( $app['quant'] ?? '1' ) ),
				'status'   => $status,
			);
		}
		if ( array() === $apps ) {
			return null;
		}
		if ( ! empty( $data['gdpr_anonymized'] ) ) {
			++$skipped['anonymized'];
			return null;
		}

		$answers = self::read_answers( $data, (string) $row['data'], $form );

		return array(
			'id'       => (int) $row['id'],
			'form'     => (int) $row['formid'],
			'received' => (string) $row['time'],
			'email'    => is_email( $row['notifyto'] ) ? (string) $row['notifyto'] : '',
			'answers'  => $answers['values'],
			'labels'   => $answers['labels'],
			'apps'     => $apps,
		);
	}

	/**
	 * Reads the answers of a submission, also those of fields that were deleted from the form later.
	 *
	 * @param array<mixed>         $data Saved data.
	 * @param string               $text The submission as text ("Name: answer" and an empty line for each field).
	 * @param array<string, mixed> $form Form from forms().
	 * @return array{values: array<string, string>, labels: array<string, string>} Keyed by field name.
	 */
	private static function read_answers( array $data, string $text, array $form ): array {
		// AHB saves the text of the appointments as the answer of every calendar.
		$calendars = $form['calendars'];
		foreach ( (array) ( $data['apps'] ?? array() ) as $app ) {
			$calendars[ self::text( is_array( $app ) ? ( $app['field'] ?? '' ) : '' ) ] = '';
		}
		$times = array_filter( array_map( array( __CLASS__, 'text' ), array_intersect_key( $data, $calendars ) ), 'strlen' );

		$values = array();
		$labels = array();
		foreach ( $data as $name => $value ) {
			$name   = (string) $name;
			$answer = self::text( $value );
			if ( isset( $form['fields'][ $name ] ) ) {
				$values[ $name ] = $answer;
				$labels[ $name ] = $form['fields'][ $name ];
				continue;
			}
			// Other values (such as the price and the page of the form) are not answers.
			if ( ! preg_match( '/^(fieldname\d+|email)$/', $name ) || isset( $calendars[ $name ] ) || in_array( $answer, $times, true ) ) {
				continue;
			}
			$values[ $name ] = $answer;
			$label           = self::deleted_label( $text, $value, $form['titles'] );
			$labels[ $name ] = '' !== $label ? $label : $name;
		}

		return array(
			'values' => $values,
			'labels' => $labels,
		);
	}

	/**
	 * Name of a deleted field, from the submission as text.
	 *
	 * @param string   $text   The submission as text.
	 * @param mixed    $value  Saved answer.
	 * @param string[] $titles Names of the fields the form still has.
	 * @return string Empty if it is unknown, or if several fields have this answer.
	 */
	private static function deleted_label( string $text, $value, array $titles ): string {
		$answer = str_replace( "\r\n", "\n", self::join( $value ) );
		if ( '' === trim( $answer ) || ! preg_match_all( '/(?<=\n)([^\n]+?): ' . preg_quote( $answer, '/' ) . '(?=\n\n)/u', str_replace( "\r\n", "\n", $text ), $matches ) ) {
			return '';
		}

		$labels = array_unique( array_map( array( __CLASS__, 'label' ), $matches[1] ) );
		$labels = count( $labels ) > 1 ? array_diff( $labels, $titles ) : $labels;

		return 1 === count( $labels ) ? (string) reset( $labels ) : '';
	}

	/**
	 * Forms of AHB as they are now.
	 *
	 * @return array<int, array<string, mixed>> Keyed by form ID: `name`, `fields` (labels keyed by field name),
	 *         `titles` (the full names of those fields), `calendars` (names keyed by field name) and
	 *         `services` (each with `field`, `sid`, `index` and `service`, like the appointments of read()).
	 */
	public static function forms(): array {
		global $wpdb;

		if ( ! self::has_table( 'cpappbk_forms' ) ) {
			return array();
		}

		$forms = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table of another plugin.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, form_name, form_structure FROM %i', $wpdb->prefix . 'cpappbk_forms' ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			// AHB saves the structure as JSON with a few characters replaced.
			$json      = str_replace( array( '&qquot;', "\t", "\n", "\r" ), array( '"', ' ', '\n', '' ), (string) $row['form_structure'] );
			$structure = json_decode( $json, true );
			$form      = array(
				'name'      => '' !== self::text( $row['form_name'] ) ? self::text( $row['form_name'] ) : '#' . $row['id'],
				'fields'    => array(),
				'titles'    => array(),
				'calendars' => array(),
				'services'  => array(),
			);
			foreach ( is_array( $structure[0] ?? null ) ? $structure[0] : array() as $field ) {
				$name = self::text( $field['name'] ?? '' );
				if ( '' === $name ) {
					continue;
				}
				$title = self::label( self::text( $field['title'] ?? '' ) );
				$short = self::label( self::text( $field['shortlabel'] ?? '' ) );
				$label = '' !== $short ? $short : $title;
				$label = '' !== $label ? $label : $name;
				if ( 'fapp' !== ( $field['ftype'] ?? '' ) ) {
					$form['fields'][ $name ] = $label;
					$form['titles'][]        = $title;
					continue;
				}
				$form['calendars'][ $name ] = $label;
				foreach ( is_array( $field['services'] ?? null ) ? array_values( $field['services'] ) : array() as $index => $service ) {
					$form['services'][] = array(
						'field'   => $name,
						'sid'     => self::text( $service['idx'] ?? '' ),
						'index'   => (string) $index,
						'service' => self::text( $service['name'] ?? '' ),
					);
				}
			}
			$forms[ (int) $row['id'] ] = $form;
		}

		return $forms;
	}

	/**
	 * Reads a serialized array. Objects are never created.
	 *
	 * @param string $text Serialized text.
	 * @return array<mixed>|null
	 */
	private static function unserialize( string $text ): ?array {
		if ( ! is_serialized( $text ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- The format of the other plugin; no classes are allowed, and damaged data gives false.
		$data = @unserialize( $text, array( 'allowed_classes' => false ) );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * A saved value as text. The choices of a checkbox field are joined, like AHB does.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function join( $value ): string {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}

		return str_replace( self::AT_SIGN, '@', is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * A saved value as plain text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( $value ): string {
		return trim( html_entity_decode( self::join( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Name of a field without markup.
	 *
	 * @param string $text Name.
	 * @return string
	 */
	private static function label( string $text ): string {
		return wp_strip_all_tags( self::text( $text ), true );
	}
}
