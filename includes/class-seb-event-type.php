<?php
/**
 * Event custom post type and its settings.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `seb_event` post type and reads/validates event settings.
 */
final class SEB_Event_Type {

	/**
	 * Post type name.
	 */
	const POST_TYPE = 'seb_event';

	/**
	 * Slug of the "Booking Events" admin menu, the parent of the other settings screens.
	 */
	const MENU_SLUG = 'edit.php?post_type=' . self::POST_TYPE;

	/**
	 * Prefix for the event settings meta keys (e.g. `_seb_capacity`).
	 */
	const META_PREFIX = '_seb_';

	/**
	 * Allowed approval modes. `instant` is reserved for future use.
	 */
	const APPROVAL_MODES = array( 'approval', 'instant' );

	/**
	 * Default display color for new events.
	 */
	const DEFAULT_COLOR = '#2271b1';

	/**
	 * Display order of the events (menu_order), for get_posts(): events with the same number are
	 * ordered by title, then by ID.
	 */
	const DISPLAY_ORDER = array(
		'menu_order' => 'ASC',
		'title'      => 'ASC',
		'ID'         => 'ASC',
	);

	/**
	 * Statuses of the events in the display order: every event except those in the trash.
	 */
	const ORDERED_STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Most events read for the display order.
	 */
	const MAX_ORDERED = 500;

	/**
	 * Hooks the post type registration.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'place_new_event_last' ), 10, 4 );
	}

	/**
	 * Every event (not in the trash) in the display order.
	 *
	 * @return int[] Event IDs.
	 */
	public static function ordered_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => self::ORDERED_STATUSES,
					'posts_per_page' => self::MAX_ORDERED,
					'orderby'        => self::DISPLAY_ORDER,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * Events in the display order. IDs that are not events are left out.
	 *
	 * @param int[] $ids Event IDs in any order.
	 * @return int[]
	 */
	public static function sort_by_display_order( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => self::ORDERED_STATUSES,
					'post__in'       => $ids,
					'posts_per_page' => count( $ids ),
					'orderby'        => self::DISPLAY_ORDER,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * Gives a new event the number after the last one, so it comes last in the display order.
	 *
	 * @param array<string, mixed> $data    Post data to be saved.
	 * @param array<string, mixed> $postarr Arguments of wp_insert_post().
	 * @param array<string, mixed> $raw     Unsanitized arguments.
	 * @param bool                 $update  Whether an existing post is updated.
	 * @return array<string, mixed>
	 */
	public static function place_new_event_last( $data, $postarr, $raw = array(), $update = false ) {
		global $wpdb;

		if ( $update || self::POST_TYPE !== ( $data['post_type'] ?? '' ) || 0 !== (int) ( $data['menu_order'] ?? 0 ) ) {
			return $data;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Highest number among the events; runs once per new event.
		$last               = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(menu_order) FROM %i WHERE post_type = %s', $wpdb->posts, self::POST_TYPE ) );
		$data['menu_order'] = $last + 1;

		return $data;
	}

	/**
	 * Registers the post type. Only users with `manage_options` can add or edit events.
	 *
	 * @return void
	 */
	public static function register() {
		$cap = 'manage_options';

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'               => _x( 'Events', 'post type general name', 'simple-event-booking' ),
					'singular_name'      => _x( 'Event', 'post type singular name', 'simple-event-booking' ),
					'menu_name'          => _x( 'Booking Events', 'admin menu', 'simple-event-booking' ),
					'add_new'            => _x( 'Add New', 'event', 'simple-event-booking' ),
					'add_new_item'       => __( 'Add New Event', 'simple-event-booking' ),
					'edit_item'          => __( 'Edit Event', 'simple-event-booking' ),
					'new_item'           => __( 'New Event', 'simple-event-booking' ),
					'all_items'          => __( 'All Events', 'simple-event-booking' ),
					'search_items'       => __( 'Search Events', 'simple-event-booking' ),
					'not_found'          => __( 'No events found.', 'simple-event-booking' ),
					'not_found_in_trash' => __( 'No events found in Trash.', 'simple-event-booking' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'show_in_rest'    => false,
				'menu_icon'       => 'dashicons-calendar-alt',
				'supports'        => array( 'title', 'editor', 'thumbnail' ),
				'map_meta_cap'    => true,
				'capability_type' => 'post',
				'capabilities'    => array(
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'edit_private_posts'     => $cap,
					'edit_published_posts'   => $cap,
					'publish_posts'          => $cap,
					'read_private_posts'     => $cap,
					'delete_posts'           => $cap,
					'delete_others_posts'    => $cap,
					'delete_private_posts'   => $cap,
					'delete_published_posts' => $cap,
					'create_posts'           => $cap,
				),
			)
		);
	}

	/**
	 * Default settings for an event that has not been configured yet.
	 *
	 * Site-specific values (capacity, deadline, categories...) have no default:
	 * 0 / empty means "not configured".
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'color'           => self::DEFAULT_COLOR,
			'capacity'        => 0,
			'deadline_days'   => 0,
			'max_per_booking' => 0,
			'categories'      => array(),
			'duration'        => '',
			'notes'           => '',
			'inquiry_url'     => '',
			'approval_mode'   => 'approval',
		);
	}

	/**
	 * Returns the settings of an event, filled with defaults.
	 *
	 * `categories` is a list of arrays with keys `key` (string), `label` (string),
	 * `price` (int) and `counts` (bool: counts toward capacity and the per-booking limit).
	 *
	 * @param int $post_id Event post ID.
	 * @return array<string, mixed>
	 */
	public static function get_settings( int $post_id ): array {
		$settings = self::defaults();

		foreach ( array_keys( $settings ) as $field ) {
			$meta_key = self::META_PREFIX . $field;
			if ( metadata_exists( 'post', $post_id, $meta_key ) ) {
				$settings[ $field ] = get_post_meta( $post_id, $meta_key, true );
			}
		}

		foreach ( array( 'capacity', 'deadline_days', 'max_per_booking' ) as $field ) {
			$settings[ $field ] = (int) $settings[ $field ];
		}
		if ( ! is_array( $settings['categories'] ) ) {
			$settings['categories'] = array();
		}

		return $settings;
	}

	/**
	 * Validates and sanitizes raw (unslashed) settings input.
	 *
	 * Fields that fail validation are left out of `values` and listed in `errors`
	 * so that the previously saved value is kept.
	 *
	 * @param array<string, mixed> $raw Raw input, e.g. wp_unslash( $_POST['seb'] ).
	 * @return array{values: array<string, mixed>, errors: string[]}
	 */
	public static function sanitize_settings( array $raw ): array {
		$values = array();
		$errors = array();

		$color           = sanitize_hex_color( (string) ( $raw['color'] ?? '' ) );
		$values['color'] = $color ? $color : self::DEFAULT_COLOR;

		$int_fields = array(
			'capacity'        => 1,
			'deadline_days'   => 0,
			'max_per_booking' => 1,
		);
		foreach ( $int_fields as $field => $min ) {
			$value = self::parse_int( $raw[ $field ] ?? '' );
			if ( null === $value || $value < $min ) {
				$errors[] = $field;
			} else {
				$values[ $field ] = $value;
			}
		}

		$categories = self::sanitize_categories( is_array( $raw['categories'] ?? null ) ? $raw['categories'] : array() );
		if ( array() === $categories ) {
			$errors[] = 'categories';
		} else {
			$values['categories'] = $categories;
		}

		$values['duration']    = sanitize_text_field( (string) ( $raw['duration'] ?? '' ) );
		$values['notes']       = sanitize_textarea_field( (string) ( $raw['notes'] ?? '' ) );
		$values['inquiry_url'] = esc_url_raw( (string) ( $raw['inquiry_url'] ?? '' ), array( 'http', 'https' ) );

		$mode                    = (string) ( $raw['approval_mode'] ?? '' );
		$values['approval_mode'] = in_array( $mode, self::APPROVAL_MODES, true ) ? $mode : 'approval';

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Sanitizes the people category rows. Rows without a label are dropped.
	 *
	 * Each row keeps its `key` so that saved bookings stay linked to the category
	 * after it is renamed. Rows without a valid, unique key get a new one.
	 *
	 * @param array<mixed> $rows Raw rows.
	 * @return array<int, array{key: string, label: string, price: int, counts: bool}>
	 */
	public static function sanitize_categories( array $rows ): array {
		$categories = array();
		$used_keys  = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}

			$key = sanitize_key( (string) ( $row['key'] ?? '' ) );
			while ( '' === $key || isset( $used_keys[ $key ] ) ) {
				$key = 'cat_' . strtolower( wp_generate_password( 8, false ) );
			}
			$used_keys[ $key ] = true;

			$price = self::parse_int( $row['price'] ?? '' );

			$categories[] = array(
				'key'    => $key,
				'label'  => $label,
				'price'  => ( null === $price || $price < 0 ) ? 0 : $price,
				'counts' => ! empty( $row['counts'] ),
			);
		}

		return $categories;
	}

	/**
	 * Parses an integer typed by a person ("2,000", " 8 ", "８"). Returns null if it is not an integer.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	public static function parse_int( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		if ( function_exists( 'mb_convert_kana' ) ) {
			// Full-width digits and spaces to half-width.
			$value = mb_convert_kana( $value, 'as', 'UTF-8' );
		}

		$value = str_replace( array( ',', ' ' ), '', trim( $value ) );
		if ( ! preg_match( '/^-?\d+$/', $value ) ) {
			return null;
		}

		return (int) $value;
	}

	/**
	 * Saves sanitized values as post meta.
	 *
	 * @param int                  $post_id Event post ID.
	 * @param array<string, mixed> $values  Values from sanitize_settings().
	 * @return void
	 */
	public static function save_settings( int $post_id, array $values ) {
		foreach ( array_intersect_key( $values, self::defaults() ) as $field => $value ) {
			// update_post_meta() unslashes its input, so slash it to keep backslashes intact.
			update_post_meta( $post_id, self::META_PREFIX . $field, wp_slash( $value ) );
		}
	}
}
