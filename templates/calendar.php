<?php
/**
 * Booking calendar. To customize it, copy this file to `simple-event-booking/calendar.php` in your theme.
 *
 * The dates are filled in by public/js/seb-calendar.js. Keep the data-seb-* attributes.
 *
 * @package Simple_Event_Booking
 *
 * @var array<string, mixed> $args `weekdays` (short names keyed by weekday) and `config` (data for the script).
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="seb-calendar" data-seb-calendar="<?php echo esc_attr( wp_json_encode( $args['config'] ) ); ?>" aria-busy="true">
	<div class="seb-calendar-nav">
		<button type="button" class="seb-calendar-button" data-seb-prev disabled><?php esc_html_e( '&laquo; Previous month', 'simple-event-booking' ); ?></button>
		<p class="seb-calendar-month" data-seb-month aria-live="polite"></p>
		<button type="button" class="seb-calendar-button" data-seb-next disabled><?php esc_html_e( 'Next month &raquo;', 'simple-event-booking' ); ?></button>
	</div>

	<ul class="seb-calendar-events" data-seb-events></ul>

	<div class="seb-calendar-weekdays" aria-hidden="true">
		<?php foreach ( $args['weekdays'] as $seb_day => $seb_name ) : ?>
			<span class="seb-weekday-<?php echo esc_attr( (string) $seb_day ); ?>"><?php echo esc_html( $seb_name ); ?></span>
		<?php endforeach; ?>
	</div>
	<ol class="seb-calendar-days" data-seb-days></ol>

	<p class="seb-calendar-message" data-seb-message role="status" hidden></p>
	<noscript><p><?php esc_html_e( 'Please turn on JavaScript to see the booking calendar.', 'simple-event-booking' ); ?></p></noscript>

	<ul class="seb-calendar-legend">
		<li><span aria-hidden="true">○</span> <?php esc_html_e( 'Available', 'simple-event-booking' ); ?></li>
		<li><span aria-hidden="true">△</span> <?php esc_html_e( 'Few seats left', 'simple-event-booking' ); ?></li>
		<li><span aria-hidden="true">×</span> <?php esc_html_e( 'Full', 'simple-event-booking' ); ?></li>
		<li><span aria-hidden="true">－</span> <?php esc_html_e( 'Closed or past the booking deadline', 'simple-event-booking' ); ?></li>
	</ul>
</div>
