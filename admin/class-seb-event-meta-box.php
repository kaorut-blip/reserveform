<?php
/**
 * Event edit screen: booking settings meta box.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows and saves the booking settings of an event.
 */
final class SEB_Event_Meta_Box {

	/**
	 * Nonce action.
	 */
	const NONCE_ACTION = 'seb_save_event_settings';

	/**
	 * Nonce field name.
	 */
	const NONCE_NAME = 'seb_event_settings_nonce';

	/**
	 * Hooks the meta box, saving, notices and assets.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'add_meta_boxes_' . SEB_Event_Type::POST_TYPE, array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_' . SEB_Event_Type::POST_TYPE, array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Registers the meta box.
	 *
	 * @return void
	 */
	public static function add_meta_box() {
		add_meta_box(
			'seb-event-settings',
			__( 'Booking settings', 'simple-event-booking' ),
			array( __CLASS__, 'render' ),
			SEB_Event_Type::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Loads the edit screen script and styles on event edit screens only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || SEB_Event_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style( 'seb-event-edit', plugins_url( 'admin/css/seb-event-edit.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_enqueue_script( 'seb-event-edit', plugins_url( 'admin/js/seb-event-edit.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
	}

	/**
	 * Renders the meta box.
	 *
	 * @param WP_Post $post Event being edited.
	 * @return void
	 */
	public static function render( $post ) {
		$settings   = SEB_Event_Type::get_settings( $post->ID );
		$categories = $settings['categories'];
		if ( array() === $categories ) {
			// Start new events with one empty row.
			$categories = array(
				array(
					'key'    => '',
					'label'  => '',
					'price'  => '',
					'counts' => true,
				),
			);
		}

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<table class="form-table seb-event-settings" role="presentation">
			<tr>
				<th scope="row"><label for="seb-color"><?php esc_html_e( 'Display color', 'simple-event-booking' ); ?></label></th>
				<td>
					<input type="color" id="seb-color" name="seb[color]" value="<?php echo esc_attr( $settings['color'] ); ?>">
					<p class="description"><?php esc_html_e( 'Used for this event on the booking calendar.', 'simple-event-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="seb-capacity"><?php esc_html_e( 'Standard capacity', 'simple-event-booking' ); ?></label></th>
				<td>
					<input type="number" id="seb-capacity" name="seb[capacity]" class="small-text" min="1" step="1" required value="<?php echo esc_attr( self::int_or_empty( $settings['capacity'] ) ); ?>">
					<?php esc_html_e( 'people per session', 'simple-event-booking' ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="seb-deadline-days"><?php esc_html_e( 'Booking deadline', 'simple-event-booking' ); ?></label></th>
				<td>
					<input type="number" id="seb-deadline-days" name="seb[deadline_days]" class="small-text" min="0" step="1" required value="<?php echo esc_attr( (string) $settings['deadline_days'] ); ?>">
					<?php esc_html_e( 'days before the event date', 'simple-event-booking' ); ?>
					<p class="description"><?php esc_html_e( '0 means bookings are accepted until the day of the event.', 'simple-event-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="seb-max-per-booking"><?php esc_html_e( 'Maximum people per booking', 'simple-event-booking' ); ?></label></th>
				<td>
					<input type="number" id="seb-max-per-booking" name="seb[max_per_booking]" class="small-text" min="1" step="1" required value="<?php echo esc_attr( self::int_or_empty( $settings['max_per_booking'] ) ); ?>">
					<p class="description"><?php esc_html_e( 'Only categories that count toward capacity are included. Larger groups are sent to the inquiry URL.', 'simple-event-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'People categories and prices', 'simple-event-booking' ); ?></th>
				<td>
					<table class="widefat striped seb-categories">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Name', 'simple-event-booking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Price', 'simple-event-booking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Counts toward capacity', 'simple-event-booking' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-event-booking' ); ?></span></th>
							</tr>
						</thead>
						<tbody data-seb-rows="category">
							<?php
							foreach ( array_values( $categories ) as $index => $category ) {
								self::render_category_row( (string) $index, $category );
							}
							?>
						</tbody>
					</table>
					<p>
						<button type="button" class="button" data-seb-add-row="category"><?php esc_html_e( 'Add category', 'simple-event-booking' ); ?></button>
					</p>
					<p class="description"><?php esc_html_e( 'Uncheck "Counts toward capacity" for categories such as small children that do not use a seat.', 'simple-event-booking' ); ?></p>
					<template id="seb-category-template">
						<?php
						self::render_category_row(
							'__INDEX__',
							array(
								'key'    => '',
								'label'  => '',
								'price'  => '',
								'counts' => true,
							)
						);
						?>
					</template>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="seb-duration"><?php esc_html_e( 'Duration', 'simple-event-booking' ); ?></label></th>
				<td><input type="text" id="seb-duration" name="seb[duration]" class="regular-text" value="<?php echo esc_attr( $settings['duration'] ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="seb-notes"><?php esc_html_e( 'Notes', 'simple-event-booking' ); ?></label></th>
				<td>
					<textarea id="seb-notes" name="seb[notes]" class="large-text" rows="4"><?php echo esc_textarea( $settings['notes'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Shown on the booking form and in the confirmation email.', 'simple-event-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="seb-inquiry-url"><?php esc_html_e( 'Inquiry URL', 'simple-event-booking' ); ?></label></th>
				<td>
					<input type="url" id="seb-inquiry-url" name="seb[inquiry_url]" class="regular-text" value="<?php echo esc_attr( $settings['inquiry_url'] ); ?>">
					<p class="description"><?php esc_html_e( 'Where to send groups larger than the maximum per booking.', 'simple-event-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Approval', 'simple-event-booking' ); ?></th>
				<td>
					<fieldset>
						<label>
							<input type="radio" name="seb[approval_mode]" value="approval" <?php checked( $settings['approval_mode'], 'approval' ); ?>>
							<?php esc_html_e( 'Staff approve each booking', 'simple-event-booking' ); ?>
						</label><br>
						<label>
							<input type="radio" name="seb[approval_mode]" value="instant" disabled>
							<?php esc_html_e( 'Confirm instantly (not available yet)', 'simple-event-booking' ); ?>
						</label>
					</fieldset>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Renders one people category row.
	 *
	 * @param string               $index    Row index, or `__INDEX__` in the template.
	 * @param array<string, mixed> $category Category values.
	 * @return void
	 */
	private static function render_category_row( string $index, array $category ) {
		$name = 'seb[categories][' . $index . ']';
		?>
		<tr>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name . '[key]' ); ?>" value="<?php echo esc_attr( (string) $category['key'] ); ?>">
				<input type="text" name="<?php echo esc_attr( $name . '[label]' ); ?>" value="<?php echo esc_attr( (string) $category['label'] ); ?>" aria-label="<?php esc_attr_e( 'Name', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<input type="number" class="small-text" min="0" step="1" name="<?php echo esc_attr( $name . '[price]' ); ?>" value="<?php echo esc_attr( (string) $category['price'] ); ?>" aria-label="<?php esc_attr_e( 'Price', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<input type="checkbox" value="1" name="<?php echo esc_attr( $name . '[counts]' ); ?>" <?php checked( ! empty( $category['counts'] ) ); ?> aria-label="<?php esc_attr_e( 'Counts toward capacity', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<button type="button" class="button-link button-link-delete" data-seb-remove-row><?php esc_html_e( 'Remove', 'simple-event-booking' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Saves the meta box values. Invalid fields keep their previous value and are reported.
	 *
	 * @param int $post_id Event post ID.
	 * @return void
	 */
	public static function save( $post_id ) {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized field by field in SEB_Event_Type::sanitize_settings().
		$raw    = ( isset( $_POST['seb'] ) && is_array( $_POST['seb'] ) ) ? wp_unslash( $_POST['seb'] ) : array();
		$result = SEB_Event_Type::sanitize_settings( $raw );

		SEB_Event_Type::save_settings( (int) $post_id, $result['values'] );

		if ( array() === $result['errors'] ) {
			SEB_Transients::delete( self::errors_transient_key() );
		} else {
			SEB_Transients::set( self::errors_transient_key(), $result['errors'], MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Shows the validation errors from the last save on the event edit screen.
	 *
	 * @return void
	 */
	public static function admin_notices() {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || SEB_Event_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		$errors = get_transient( self::errors_transient_key() );
		if ( ! is_array( $errors ) || array() === $errors ) {
			return;
		}
		SEB_Transients::delete( self::errors_transient_key() );

		$messages = self::error_messages();
		?>
		<div class="notice notice-error">
			<p><?php esc_html_e( 'Some booking settings were not saved. The previous values were kept.', 'simple-event-booking' ); ?></p>
			<ul>
				<?php foreach ( $errors as $field ) : ?>
					<?php if ( isset( $messages[ $field ] ) ) : ?>
						<li><?php echo esc_html( $messages[ $field ] ); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Messages for fields that failed validation.
	 *
	 * @return array<string, string>
	 */
	public static function error_messages(): array {
		return array(
			'capacity'        => __( 'Standard capacity must be a whole number of 1 or more.', 'simple-event-booking' ),
			'deadline_days'   => __( 'Booking deadline must be a whole number of 0 or more.', 'simple-event-booking' ),
			'max_per_booking' => __( 'Maximum people per booking must be a whole number of 1 or more.', 'simple-event-booking' ),
			'categories'      => __( 'Add at least one people category with a name.', 'simple-event-booking' ),
		);
	}

	/**
	 * Transient key for the current user's validation errors.
	 *
	 * @return string
	 */
	public static function errors_transient_key(): string {
		return 'seb_event_errors_' . get_current_user_id();
	}

	/**
	 * Returns a positive integer as a string, or '' for "not configured" (0).
	 *
	 * @param int $value Value.
	 * @return string
	 */
	private static function int_or_empty( int $value ): string {
		return $value > 0 ? (string) $value : '';
	}
}
