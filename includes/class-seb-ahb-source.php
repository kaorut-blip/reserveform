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
	 *         `id`, `form` (int), `received` (Y-m-d H:i:s), `email`, `answers` (text keyed by field name)
	 *         and `apps` (each with `service`, `date`, `time` (H:i, or null if unreadable), `quantity`
	 *         and `status` (pending or approved)). `skipped` counts appointments from today on that were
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

		$fields = array_map( static fn( $form ) => $form['fields'], self::forms() );
		$last   = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table of another plugin.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, formid, time, notifyto, posted_data FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $wpdb->prefix . 'cpappbk_messages', $last, self::BATCH ),
				ARRAY_A
			);
			$more = count( $rows ) === self::BATCH;
			foreach ( $rows as $row ) {
				$last  = (int) $row['id'];
				$order = self::read_row( $row, $today, $fields[ (int) $row['formid'] ] ?? array(), $result['skipped'] );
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
	 * @param array<string, string> $labels  Labels of the form's fields, keyed by field name.
	 * @param array<string, int>    $skipped Counts, changed here.
	 * @return array<string, mixed>|null Null if there is nothing to import.
	 */
	private static function read_row( array $row, string $today, array $labels, array &$skipped ): ?array {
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

		$answers = array();
		foreach ( $data as $name => $value ) {
			// Other values (such as the price and the page of the form) are not answers.
			if ( isset( $labels[ $name ] ) || ( array() === $labels && preg_match( '/^(fieldname\d+|email)$/', (string) $name ) ) ) {
				$answers[ (string) $name ] = self::text( $value );
			}
		}

		return array(
			'id'       => (int) $row['id'],
			'form'     => (int) $row['formid'],
			'received' => (string) $row['time'],
			'email'    => is_email( $row['notifyto'] ) ? (string) $row['notifyto'] : '',
			'answers'  => $answers,
			'apps'     => $apps,
		);
	}

	/**
	 * Forms of AHB with the labels of their fields (without the calendar itself).
	 *
	 * @return array<int, array{name: string, fields: array<string, string>}> Keyed by form ID.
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
			$fields    = array();
			foreach ( is_array( $structure[0] ?? null ) ? $structure[0] : array() as $field ) {
				$name = self::text( $field['name'] ?? '' );
				if ( '' === $name || 'fapp' === ( $field['ftype'] ?? '' ) ) {
					continue;
				}
				$label           = self::text( $field['shortlabel'] ?? '' );
				$label           = '' !== $label ? $label : self::text( $field['title'] ?? '' );
				$label           = wp_strip_all_tags( $label, true );
				$fields[ $name ] = '' !== $label ? $label : $name;
			}
			$forms[ (int) $row['id'] ] = array(
				'name'   => '' !== self::text( $row['form_name'] ) ? self::text( $row['form_name'] ) : '#' . $row['id'],
				'fields' => $fields,
			);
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
	 * A saved value as plain text. The choices of a checkbox field are joined.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( $value ): string {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}
		$value = str_replace( self::AT_SIGN, '@', is_scalar( $value ) ? (string) $value : '' );

		return trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
