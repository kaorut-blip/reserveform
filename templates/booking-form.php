<?php
/**
 * Booking form. To customize it, copy this file to `simple-event-booking/booking-form.php` in your theme.
 *
 * The steps (input, confirmation, done) are switched by public/js/seb-booking.js. Keep the data-seb-* attributes.
 *
 * @package Simple_Event_Booking
 *
 * @var array<string, mixed> $args `event` (WP_Post), `settings`, `datetime`, `remaining`, `fields`,
 *                                 `turnstile` (Cloudflare Turnstile site key, or empty) and `config` (data for the script).
 */

defined( 'ABSPATH' ) || exit;

$seb_settings     = $args['settings'];
$seb_autocomplete = array(
	'name'  => 'name',
	'email' => 'email',
	'phone' => 'tel',
);
?>
<section class="seb-booking" id="seb-booking" data-seb-booking="<?php echo esc_attr( wp_json_encode( $args['config'] ) ); ?>">
	<h2><?php echo esc_html( get_the_title( $args['event'] ) ); ?></h2>
	<p class="seb-booking-datetime">
		<strong><?php echo esc_html( $args['datetime'] ); ?></strong>
		<?php
		/* translators: %d: number of seats. */
		echo esc_html( sprintf( _n( '(%d seat left)', '(%d seats left)', $args['remaining'], 'simple-event-booking' ), $args['remaining'] ) );
		?>
	</p>
	<p class="seb-booking-message" data-seb-message role="alert" hidden></p>

	<form data-seb-step="input">
		<?php echo get_the_post_thumbnail( $args['event'], 'large' ); ?>
		<?php echo wp_kses_post( wpautop( $args['event']->post_content ) ); ?>
		<?php if ( '' !== $seb_settings['duration'] ) : ?>
			<p><?php esc_html_e( 'Duration', 'simple-event-booking' ); ?>: <?php echo esc_html( $seb_settings['duration'] ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $seb_settings['notes'] ) : ?>
			<div class="seb-booking-notes">
				<strong><?php esc_html_e( 'Notes', 'simple-event-booking' ); ?></strong><br>
				<?php echo nl2br( esc_html( $seb_settings['notes'] ) ); ?>
			</div>
		<?php endif; ?>

		<fieldset class="seb-field">
			<legend><?php esc_html_e( 'Number of people', 'simple-event-booking' ); ?> <span class="seb-required"><?php esc_html_e( 'Required', 'simple-event-booking' ); ?></span></legend>
			<?php foreach ( $seb_settings['categories'] as $seb_category ) : ?>
				<label class="seb-quantity">
					<span><?php echo esc_html( $seb_category['label'] ); ?> (<?php echo esc_html( SEB_Booking::format_price( $seb_category['price'] ) ); ?>)</span>
					<input type="number" min="0" max="<?php echo esc_attr( (string) SEB_Booking::MAX_QUANTITY ); ?>" value="0" inputmode="numeric" data-seb-quantity="<?php echo esc_attr( $seb_category['key'] ); ?>">
				</label>
			<?php endforeach; ?>
			<p class="seb-field-error" data-seb-error="quantities" hidden></p>
		</fieldset>

		<?php foreach ( $args['fields'] as $seb_key => $seb_field ) : ?>
			<?php $seb_id = 'seb-field-' . $seb_key; ?>
			<div class="seb-field">
				<?php if ( 'checkbox' === $seb_field['type'] ) : ?>
					<input type="checkbox" id="<?php echo esc_attr( $seb_id ); ?>" value="1" data-seb-field="<?php echo esc_attr( $seb_key ); ?>" aria-describedby="<?php echo esc_attr( $seb_id ); ?>-error" <?php echo $seb_field['required'] ? 'required' : ''; ?>>
				<?php endif; ?>
				<label for="<?php echo esc_attr( $seb_id ); ?>">
					<?php echo esc_html( $seb_field['label'] ); ?>
					<?php if ( $seb_field['required'] ) : ?>
						<span class="seb-required"><?php esc_html_e( 'Required', 'simple-event-booking' ); ?></span>
					<?php endif; ?>
				</label>
				<?php if ( 'textarea' === $seb_field['type'] ) : ?>
					<textarea id="<?php echo esc_attr( $seb_id ); ?>" rows="4" maxlength="<?php echo esc_attr( (string) SEB_Form_Fields::max_length( $seb_field ) ); ?>" data-seb-field="<?php echo esc_attr( $seb_key ); ?>" aria-describedby="<?php echo esc_attr( $seb_id ); ?>-error" <?php echo $seb_field['required'] ? 'required' : ''; ?>></textarea>
				<?php elseif ( 'select' === $seb_field['type'] ) : ?>
					<select id="<?php echo esc_attr( $seb_id ); ?>" data-seb-field="<?php echo esc_attr( $seb_key ); ?>" aria-describedby="<?php echo esc_attr( $seb_id ); ?>-error" <?php echo $seb_field['required'] ? 'required' : ''; ?>>
						<option value=""><?php esc_html_e( 'Please choose', 'simple-event-booking' ); ?></option>
						<?php foreach ( $seb_field['options'] as $seb_option ) : ?>
							<option value="<?php echo esc_attr( $seb_option ); ?>"><?php echo esc_html( $seb_option ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php elseif ( 'checkbox' !== $seb_field['type'] ) : ?>
					<input type="<?php echo esc_attr( $seb_field['type'] ); ?>" id="<?php echo esc_attr( $seb_id ); ?>" maxlength="<?php echo esc_attr( (string) SEB_Form_Fields::max_length( $seb_field ) ); ?>" autocomplete="<?php echo esc_attr( $seb_autocomplete[ $seb_key ] ?? 'on' ); ?>" data-seb-field="<?php echo esc_attr( $seb_key ); ?>" aria-describedby="<?php echo esc_attr( $seb_id ); ?>-error" <?php echo $seb_field['required'] ? 'required' : ''; ?>>
				<?php endif; ?>
				<?php
				if ( 'agree' === $seb_key ) {
					the_privacy_policy_link( '<span class="seb-privacy">', '</span>' );
				}
				?>
				<p class="seb-field-error" id="<?php echo esc_attr( $seb_id ); ?>-error" data-seb-error="<?php echo esc_attr( $seb_key ); ?>" hidden></p>
			</div>
		<?php endforeach; ?>

		<div class="seb-website" aria-hidden="true">
			<label><?php esc_html_e( 'Leave this field empty', 'simple-event-booking' ); ?> <input type="text" tabindex="-1" autocomplete="off" data-seb-website></label>
		</div>

		<?php if ( '' !== ( $args['turnstile'] ?? '' ) ) : ?>
			<div class="seb-field seb-turnstile">
				<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $args['turnstile'] ); ?>" data-seb-turnstile></div>
				<p class="seb-field-error" data-seb-error="turnstile" hidden></p>
			</div>
		<?php endif; ?>

		<p><button type="submit" class="seb-booking-button"><?php esc_html_e( 'Check your booking', 'simple-event-booking' ); ?></button></p>
		<noscript><p><?php esc_html_e( 'Please turn on JavaScript to book.', 'simple-event-booking' ); ?></p></noscript>
	</form>

	<div data-seb-step="confirm" hidden>
		<h3 tabindex="-1"><?php esc_html_e( 'Please check your booking', 'simple-event-booking' ); ?></h3>
		<dl class="seb-booking-summary" data-seb-summary></dl>
		<p class="seb-booking-actions">
			<button type="button" class="seb-booking-button is-secondary" data-seb-back><?php esc_html_e( 'Go back and edit', 'simple-event-booking' ); ?></button>
			<button type="button" class="seb-booking-button" data-seb-send><?php esc_html_e( 'Send this booking', 'simple-event-booking' ); ?></button>
		</p>
	</div>

	<div data-seb-step="done" hidden>
		<h3 tabindex="-1"><?php esc_html_e( 'We have received your provisional booking.', 'simple-event-booking' ); ?></h3>
		<p><?php esc_html_e( 'We will email you to confirm it.', 'simple-event-booking' ); ?></p>
		<p><?php esc_html_e( 'Booking number', 'simple-event-booking' ); ?>: <strong data-seb-number></strong></p>
	</div>
</section>
