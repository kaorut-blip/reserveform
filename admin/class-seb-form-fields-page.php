<?php
/**
 * Admin screen: fields of the booking form.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Booking Events → Booking Form" screen for administrators.
 */
final class SEB_Form_Fields_Page {

	/**
	 * Menu slug.
	 */
	const SLUG = 'seb-form-fields';

	/**
	 * Capability: the "Booking Events" menu is for administrators only.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Form action (admin-post.php) and nonce action.
	 */
	const SAVE_ACTION = 'seb_save_form_fields';

	/**
	 * Hooks the menu, form handler and assets.
	 *
	 * @return void
	 */
	public static function init() {
		// Listed after the Holidays screen.
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 30 );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Adds the screen under "Booking Events".
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_submenu_page(
			SEB_Event_Type::MENU_SLUG,
			__( 'Booking Form', 'simple-event-booking' ),
			__( 'Booking Form', 'simple-event-booking' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Loads the row editor shared with the event edit screen.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( SEB_Event_Type::POST_TYPE . '_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'seb-event-edit', plugins_url( 'admin/css/seb-event-edit.css', SEB_PLUGIN_FILE ), array(), SEB_VERSION );
		wp_enqueue_script( 'seb-event-edit', plugins_url( 'admin/js/seb-event-edit.js', SEB_PLUGIN_FILE ), array(), SEB_VERSION, true );
		SEB_Event_List::enqueue_copy();
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		?>
		<div class="wrap seb-form-fields">
			<h1><?php esc_html_e( 'Booking Form', 'simple-event-booking' ); ?></h1>
			<?php self::render_messages(); ?>
			<div class="notice notice-info inline">
				<p>
					<strong><?php esc_html_e( 'Booking form shortcode', 'simple-event-booking' ); ?></strong>
					<?php echo SEB_Event_List::copy_field( '[seb_booking_form]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copy_field(). ?>
				</p>
				<p><?php esc_html_e( 'Paste this shortcode below the calendar to show the form on the same page. If the form is on a separate page, set the calendar\'s form attribute to that page\'s ID.', 'simple-event-booking' ); ?></p>
			</div>
			<p><?php esc_html_e( 'Choose what customers fill in on the booking form. The number of people is set for each event.', 'simple-event-booking' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
				<?php wp_nonce_field( self::SAVE_ACTION ); ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Order', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Field name', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Choices (one per line)', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Show', 'simple-event-booking' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Required', 'simple-event-booking' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-event-booking' ); ?></span></th>
						</tr>
					</thead>
					<tbody data-seb-rows="field">
						<?php
						foreach ( array_values( SEB_Form_Fields::get_fields() ) as $index => $field ) {
							self::render_row( (string) $index, $field );
						}
						?>
					</tbody>
				</table>
				<p><button type="button" class="button" data-seb-add-row="field"><?php esc_html_e( 'Add field', 'simple-event-booking' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'The name and email address are always shown and required, because confirmation emails need them.', 'simple-event-booking' ); ?></p>
				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'simple-event-booking' ); ?></button></p>
			</form>

			<template id="seb-field-template">
				<?php
				self::render_row(
					'__INDEX__',
					array(
						'key'      => '',
						'type'     => 'text',
						'label'    => '',
						'required' => false,
						'visible'  => true,
						'options'  => array(),
					)
				);
				?>
			</template>
		</div>
		<?php
	}

	/**
	 * Renders one field row.
	 *
	 * @param string               $index Row index.
	 * @param array<string, mixed> $field Field.
	 * @return void
	 */
	private static function render_row( string $index, array $field ) {
		$name     = 'seb_fields[' . $index . ']';
		$built_in = isset( SEB_Form_Fields::built_in()[ $field['key'] ] );
		$locked   = in_array( $field['key'], SEB_Form_Fields::LOCKED, true );
		$types    = self::type_labels();
		?>
		<tr>
			<td class="seb-move">
				<button type="button" class="button button-small" data-seb-move-row="up" aria-label="<?php esc_attr_e( 'Move up', 'simple-event-booking' ); ?>">↑</button>
				<button type="button" class="button button-small" data-seb-move-row="down" aria-label="<?php esc_attr_e( 'Move down', 'simple-event-booking' ); ?>">↓</button>
			</td>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[key]" value="<?php echo esc_attr( $field['key'] ); ?>">
				<input type="text" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $field['label'] ); ?>" aria-label="<?php esc_attr_e( 'Field name', 'simple-event-booking' ); ?>">
			</td>
			<?php if ( $built_in ) : ?>
				<td><?php echo esc_html( $types[ $field['type'] ] ); ?></td>
				<td></td>
			<?php else : ?>
				<td>
					<select name="<?php echo esc_attr( $name ); ?>[type]" aria-label="<?php esc_attr_e( 'Type', 'simple-event-booking' ); ?>">
						<?php foreach ( SEB_Form_Fields::CUSTOM_TYPES as $type ) : ?>
							<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $type, $field['type'] ); ?>><?php echo esc_html( $types[ $type ] ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
				<td><textarea name="<?php echo esc_attr( $name ); ?>[options]" rows="2" aria-label="<?php esc_attr_e( 'Choices (one per line)', 'simple-event-booking' ); ?>"><?php echo esc_textarea( implode( "\n", $field['options'] ) ); ?></textarea></td>
			<?php endif; ?>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[visible]" value="1" aria-label="<?php esc_attr_e( 'Show', 'simple-event-booking' ); ?>" <?php checked( $field['visible'] ); ?> <?php disabled( $locked ); ?>></td>
			<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[required]" value="1" aria-label="<?php esc_attr_e( 'Required', 'simple-event-booking' ); ?>" <?php checked( $field['required'] ); ?> <?php disabled( $locked ); ?>></td>
			<td>
				<?php if ( ! $built_in ) : ?>
					<button type="button" class="button-link button-link-delete" data-seb-remove-row><?php esc_html_e( 'Remove', 'simple-event-booking' ); ?></button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Names of the field types.
	 *
	 * @return array<string, string>
	 */
	private static function type_labels(): array {
		return array(
			'text'     => __( 'One line of text', 'simple-event-booking' ),
			'textarea' => __( 'Several lines of text', 'simple-event-booking' ),
			'select'   => __( 'List of choices', 'simple-event-booking' ),
			'checkbox' => __( 'Checkbox', 'simple-event-booking' ),
			'email'    => __( 'Email address', 'simple-event-booking' ),
			'tel'      => __( 'Phone number', 'simple-event-booking' ),
		);
	}

	/**
	 * Renders the result of the last save.
	 *
	 * @return void
	 */
	private static function render_messages() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
		$saved  = isset( $_GET['seb_message'] ) && 'saved' === $_GET['seb_message'];
		$errors = isset( $_GET['seb_errors'] ) ? sanitize_text_field( wp_unslash( $_GET['seb_errors'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The booking form was saved.', 'simple-event-booking' ) . '</p></div>';
		}

		$messages = self::error_messages( $errors );
		if ( array() !== $messages ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Some rows were not saved. Existing fields kept their previous settings.', 'simple-event-booking' ) . '</p><ul>';
			foreach ( $messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		}
	}

	/**
	 * Turns "3-options,5-label" into messages.
	 *
	 * @param string $errors Row numbers and error codes.
	 * @return string[]
	 */
	public static function error_messages( string $errors ): array {
		$texts    = array(
			'label'    => __( 'Enter a field name.', 'simple-event-booking' ),
			'options'  => __( 'Enter at least one choice.', 'simple-event-booking' ),
			'too_many' => __( 'No more fields can be added.', 'simple-event-booking' ),
		);
		$messages = array();

		foreach ( explode( ',', $errors ) as $error ) {
			list( $row, $code ) = array_pad( explode( '-', $error, 2 ), 2, '' );
			if ( ctype_digit( $row ) && isset( $texts[ $code ] ) ) {
				/* translators: 1: row number, 2: reason. */
				$messages[] = sprintf( __( 'Row %1$d: %2$s', 'simple-event-booking' ), (int) $row, $texts[ $code ] );
			}
		}

		return $messages;
	}

	/**
	 * Handles the form: checks permission and nonce, saves, and returns to the screen.
	 *
	 * @return void
	 */
	public static function handle_save() {
		self::verify_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(); fields sanitized in process_save().
		$args = self::process_save( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( $args, admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Stops the request unless the user is an administrator and the nonce is valid.
	 *
	 * @return void
	 */
	public static function verify_request() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change the booking form.', 'simple-event-booking' ), 403 );
		}
		check_admin_referer( self::SAVE_ACTION );
	}

	/**
	 * Saves (unslashed) form data. Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: seb_fields.
	 * @return array<string, string> Query arguments for the redirect.
	 */
	public static function process_save( array $request ): array {
		$result = SEB_Form_Fields::sanitize( is_array( $request['seb_fields'] ?? null ) ? $request['seb_fields'] : array() );
		SEB_Form_Fields::save( $result['fields'] );

		$args = array( 'seb_message' => 'saved' );
		if ( array() !== $result['errors'] ) {
			$errors = array();
			foreach ( $result['errors'] as $row => $code ) {
				$errors[] = $row . '-' . $code;
			}
			$args['seb_errors'] = implode( ',', $errors );
		}

		return $args;
	}
}
