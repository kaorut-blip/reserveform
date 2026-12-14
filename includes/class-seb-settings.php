<?php
/**
 * Site settings: shop details, mail sender and notification addresses.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves the settings that are the same for every event.
 */
final class SEB_Settings {

	/**
	 * Option with the settings.
	 */
	const OPTION = SEB_Data_Registry::OPTIONS['settings'];

	/**
	 * Most addresses that receive new booking notifications.
	 */
	const MAX_NOTIFY = 10;

	/**
	 * Longest shop name, sender name or phone number.
	 */
	const MAX_LENGTH = 100;

	/**
	 * Settings with their initial values.
	 *
	 * `notify_to` is a list of email addresses, `pending_notice`, `reminder`, `delete_on_uninstall` and
	 * `retention_enabled` are booleans, `reminder_hour` is the hour (0 to 23) from which reminders are sent and
	 * `retention_months` is how many months after the event the personal data is kept; the others are strings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'shop_name'            => '',
			'shop_phone'           => '',
			'from_name'            => '',
			'from_email'           => '',
			'notify_to'            => array(),
			'pending_notice'       => true,
			'reminder'             => false,
			'reminder_hour'        => 10,
			'delete_on_uninstall'  => false,
			'retention_enabled'    => false,
			'retention_months'     => 12,
			'turnstile_site_key'   => '',
			'turnstile_secret_key' => '',
		);
	}

	/**
	 * Saved settings, filled with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$saved    = get_option( self::OPTION );
		$settings = self::defaults();

		foreach ( $settings as $key => $default ) {
			if ( is_array( $saved ) && isset( $saved[ $key ] ) && gettype( $saved[ $key ] ) === gettype( $default ) ) {
				$settings[ $key ] = $saved[ $key ];
			}
		}

		return $settings;
	}

	/**
	 * Shop name for emails: the saved name, or the site title.
	 *
	 * @return string
	 */
	public static function shop_name(): string {
		$name = self::get()['shop_name'];

		return '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Whether the shop phone number is set. The confirmation email needs it.
	 *
	 * @return bool
	 */
	public static function has_shop_phone(): bool {
		return '' !== self::get()['shop_phone'];
	}

	/**
	 * Whether the booking form uses Cloudflare Turnstile. Both keys are needed.
	 *
	 * @return bool
	 */
	public static function turnstile_enabled(): bool {
		$settings = self::get();

		return '' !== $settings['turnstile_site_key'] && '' !== $settings['turnstile_secret_key'];
	}

	/**
	 * Addresses that receive new booking notifications: the saved ones, or the site administrator.
	 *
	 * @return string[]
	 */
	public static function notify_to(): array {
		$addresses = self::get()['notify_to'];

		return array() !== $addresses ? $addresses : array( (string) get_option( 'admin_email' ) );
	}

	/**
	 * Number of seats at or below which the calendar shows "few seats left".
	 *
	 * @return int
	 */
	public static function few_seats(): int {
		return (int) get_option( SEB_Rest::FEW_SEATS_OPTION, SEB_Rest::DEFAULT_FEW_SEATS );
	}

	/**
	 * Validates and sanitizes raw (unslashed) input.
	 *
	 * Values that fail validation are left out of `values` and listed in `errors`,
	 * so the saved value is kept.
	 *
	 * @param array<string, mixed> $raw Raw input.
	 * @return array{values: array<string, mixed>, errors: string[]} Errors are setting keys.
	 */
	public static function sanitize( array $raw ): array {
		$values = array();
		$errors = array();

		foreach ( array( 'shop_name', 'shop_phone', 'from_name' ) as $key ) {
			$value = sanitize_text_field( (string) ( $raw[ $key ] ?? '' ) );
			if ( 'from_name' === $key ) {
				// Characters that could break the From header.
				$value = trim( str_replace( array( '"', '<', '>', ',', ';' ), '', $value ) );
			}

			if ( mb_strlen( $value ) > self::MAX_LENGTH || ( 'shop_phone' === $key && '' === $value ) ) {
				$errors[] = $key;
			} else {
				$values[ $key ] = $value;
			}
		}

		$from_email = sanitize_text_field( (string) ( $raw['from_email'] ?? '' ) );
		if ( '' === $from_email || is_email( $from_email ) ) {
			$values['from_email'] = $from_email;
		} else {
			$errors[] = 'from_email';
		}

		$notify = array();
		foreach ( preg_split( '/[\s,]+/', (string) ( $raw['notify_to'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $address ) {
			$address = sanitize_email( $address );
			if ( ! is_email( $address ) ) {
				$notify = null;
				break;
			}
			$notify[] = $address;
		}
		if ( null === $notify || count( $notify ) > self::MAX_NOTIFY ) {
			$errors[] = 'notify_to';
		} else {
			$values['notify_to'] = array_values( array_unique( $notify ) );
		}

		// The form always sends it (a hidden "0" before the checkbox); missing means "keep".
		foreach ( array( 'pending_notice', 'reminder', 'delete_on_uninstall', 'retention_enabled' ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$values[ $key ] = '1' === (string) $raw[ $key ];
			}
		}
		// A list on the screen, so a wrong value is not a mistake of the user: it is ignored.
		$hour = SEB_Event_Type::parse_int( $raw['reminder_hour'] ?? '' );
		if ( null !== $hour && $hour >= 0 && $hour <= 23 ) {
			$values['reminder_hour'] = $hour;
		}

		if ( array_key_exists( 'retention_months', $raw ) ) {
			$months = SEB_Event_Type::parse_int( $raw['retention_months'] );
			if ( null !== $months && $months >= 1 && $months <= SEB_Privacy::MAX_MONTHS ) {
				$values['retention_months'] = $months;
			} else {
				$errors[] = 'retention_months';
			}
		}

		$few_seats = SEB_Event_Type::parse_int( $raw['few_seats'] ?? '' );
		if ( null !== $few_seats && $few_seats >= 1 && $few_seats <= 99 ) {
			$values['few_seats'] = $few_seats;
		} else {
			$errors[] = 'few_seats';
		}

		$turnstile = self::sanitize_turnstile( $raw );
		$values    = array_merge( $values, $turnstile['values'] );
		$errors    = array_merge( $errors, $turnstile['errors'] );

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Validates the Turnstile keys.
	 *
	 * Keys missing from the input are kept. An empty secret key is kept too, because the screen
	 * does not show the saved one. `turnstile_clear` removes both keys.
	 *
	 * @param array<string, mixed> $raw Raw input.
	 * @return array{values: array<string, string>, errors: string[]}
	 */
	private static function sanitize_turnstile( array $raw ): array {
		if ( ! empty( $raw['turnstile_clear'] ) ) {
			return array(
				'values' => array(
					'turnstile_site_key'   => '',
					'turnstile_secret_key' => '',
				),
				'errors' => array(),
			);
		}

		$values = array();
		$errors = array();
		foreach ( array( 'turnstile_site_key', 'turnstile_secret_key' ) as $key ) {
			if ( ! isset( $raw[ $key ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) $raw[ $key ] ) );
			if ( 'turnstile_secret_key' === $key && '' === $value ) {
				continue;
			}
			if ( preg_match( '/^[A-Za-z0-9_-]{0,100}$/', $value ) ) {
				$values[ $key ] = $value;
			} else {
				$errors[] = $key;
			}
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Saves sanitized values. Settings missing from $values keep their saved value.
	 *
	 * @param array<string, mixed> $values Values from sanitize().
	 * @return void
	 */
	public static function save( array $values ) {
		if ( isset( $values['few_seats'] ) ) {
			update_option( SEB_Rest::FEW_SEATS_OPTION, $values['few_seats'] );
			unset( $values['few_seats'] );
		}

		update_option( self::OPTION, array_merge( self::get(), array_intersect_key( $values, self::defaults() ) ), false );
	}
}
