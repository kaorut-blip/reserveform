<?php
/**
 * Admin screen: settings.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Booking Events → Settings" screen for administrators: shop details, mail sender and mail templates.
 */
final class SEB_Settings_Page {

	/**
	 * Menu slug.
	 */
	const SLUG = 'seb-settings';

	/**
	 * Capability: the "Booking Events" menu is for administrators only.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Form action (admin-post.php) and nonce action.
	 */
	const SAVE_ACTION = 'seb_save_settings';

	/**
	 * Hooks the menu and form handler.
	 *
	 * @return void
	 */
	public static function init() {
		// Listed after the Booking Form screen.
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 40 );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Adds the screen under "Booking Events".
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_submenu_page(
			SEB_Event_Type::MENU_SLUG,
			__( 'Settings', 'simple-event-booking' ),
			__( 'Settings', 'simple-event-booking' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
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

		$values    = self::form_values();
		$settings  = $values['settings'];
		$templates = $values['templates'];
		?>
		<div class="wrap seb-settings">
			<h1><?php esc_html_e( 'Settings', 'simple-event-booking' ); ?></h1>
			<?php self::render_messages(); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
				<?php wp_nonce_field( self::SAVE_ACTION ); ?>

				<h2><?php esc_html_e( 'Shop', 'simple-event-booking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="seb-shop-name"><?php esc_html_e( 'Shop name', 'simple-event-booking' ); ?></label></th>
						<td>
							<input type="text" id="seb-shop-name" name="seb_settings[shop_name]" class="regular-text" value="<?php echo esc_attr( $settings['shop_name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Used in emails. If empty, the site title is used.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="seb-shop-phone"><?php esc_html_e( 'Shop phone number', 'simple-event-booking' ); ?></label></th>
						<td>
							<input type="tel" id="seb-shop-phone" name="seb_settings[shop_phone]" class="regular-text" value="<?php echo esc_attr( $settings['shop_phone'] ); ?>" required>
							<p class="description"><?php esc_html_e( 'Required. Customers call this number to cancel, so it is written in the confirmation email.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Sending emails', 'simple-event-booking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="seb-from-name"><?php esc_html_e( 'Sender name', 'simple-event-booking' ); ?></label></th>
						<td><input type="text" id="seb-from-name" name="seb_settings[from_name]" class="regular-text" value="<?php echo esc_attr( $settings['from_name'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="seb-from-email"><?php esc_html_e( 'Sender email address', 'simple-event-booking' ); ?></label></th>
						<td>
							<input type="email" id="seb-from-email" name="seb_settings[from_email]" class="regular-text" value="<?php echo esc_attr( $settings['from_email'] ); ?>">
							<p class="description"><?php esc_html_e( 'If empty, the WordPress default is used. An SMTP plugin may replace the sender.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="seb-notify-to"><?php esc_html_e( 'New booking notifications to', 'simple-event-booking' ); ?></label></th>
						<td>
							<textarea id="seb-notify-to" name="seb_settings[notify_to]" class="regular-text" rows="3"><?php echo esc_textarea( $settings['notify_to'] ); ?></textarea>
							<p class="description">
								<?php
								printf(
									/* translators: 1: most addresses, 2: administration email address. */
									esc_html__( 'One email address per line, up to %1$d. If empty, notifications go to %2$s.', 'simple-event-booking' ),
									(int) SEB_Settings::MAX_NOTIFY,
									esc_html( (string) get_option( 'admin_email' ) )
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Pending bookings', 'simple-event-booking' ); ?></th>
						<td>
							<input type="hidden" name="seb_settings[pending_notice]" value="0">
							<label>
								<input type="checkbox" name="seb_settings[pending_notice]" value="1" <?php checked( '1', $settings['pending_notice'] ); ?>>
								<?php esc_html_e( 'Notify again when a booking is still pending 24 hours after it was received', 'simple-event-booking' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Sent once per booking to the addresses above. WordPress checks every hour when someone visits the site, so on a quiet site the email can be late. To make it reliable, ask your server administrator to run wp-cron.php regularly.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Reminder the day before', 'simple-event-booking' ); ?></th>
						<td>
							<input type="hidden" name="seb_settings[reminder]" value="0">
							<label>
								<input type="checkbox" name="seb_settings[reminder]" value="1" <?php checked( '1', $settings['reminder'] ); ?>>
								<?php esc_html_e( 'Send a reminder to customers with confirmed bookings the day before the event', 'simple-event-booking' ); ?>
							</label>
							<p>
								<label for="seb-reminder-hour"><?php esc_html_e( 'Send from', 'simple-event-booking' ); ?></label>
								<select id="seb-reminder-hour" name="seb_settings[reminder_hour]">
									<?php for ( $hour = 0; $hour <= 23; $hour++ ) : ?>
										<option value="<?php echo esc_attr( (string) $hour ); ?>" <?php selected( (string) $hour, $settings['reminder_hour'] ); ?>><?php echo esc_html( sprintf( '%02d:00', $hour ) ); ?></option>
									<?php endfor; ?>
								</select>
							</p>
							<p class="description"><?php esc_html_e( 'Sent once per booking, from this time on the day before the event. Bookings confirmed after this time do not get it, as the customer has just had the confirmation. Like the notice above, the email can be up to about an hour late, or later on a quiet site.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Calendar', 'simple-event-booking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="seb-few-seats"><?php esc_html_e( '"Few seats left" at', 'simple-event-booking' ); ?></label></th>
						<td>
							<input type="number" id="seb-few-seats" name="seb_settings[few_seats]" class="small-text" min="1" max="99" value="<?php echo esc_attr( $settings['few_seats'] ); ?>">
							<?php esc_html_e( 'seats or fewer', 'simple-event-booking' ); ?>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Spam protection (Cloudflare Turnstile)', 'simple-event-booking' ); ?></h2>
				<p>
					<?php esc_html_e( 'Optional. Create a Turnstile widget in the Cloudflare dashboard and enter its keys. The booking form then shows a check that the visitor is not a program, and the browser connects to Cloudflare. Consider mentioning this in your privacy policy.', 'simple-event-booking' ); ?>
				</p>
				<p>
					<strong>
						<?php echo SEB_Settings::turnstile_enabled() ? esc_html__( 'Status: on', 'simple-event-booking' ) : esc_html__( 'Status: off (both keys are needed)', 'simple-event-booking' ); ?>
					</strong>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="seb-turnstile-site-key"><?php esc_html_e( 'Site key', 'simple-event-booking' ); ?></label></th>
						<td><input type="text" id="seb-turnstile-site-key" name="seb_settings[turnstile_site_key]" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( $settings['turnstile_site_key'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="seb-turnstile-secret-key"><?php esc_html_e( 'Secret key', 'simple-event-booking' ); ?></label></th>
						<td>
							<?php $seb_has_secret = '' !== SEB_Settings::get()['turnstile_secret_key']; ?>
							<input type="password" id="seb-turnstile-secret-key" name="seb_settings[turnstile_secret_key]" class="regular-text code" autocomplete="new-password" value="" placeholder="<?php echo esc_attr( $seb_has_secret ? __( 'Saved (enter only to change it)', 'simple-event-booking' ) : '' ); ?>">
							<p class="description"><?php esc_html_e( 'The saved secret key is not shown.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
					<?php if ( $seb_has_secret || '' !== $settings['turnstile_site_key'] ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Turn off', 'simple-event-booking' ); ?></th>
							<td><label><input type="checkbox" name="seb_settings[turnstile_clear]" value="1"> <?php esc_html_e( 'Stop using Turnstile and delete both keys', 'simple-event-booking' ); ?></label></td>
						</tr>
					<?php endif; ?>
				</table>

				<h2><?php esc_html_e( 'Email templates', 'simple-event-booking' ); ?></h2>
				<p><?php esc_html_e( 'These words in braces are replaced with the booking details. To go back to the initial wording, empty both the subject and the body and save.', 'simple-event-booking' ); ?></p>
				<table class="widefat striped seb-placeholders">
					<tbody>
						<?php foreach ( SEB_Mailer::placeholder_descriptions() as $key => $description ) : ?>
							<tr>
								<td><code><?php echo esc_html( SEB_Mailer::tag( $key ) ); ?></code></td>
								<td><?php echo esc_html( $description ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php foreach ( SEB_Mailer::type_labels() as $type => $label ) : ?>
					<h3><?php echo esc_html( $label ); ?></h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="seb-<?php echo esc_attr( $type ); ?>-subject"><?php esc_html_e( 'Subject', 'simple-event-booking' ); ?></label></th>
							<td><input type="text" id="seb-<?php echo esc_attr( $type ); ?>-subject" name="seb_templates[<?php echo esc_attr( $type ); ?>][subject]" class="large-text" value="<?php echo esc_attr( $templates[ $type ]['subject'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><label for="seb-<?php echo esc_attr( $type ); ?>-body"><?php esc_html_e( 'Body', 'simple-event-booking' ); ?></label></th>
							<td>
								<textarea id="seb-<?php echo esc_attr( $type ); ?>-body" name="seb_templates[<?php echo esc_attr( $type ); ?>][body]" class="large-text" rows="14"><?php echo esc_textarea( $templates[ $type ]['body'] ); ?></textarea>
								<?php if ( 'approved' === $type ) : ?>
									<p class="description">
										<?php
										printf(
											/* translators: %s: placeholder for the shop phone number. */
											esc_html__( 'Must include %s, so customers know whom to call to cancel.', 'simple-event-booking' ),
											'<code>' . esc_html( SEB_Mailer::tag( 'shop_phone' ) ) . '</code>'
										);
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
				<?php endforeach; ?>

				<h2><?php esc_html_e( 'Keeping personal data', 'simple-event-booking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Anonymizing', 'simple-event-booking' ); ?></th>
						<td>
							<input type="hidden" name="seb_settings[retention_enabled]" value="0">
							<label>
								<input type="checkbox" name="seb_settings[retention_enabled]" value="1" <?php checked( '1', $settings['retention_enabled'] ); ?>>
								<?php esc_html_e( 'Anonymize the personal data of bookings automatically when the retention period after the event has passed', 'simple-event-booking' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="seb-retention-months"><?php esc_html_e( 'Retention period', 'simple-event-booking' ); ?></label></th>
						<td>
							<?php
							printf(
								/* translators: %s: number field. */
								esc_html__( '%s months after the event', 'simple-event-booking' ),
								'<input type="number" id="seb-retention-months" name="seb_settings[retention_months]" min="1" max="' . esc_attr( (string) SEB_Privacy::MAX_MONTHS ) . '" step="1" class="small-text" value="' . esc_attr( $settings['retention_months'] ) . '">'
							);
							?>
							<p class="description"><?php esc_html_e( 'Names, readings, email addresses, phone numbers, notes, other answers, and the addresses, messages and errors in the sent email records are removed, and cannot be restored. The booking number, event, date and time, people and status are kept, so the counts do not change. Anonymized bookings get no emails and cannot be changed.', 'simple-event-booking' ); ?></p>
							<p class="description seb-retention-status"><?php echo esc_html( self::retention_status() ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Deleting the plugin', 'simple-event-booking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Data', 'simple-event-booking' ); ?></th>
						<td>
							<input type="hidden" name="seb_settings[delete_on_uninstall]" value="0">
							<label>
								<input type="checkbox" name="seb_settings[delete_on_uninstall]" value="1" <?php checked( '1', $settings['delete_on_uninstall'] ); ?>>
								<?php esc_html_e( 'Delete all data of this plugin when the plugin is deleted', 'simple-event-booking' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Bookings, sent email records, events, schedules, closures, holidays, settings and email templates are deleted and cannot be restored. Booking staff accounts are kept: they lose the booking staff role, users with no other role become subscribers, and users with other roles keep those roles. Deactivating the plugin deletes nothing. When this is off, the data is kept, and installing the plugin again brings it back.', 'simple-event-booking' ); ?></p>
						</td>
					</tr>
				</table>

				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'simple-event-booking' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Which bookings the saved retention setting applies to now, and when.
	 *
	 * @param DateTimeImmutable|null $now Current time (for tests).
	 * @return string
	 */
	public static function retention_status( ?DateTimeImmutable $now = null ): string {
		$saved  = SEB_Settings::get();
		$cutoff = SEB_Privacy::cutoff( $saved['retention_months'], $now );
		$count  = SEB_Privacy::expired( $cutoff, 0 );
		$date   = mysql2date( (string) get_option( 'date_format' ), $cutoff );

		if ( $saved['retention_enabled'] ) {
			return sprintf(
				/* translators: 1: number of bookings, 2: date, 3: most bookings in one run. */
				_n(
					'With the saved period, %1$d booking held before %2$s is still to be anonymized. The hourly task anonymizes up to %3$d bookings at a time.',
					'With the saved period, %1$d bookings held before %2$s are still to be anonymized. The hourly task anonymizes up to %3$d bookings at a time.',
					$count,
					'simple-event-booking'
				),
				$count,
				$date,
				SEB_Privacy::BATCH
			);
		}

		return sprintf(
			/* translators: 1: number of bookings, 2: date, 3: most bookings in one run. */
			_n(
				'Off. If it is turned on with the saved period, %1$d booking held before %2$s is anonymized, starting from the next hourly task (up to %3$d bookings at a time).',
				'Off. If it is turned on with the saved period, %1$d bookings held before %2$s are anonymized, starting from the next hourly task (up to %3$d bookings at a time).',
				$count,
				'simple-event-booking'
			),
			$count,
			$date,
			SEB_Privacy::BATCH
		);
	}

	/**
	 * Values to show in the form: the saved ones, or after a failed save, what the user typed.
	 *
	 * @return array{settings: array<string, string>, templates: array<string, array{subject: string, body: string}>}
	 */
	public static function form_values(): array {
		$saved  = SEB_Settings::get();
		$values = array(
			'settings'  => array(
				'shop_name'           => $saved['shop_name'],
				'shop_phone'          => $saved['shop_phone'],
				'from_name'           => $saved['from_name'],
				'from_email'          => $saved['from_email'],
				'notify_to'           => implode( "\n", $saved['notify_to'] ),
				'pending_notice'      => $saved['pending_notice'] ? '1' : '',
				'reminder'            => $saved['reminder'] ? '1' : '',
				'reminder_hour'       => (string) $saved['reminder_hour'],
				'delete_on_uninstall' => $saved['delete_on_uninstall'] ? '1' : '',
				'retention_enabled'   => $saved['retention_enabled'] ? '1' : '',
				'retention_months'    => (string) $saved['retention_months'],
				'few_seats'           => (string) SEB_Settings::few_seats(),
				'turnstile_site_key'  => $saved['turnstile_site_key'],
			),
			'templates' => SEB_Mailer::get_templates(),
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
		if ( isset( $_GET['seb_errors'] ) ) {
			$draft = get_transient( self::draft_key() );
			SEB_Transients::delete( self::draft_key() );
			if ( is_array( $draft ) ) {
				$values = array_replace_recursive( $values, $draft );
			}
		}

		return $values;
	}

	/**
	 * Name of the transient with what the current user typed before a failed save.
	 *
	 * @return string
	 */
	private static function draft_key(): string {
		return 'seb_settings_draft_' . get_current_user_id();
	}

	/**
	 * What the user typed, cleaned for showing it again in the form.
	 *
	 * @param array<string, mixed> $request Form data: seb_settings and seb_templates.
	 * @return array{settings: array<string, string>, templates: array<string, array{subject: string, body: string}>}
	 */
	private static function draft( array $request ): array {
		$settings  = is_array( $request['seb_settings'] ?? null ) ? $request['seb_settings'] : array();
		$templates = is_array( $request['seb_templates'] ?? null ) ? $request['seb_templates'] : array();
		$draft     = array(
			'settings'  => array(),
			'templates' => array(),
		);

		foreach ( array( 'shop_name', 'shop_phone', 'from_name', 'from_email', 'few_seats', 'reminder_hour', 'turnstile_site_key', 'retention_months' ) as $key ) {
			$draft['settings'][ $key ] = sanitize_text_field( (string) ( $settings[ $key ] ?? '' ) );
		}
		$draft['settings']['notify_to'] = sanitize_textarea_field( (string) ( $settings['notify_to'] ?? '' ) );
		foreach ( array( 'pending_notice', 'reminder', 'delete_on_uninstall', 'retention_enabled' ) as $key ) {
			$draft['settings'][ $key ] = '1' === (string) ( $settings[ $key ] ?? '' ) ? '1' : '';
		}

		foreach ( SEB_Mailer::TYPES as $type ) {
			if ( is_array( $templates[ $type ] ?? null ) ) {
				$draft['templates'][ $type ] = array(
					'subject' => sanitize_text_field( (string) ( $templates[ $type ]['subject'] ?? '' ) ),
					'body'    => sanitize_textarea_field( (string) ( $templates[ $type ]['body'] ?? '' ) ),
				);
			}
		}

		return $draft;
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

		$messages = self::error_messages( $errors );
		if ( $saved && array() === $messages ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The settings were saved.', 'simple-event-booking' ) . '</p></div>';
		}
		if ( array() !== $messages ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Some items were not saved. Fix them below and save again.', 'simple-event-booking' ) . '</p><ul>';
			foreach ( $messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		} elseif ( '' === SEB_Settings::get()['shop_phone'] ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Enter the shop phone number. It is written in the confirmation email.', 'simple-event-booking' ) . '</p></div>';
		}
	}

	/**
	 * Turns "shop_phone,approved-phone" into messages.
	 *
	 * @param string $errors Error codes.
	 * @return string[]
	 */
	public static function error_messages( string $errors ): array {
		$texts    = array(
			'shop_name'            => __( 'Use up to 100 characters for the shop name.', 'simple-event-booking' ),
			'shop_phone'           => __( 'Enter the shop phone number, up to 100 characters.', 'simple-event-booking' ),
			'from_name'            => __( 'Use up to 100 characters for the sender name.', 'simple-event-booking' ),
			'from_email'           => __( 'Enter a valid sender email address.', 'simple-event-booking' ),
			/* translators: %d: most addresses. */
			'notify_to'            => sprintf( __( 'Enter valid email addresses for notifications, up to %d.', 'simple-event-booking' ), SEB_Settings::MAX_NOTIFY ),
			'few_seats'            => __( 'Enter a number from 1 to 99 for "few seats left".', 'simple-event-booking' ),
			/* translators: %d: most months. */
			'retention_months'     => sprintf( __( 'Enter a retention period from 1 to %d months.', 'simple-event-booking' ), SEB_Privacy::MAX_MONTHS ),
			'turnstile_site_key'   => __( 'Enter the Turnstile site key as shown by Cloudflare (letters, numbers, "-" and "_").', 'simple-event-booking' ),
			'turnstile_secret_key' => __( 'Enter the Turnstile secret key as shown by Cloudflare (letters, numbers, "-" and "_").', 'simple-event-booking' ),
		);
		$reasons  = array(
			/* translators: %d: most characters. */
			'subject' => sprintf( __( 'Enter a subject of up to %d characters.', 'simple-event-booking' ), SEB_Mailer::MAX_SUBJECT ),
			/* translators: %s: most characters. */
			'body'    => sprintf( __( 'Enter a body of up to %s characters.', 'simple-event-booking' ), number_format_i18n( SEB_Mailer::MAX_BODY ) ),
			/* translators: %s: placeholder for the shop phone number. */
			'phone'   => sprintf( __( 'Include %s in the body, so customers know whom to call to cancel.', 'simple-event-booking' ), SEB_Mailer::tag( 'shop_phone' ) ),
		);
		$labels   = SEB_Mailer::type_labels();
		$messages = array();

		foreach ( explode( ',', $errors ) as $error ) {
			if ( isset( $texts[ $error ] ) ) {
				$messages[] = $texts[ $error ];
				continue;
			}

			list( $type, $reason ) = array_pad( explode( '-', $error, 2 ), 2, '' );
			if ( isset( $labels[ $type ], $reasons[ $reason ] ) ) {
				/* translators: 1: kind of email, 2: reason. */
				$messages[] = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $labels[ $type ], $reasons[ $reason ] );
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
			wp_die( esc_html__( 'Sorry, you are not allowed to change the settings.', 'simple-event-booking' ), 403 );
		}
		check_admin_referer( self::SAVE_ACTION );
	}

	/**
	 * Saves (unslashed) form data. Permission and nonce must already be checked.
	 *
	 * @param array<string, mixed> $request Form data: seb_settings and seb_templates.
	 * @return array<string, string> Query arguments for the redirect.
	 */
	public static function process_save( array $request ): array {
		$settings  = SEB_Settings::sanitize( is_array( $request['seb_settings'] ?? null ) ? $request['seb_settings'] : array() );
		$templates = SEB_Mailer::sanitize_templates( is_array( $request['seb_templates'] ?? null ) ? $request['seb_templates'] : array() );
		SEB_Settings::save( $settings['values'] );
		SEB_Mailer::save_templates( $templates['templates'] );

		$args   = array( 'seb_message' => 'saved' );
		$errors = array_merge( $settings['errors'], $templates['errors'] );
		if ( array() !== $errors ) {
			$args['seb_errors'] = implode( ',', $errors );
			// Show what was typed again, so nothing has to be written twice.
			SEB_Transients::set( self::draft_key(), self::draft( $request ), 10 * MINUTE_IN_SECONDS );
		}

		return $args;
	}
}
