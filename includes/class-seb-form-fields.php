<?php
/**
 * Fields of the booking form.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves the form fields that administrators can edit.
 *
 * A field is an array with keys `key`, `type`, `label` (string), `required`, `visible` (bool)
 * and `options` (string[], for `select` only). The list order is the order on the form.
 */
final class SEB_Form_Fields {

	/**
	 * Option with the saved fields.
	 */
	const OPTION = SEB_Data_Registry::OPTIONS['form_fields'];

	/**
	 * Most fields a form may have.
	 */
	const MAX_FIELDS = 30;

	/**
	 * Types an administrator can choose for an added field.
	 */
	const CUSTOM_TYPES = array( 'text', 'textarea', 'select', 'checkbox' );

	/**
	 * Built-in fields that are always shown and required, because every email needs them.
	 */
	const LOCKED = array( 'name', 'email' );

	/**
	 * Built-in fields. They can be renamed, moved and hidden, but not deleted.
	 *
	 * @return array<string, array<string, mixed>> Fields keyed by `key`.
	 */
	public static function built_in(): array {
		$rows = array(
			array( 'name', 'text', __( 'Full name', 'simple-event-booking' ), true ),
			array( 'name_kana', 'text', __( 'Name (furigana)', 'simple-event-booking' ), true ),
			array( 'email', 'email', __( 'Email address', 'simple-event-booking' ), true ),
			array( 'phone', 'tel', __( 'Phone number', 'simple-event-booking' ), true ),
			array( 'note', 'textarea', __( 'Remarks', 'simple-event-booking' ), false ),
			array( 'agree', 'checkbox', __( 'I agree to the notes and the privacy policy.', 'simple-event-booking' ), true ),
		);

		$fields = array();
		foreach ( $rows as $row ) {
			$fields[ $row[0] ] = array(
				'key'      => $row[0],
				'type'     => $row[1],
				'label'    => $row[2],
				'required' => $row[3],
				'visible'  => true,
				'options'  => array(),
			);
		}

		return $fields;
	}

	/**
	 * All fields in form order, including hidden ones.
	 *
	 * @return array<string, array<string, mixed>> Fields keyed by `key`.
	 */
	public static function get_fields(): array {
		$built_in = self::built_in();
		$saved    = get_option( self::OPTION );
		$fields   = array();

		foreach ( is_array( $saved ) ? $saved : array() as $field ) {
			$key = $field['key'];
			if ( isset( $built_in[ $key ] ) && '' === $field['label'] ) {
				// Default labels are not saved, so they follow the site language.
				$field['label'] = $built_in[ $key ]['label'];
			}
			$fields[ $key ] = $field;
		}

		return $fields + $built_in;
	}

	/**
	 * Fields shown on the booking form.
	 *
	 * @return array<string, array<string, mixed>> Fields keyed by `key`.
	 */
	public static function get_visible_fields(): array {
		return array_filter( self::get_fields(), static fn( $field ) => $field['visible'] );
	}

	/**
	 * Validates and sanitizes the (unslashed) rows of the settings screen.
	 *
	 * An added field with a mistake keeps its saved version, or is left out if it is new.
	 *
	 * @param array<mixed> $rows Rows: key, type, label, required, visible, options (one per line).
	 * @return array{fields: array<int, array<string, mixed>>, errors: array<int, string>} Errors
	 *         are codes (label, options, too_many) keyed by row number, starting at 1.
	 */
	public static function sanitize( array $rows ): array {
		$built_in = self::built_in();
		$current  = self::get_fields();
		$fields   = array();
		$errors   = array();
		$number   = 0;

		foreach ( $rows as $row ) {
			++$number;
			$row   = is_array( $row ) ? $row : array();
			$key   = sanitize_key( self::to_string( $row['key'] ?? '' ) );
			$label = sanitize_text_field( self::to_string( $row['label'] ?? '' ) );

			if ( isset( $fields[ $key ] ) ) {
				continue;
			}

			if ( isset( $built_in[ $key ] ) ) {
				$locked         = in_array( $key, self::LOCKED, true );
				$fields[ $key ] = array_merge(
					$built_in[ $key ],
					array(
						'label'    => $label === $built_in[ $key ]['label'] ? '' : $label,
						'required' => $locked || ! empty( $row['required'] ),
						'visible'  => $locked || ! empty( $row['visible'] ),
					)
				);
				continue;
			}

			$type    = self::to_string( $row['type'] ?? '' );
			$type    = in_array( $type, self::CUSTOM_TYPES, true ) ? $type : 'text';
			$options = 'select' === $type ? self::parse_options( self::to_string( $row['options'] ?? '' ) ) : array();
			$is_new  = ! isset( $current[ $key ] );

			if ( $is_new && '' === $label && array() === $options ) {
				continue;
			}

			$error = '';
			if ( '' === $label ) {
				$error = 'label';
			} elseif ( 'select' === $type && array() === $options ) {
				$error = 'options';
			} elseif ( $is_new && count( $fields + $built_in ) >= self::MAX_FIELDS ) {
				$error = 'too_many';
			}
			if ( '' !== $error ) {
				$errors[ $number ] = $error;
				if ( ! $is_new ) {
					$fields[ $key ] = $current[ $key ];
				}
				continue;
			}

			while ( $is_new && ( isset( $current[ $key ] ) || isset( $fields[ $key ] ) || ! str_starts_with( $key, 'custom_' ) ) ) {
				$key = 'custom_' . strtolower( wp_generate_password( 8, false ) );
			}

			$fields[ $key ] = array(
				'key'      => $key,
				'type'     => $type,
				'label'    => $label,
				'required' => ! empty( $row['required'] ),
				'visible'  => ! empty( $row['visible'] ),
				'options'  => $options,
			);
		}

		return array(
			'fields' => array_values( $fields ),
			'errors' => $errors,
		);
	}

	/**
	 * Saves sanitized fields.
	 *
	 * @param array<int, array<string, mixed>> $fields Fields from sanitize().
	 * @return void
	 */
	public static function save( array $fields ) {
		update_option( self::OPTION, $fields );
	}

	/**
	 * Fields staff fill in when they add a booking themselves: the fields of the booking form without
	 * the consent checkbox, and only the name required.
	 *
	 * @return array<string, array<string, mixed>> Fields keyed by `key`.
	 */
	public static function get_staff_fields(): array {
		$fields = self::get_visible_fields();
		unset( $fields['agree'] );
		foreach ( $fields as $key => $field ) {
			$fields[ $key ]['required'] = 'name' === $key;
		}

		return $fields;
	}

	/**
	 * Validates and sanitizes the answers of a customer.
	 *
	 * @param array<mixed>                              $answers Answers keyed by field key.
	 * @param array<string, array<string, mixed>>|null $fields  Fields to check; the fields of the booking form if null.
	 * @return array{values: array<string, string>, errors: array<string, string>} Both keyed by field key.
	 *         A checked checkbox is '1'.
	 */
	public static function validate( array $answers, ?array $fields = null ): array {
		$values = array();
		$errors = array();

		foreach ( $fields ?? self::get_visible_fields() as $key => $field ) {
			$raw   = self::to_string( $answers[ $key ] ?? '' );
			$value = 'textarea' === $field['type'] ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );

			if ( 'checkbox' === $field['type'] ) {
				$value = '' === $value ? '' : '1';
			} elseif ( 'tel' === $field['type'] && function_exists( 'mb_convert_kana' ) ) {
				// Full-width digits and hyphens to half-width.
				$value = str_replace( array( 'ー', '−', '‐' ), '-', mb_convert_kana( $value, 'as', 'UTF-8' ) );
			}

			$error = self::answer_error( $field, $value );
			if ( '' !== $error ) {
				$errors[ $key ] = $error;
			}
			$values[ $key ] = $value;
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Longest answer a field accepts. Built-in fields must fit their database column.
	 *
	 * @param array<string, mixed> $field Field.
	 * @return int
	 */
	public static function max_length( array $field ): int {
		if ( 'textarea' === $field['type'] ) {
			return 2000;
		}

		return 'tel' === $field['type'] ? 30 : 100;
	}

	/**
	 * Message for an answer that cannot be accepted.
	 *
	 * @param array<string, mixed> $field Field.
	 * @param string               $value Sanitized answer.
	 * @return string Empty if the answer is fine.
	 */
	private static function answer_error( array $field, string $value ): string {
		if ( '' === $value ) {
			if ( ! $field['required'] ) {
				return '';
			}

			return 'checkbox' === $field['type'] ? __( 'Please check this box.', 'simple-event-booking' ) : __( 'Please fill in this field.', 'simple-event-booking' );
		}
		if ( mb_strlen( $value ) > self::max_length( $field ) ) {
			/* translators: %d: number of characters. */
			return sprintf( __( 'Please use %d characters or fewer.', 'simple-event-booking' ), self::max_length( $field ) );
		}
		if ( 'email' === $field['type'] && ! is_email( $value ) ) {
			return __( 'Please enter a valid email address.', 'simple-event-booking' );
		}
		if ( 'tel' === $field['type'] && ! preg_match( '/^\+?[0-9() -]{6,}$/', $value ) ) {
			return __( 'Please enter a valid phone number.', 'simple-event-booking' );
		}
		if ( 'select' === $field['type'] && ! in_array( $value, $field['options'], true ) ) {
			return __( 'Please choose from the list.', 'simple-event-booking' );
		}

		return '';
	}

	/**
	 * Splits choices written one per line.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function parse_options( string $text ): array {
		$options = array_map( 'sanitize_text_field', (array) preg_split( '/\R/u', $text ) );

		return array_values( array_unique( array_filter( $options, static fn( $option ) => '' !== $option ) ) );
	}

	/**
	 * A form value as a string; arrays become ''.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function to_string( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
