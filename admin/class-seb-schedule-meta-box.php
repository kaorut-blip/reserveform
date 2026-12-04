<?php
/**
 * Event edit screen: schedule rules and per-date overrides.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows and saves the schedule (rules and overrides) of an event.
 */
final class SEB_Schedule_Meta_Box {

	/**
	 * Nonce action.
	 */
	const NONCE_ACTION = 'seb_save_event_schedule';

	/**
	 * Nonce field name.
	 */
	const NONCE_NAME = 'seb_event_schedule_nonce';

	/**
	 * Hooks the meta box, saving and notices.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'add_meta_boxes_' . SEB_Event_Type::POST_TYPE, array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_' . SEB_Event_Type::POST_TYPE, array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
	}

	/**
	 * Registers the meta box.
	 *
	 * @return void
	 */
	public static function add_meta_box() {
		add_meta_box(
			'seb-event-schedule',
			__( 'Schedule', 'simple-event-booking' ),
			array( __CLASS__, 'render' ),
			SEB_Event_Type::POST_TYPE,
			'normal',
			'default'
		);
	}

	/**
	 * Renders the meta box.
	 *
	 * @param WP_Post $post Event being edited.
	 * @return void
	 */
	public static function render( $post ) {
		$rules = SEB_Rules::get_rules( $post->ID );
		if ( array() === $rules ) {
			$rules = array( null );
		}
		$overrides = SEB_Rules::get_overrides( $post->ID, wp_date( 'Y-m-d' ) );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<div class="seb-schedule">
			<h3><?php esc_html_e( 'Rules', 'simple-event-booking' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Start times for each day of the week. Leave the dates empty for no limit. If several rules match a date, the one with the shortest period is used.', 'simple-event-booking' ); ?>
			</p>
			<table class="widefat striped seb-rules">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Period', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Days', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Start times', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Capacity', 'simple-event-booking' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-event-booking' ); ?></span></th>
					</tr>
				</thead>
				<tbody data-seb-rows="rule">
					<?php
					foreach ( array_values( $rules ) as $index => $rule ) {
						self::render_rule_row( (string) $index, $rule );
					}
					?>
				</tbody>
			</table>
			<p><button type="button" class="button" data-seb-add-row="rule"><?php esc_html_e( 'Add rule', 'simple-event-booking' ); ?></button></p>
			<template id="seb-rule-template"><?php self::render_rule_row( '__INDEX__', null ); ?></template>

			<h3><?php esc_html_e( 'Changes for specific dates', 'simple-event-booking' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Add an extra session or stop a session on one date. Only today and later are shown.', 'simple-event-booking' ); ?>
			</p>
			<table class="widefat striped seb-overrides">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Date', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Start time', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Change', 'simple-event-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Capacity', 'simple-event-booking' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-event-booking' ); ?></span></th>
					</tr>
				</thead>
				<tbody data-seb-rows="override">
					<?php
					foreach ( array_values( $overrides ) as $index => $override ) {
						self::render_override_row( (string) $index, $override );
					}
					?>
				</tbody>
			</table>
			<p><button type="button" class="button" data-seb-add-row="override"><?php esc_html_e( 'Add change', 'simple-event-booking' ); ?></button></p>
			<template id="seb-override-template"><?php self::render_override_row( '__INDEX__', null ); ?></template>
		</div>
		<?php
	}

	/**
	 * Renders one rule row.
	 *
	 * @param string                    $index Row index, or `__INDEX__` in the template.
	 * @param array<string, mixed>|null $rule  Saved rule, or null for an empty row.
	 * @return void
	 */
	private static function render_rule_row( string $index, ?array $rule ) {
		$name     = 'seb_rules[' . $index . ']';
		$weekdays = $rule ? SEB_Schedule::parse_weekdays( (string) $rule['weekdays'] ) : array();
		$times    = $rule ? implode( ', ', SEB_Schedule::parse_times( (string) $rule['start_times'] ) ) : '';
		?>
		<tr>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name . '[id]' ); ?>" value="<?php echo esc_attr( $rule ? (string) $rule['id'] : '' ); ?>">
				<input type="date" name="<?php echo esc_attr( $name . '[start_date]' ); ?>" value="<?php echo esc_attr( (string) ( $rule['start_date'] ?? '' ) ); ?>" aria-label="<?php esc_attr_e( 'From', 'simple-event-booking' ); ?>">
				<span aria-hidden="true">&ndash;</span>
				<input type="date" name="<?php echo esc_attr( $name . '[end_date]' ); ?>" value="<?php echo esc_attr( (string) ( $rule['end_date'] ?? '' ) ); ?>" aria-label="<?php esc_attr_e( 'To', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<fieldset class="seb-weekdays">
					<legend class="screen-reader-text"><?php esc_html_e( 'Days', 'simple-event-booking' ); ?></legend>
					<?php foreach ( self::day_labels() as $code => $label ) : ?>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name . '[weekdays][]' ); ?>" value="<?php echo esc_attr( (string) $code ); ?>" <?php checked( in_array( $code, $weekdays, true ) ); ?>>
							<?php echo esc_html( $label ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
			</td>
			<td>
				<input type="text" name="<?php echo esc_attr( $name . '[start_times]' ); ?>" value="<?php echo esc_attr( $times ); ?>" placeholder="11:00, 14:00" aria-label="<?php esc_attr_e( 'Start times', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<input type="number" class="small-text" min="1" step="1" name="<?php echo esc_attr( $name . '[capacity]' ); ?>" value="<?php echo esc_attr( (string) ( $rule['capacity'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Standard', 'simple-event-booking' ); ?>" aria-label="<?php esc_attr_e( 'Capacity', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<button type="button" class="button-link button-link-delete" data-seb-remove-row><?php esc_html_e( 'Remove', 'simple-event-booking' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders one override row.
	 *
	 * @param string                    $index    Row index, or `__INDEX__` in the template.
	 * @param array<string, mixed>|null $override Saved override, or null for an empty row.
	 * @return void
	 */
	private static function render_override_row( string $index, ?array $override ) {
		$name   = 'seb_overrides[' . $index . ']';
		$time   = $override ? (string) SEB_Schedule::normalize_time( (string) $override['start_time'] ) : '';
		$status = $override ? (string) $override['status'] : 'add';
		?>
		<tr>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name . '[id]' ); ?>" value="<?php echo esc_attr( $override ? (string) $override['id'] : '' ); ?>">
				<input type="date" name="<?php echo esc_attr( $name . '[event_date]' ); ?>" value="<?php echo esc_attr( (string) ( $override['event_date'] ?? '' ) ); ?>" aria-label="<?php esc_attr_e( 'Date', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<input type="time" name="<?php echo esc_attr( $name . '[start_time]' ); ?>" value="<?php echo esc_attr( $time ); ?>" aria-label="<?php esc_attr_e( 'Start time', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<select name="<?php echo esc_attr( $name . '[status]' ); ?>" aria-label="<?php esc_attr_e( 'Change', 'simple-event-booking' ); ?>">
					<option value="add" <?php selected( $status, 'add' ); ?>><?php esc_html_e( 'Add session', 'simple-event-booking' ); ?></option>
					<option value="stop" <?php selected( $status, 'stop' ); ?>><?php esc_html_e( 'Stop session', 'simple-event-booking' ); ?></option>
				</select>
			</td>
			<td>
				<input type="number" class="small-text" min="1" step="1" name="<?php echo esc_attr( $name . '[capacity]' ); ?>" value="<?php echo esc_attr( (string) ( $override['capacity'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Standard', 'simple-event-booking' ); ?>" aria-label="<?php esc_attr_e( 'Capacity (added sessions only)', 'simple-event-booking' ); ?>">
			</td>
			<td>
				<button type="button" class="button-link button-link-delete" data-seb-remove-row><?php esc_html_e( 'Remove', 'simple-event-booking' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Day checkbox labels: localized weekday abbreviations (Mon-Sun) and "Holiday".
	 *
	 * @return array<int, string> Labels keyed by day code (1 = Monday ... 7 = Sunday, 8 = holiday).
	 */
	public static function day_labels(): array {
		global $wp_locale;

		$labels = array();
		for ( $code = 1; $code <= 7; $code++ ) {
			$labels[ $code ] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $code % 7 ) );
		}
		$labels[ SEB_Schedule::HOLIDAY ] = __( 'Holiday', 'simple-event-booking' );

		return $labels;
	}

	/**
	 * Saves rules and overrides. Invalid rows are skipped and reported.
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

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated row by row in SEB_Rules.
		$rules = ( isset( $_POST['seb_rules'] ) && is_array( $_POST['seb_rules'] ) ) ? wp_unslash( $_POST['seb_rules'] ) : array();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated row by row in SEB_Rules.
		$overrides = ( isset( $_POST['seb_overrides'] ) && is_array( $_POST['seb_overrides'] ) ) ? wp_unslash( $_POST['seb_overrides'] ) : array();

		$errors = array();
		foreach ( SEB_Rules::save_rules( (int) $post_id, $rules ) as $error ) {
			$errors[] = array( 'type' => 'rule' ) + $error;
		}
		foreach ( SEB_Rules::save_overrides( (int) $post_id, $overrides ) as $error ) {
			$errors[] = array( 'type' => 'override' ) + $error;
		}

		if ( array() === $errors ) {
			SEB_Transients::delete( self::errors_transient_key() );
		} else {
			SEB_Transients::set( self::errors_transient_key(), $errors, MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Shows the rows that could not be saved.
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
		?>
		<div class="notice notice-error">
			<p><?php esc_html_e( 'Some schedule rows were not saved. Existing rows kept their previous values.', 'simple-event-booking' ); ?></p>
			<ul>
				<?php foreach ( $errors as $error ) : ?>
					<li><?php echo esc_html( self::error_message( $error ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Message for one row error.
	 *
	 * @param array{type: string, row: int, code: string} $error Error.
	 * @return string
	 */
	public static function error_message( array $error ): string {
		$reasons = array(
			'weekdays' => __( 'Choose at least one day.', 'simple-event-booking' ),
			'times'    => __( 'Enter start times like 11:00, 14:00.', 'simple-event-booking' ),
			'dates'    => __( 'Enter valid dates. The start date must not be after the end date.', 'simple-event-booking' ),
			'date'     => __( 'Enter a valid date.', 'simple-event-booking' ),
			'time'     => __( 'Enter a valid start time.', 'simple-event-booking' ),
			'status'   => __( 'Choose whether to add or stop the session.', 'simple-event-booking' ),
			'capacity' => __( 'Capacity must be a whole number of 1 or more, or empty.', 'simple-event-booking' ),
		);

		$reason = $reasons[ $error['code'] ] ?? __( 'Invalid value.', 'simple-event-booking' );

		if ( 'rule' === $error['type'] ) {
			/* translators: 1: row number, 2: reason */
			return sprintf( __( 'Rule row %1$d: %2$s', 'simple-event-booking' ), $error['row'], $reason );
		}

		/* translators: 1: row number, 2: reason */
		return sprintf( __( 'Date change row %1$d: %2$s', 'simple-event-booking' ), $error['row'], $reason );
	}

	/**
	 * Transient key for the current user's row errors.
	 *
	 * @return string
	 */
	public static function errors_transient_key(): string {
		return 'seb_schedule_errors_' . get_current_user_id();
	}
}
