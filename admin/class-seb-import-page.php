<?php
/**
 * Admin screen: import of the bookings of another booking system.
 *
 * @package Simple_Event_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Booking Events → Import Bookings" screen for administrators.
 *
 * Three steps, all on this screen: choose the event of each service, choose where the people and the
 * answers come from, check the result and import. The choices travel in the form (POST); names and
 * other personal data are read again for every step and never put in the form, in the URL or saved in
 * between. The form only has a keyed hash of the list, to notice that something changed.
 */
final class SEB_Import_Page {

	/**
	 * Menu slug.
	 */
	const SLUG = 'seb-import';

	/**
	 * Capability: administrators only.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Nonce action of the forms.
	 */
	const NONCE_ACTION = 'seb_import_bookings';

	/**
	 * Most bookings listed on the check screen besides those of the next run.
	 */
	const MAX_ROWS = 200;

	/**
	 * Steps that can be sent, in order.
	 */
	const STEPS = array( 'sources', 'check', 'import' );

	/**
	 * Hooks the menu.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 40 );
	}

	/**
	 * Adds the screen under "Booking Events", only on sites with data to import.
	 *
	 * @return void
	 */
	public static function add_menu() {
		if ( ! current_user_can( self::CAPABILITY ) || ! SEB_AHB_Source::exists() ) {
			return;
		}
		$title = __( 'Import Bookings', 'simple-event-booking' );
		$hook  = add_submenu_page( SEB_Event_Type::MENU_SLUG, $title, $title, self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			add_action( 'admin_print_styles-' . $hook, array( 'SEB_Bookings_Page', 'enqueue_assets' ) );
		}
	}

	/**
	 * URL of the screen.
	 *
	 * @return string
	 */
	public static function url(): string {
		return admin_url( SEB_Event_Type::MENU_SLUG . '&page=' . self::SLUG );
	}

	/**
	 * Renders the screen, after checking the nonce of a submitted step.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$post = array();
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			check_admin_referer( self::NONCE_ACTION );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with the choices in read_mapping().
			$post = wp_unslash( $_POST );
		}

		echo '<div class="wrap seb-import-page"><h1>' . esc_html__( 'Import Bookings', 'simple-event-booking' ) . '</h1>';
		self::render_step( $post );
		echo '</div>';
	}

	/**
	 * Renders a step. The permission and the nonce must already be checked.
	 *
	 * @param array<mixed>           $post Unslashed form data; empty for the first step.
	 * @param DateTimeImmutable|null $now  Current time (for tests).
	 * @return void
	 */
	public static function render_step( array $post, ?DateTimeImmutable $now = null ) {
		$now      = $now ?? new DateTimeImmutable( 'now', wp_timezone() );
		$source   = SEB_AHB_Source::read( $now->format( 'Y-m-d' ) );
		$forms    = SEB_AHB_Source::forms();
		$services = SEB_Importer::services( $source['orders'], $forms );
		$events   = SEB_Manual_Booking::events();
		$step     = in_array( $post['seb_step'] ?? '', self::STEPS, true ) ? $post['seb_step'] : '';

		if ( '' === $step ) {
			self::render_intro( $source['skipped'] );
		}
		if ( array() === $services ) {
			echo '<p>' . esc_html__( 'There are no bookings from today on to import.', 'simple-event-booking' ) . '</p>';
			return;
		}
		if ( array() === $events ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There is no event that can take bookings. Publish an event and set its capacity, limit per booking and categories of people.', 'simple-event-booking' ) . '</p></div>';
			return;
		}

		$mapping = self::read_mapping( $post, $services, $events, $source['orders'], $forms );
		$chosen  = array_filter( array_column( $mapping['services'], 'event' ) );
		if ( '' !== $step && array() === $chosen ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Choose an event for at least one service.', 'simple-event-booking' ) . '</p></div>';
			$step = '';
		}

		if ( '' === $step ) {
			self::render_events_step( $services, $events, $forms, $mapping );
		} elseif ( 'sources' === $step ) {
			self::render_sources_step( $services, $forms, $mapping, $source['orders'] );
		} else {
			$digest = is_string( $post['seb_digest'] ?? null ) ? $post['seb_digest'] : '';
			self::render_check_step( $source['orders'], $forms, $mapping, ! empty( $post['seb_warnings'] ), 'import' === $step ? $digest : null, $now );
		}
	}

	/**
	 * Reads the choices. Unknown values are left out; choices that were not sent yet get a suggestion.
	 *
	 * @param array<mixed>                        $post     Unslashed form data.
	 * @param array<string, array<string, mixed>> $services Services from SEB_Importer::services().
	 * @param int[]                               $events   Events that can be chosen.
	 * @param array<int, array<string, mixed>>    $orders   Orders.
	 * @param array<int, array<string, mixed>>    $forms    Forms.
	 * @return array<string, mixed> Mapping for SEB_Importer.
	 */
	public static function read_mapping( array $post, array $services, array $events, array $orders, array $forms ): array {
		$mapping     = array(
			'services' => array(),
			'forms'    => array(),
			'checks'   => array(),
			'rest'     => isset( $post['seb_people'] ) ? ! empty( $post['seb_rest'] ) : true,
			'add'      => ! empty( $post['seb_add'] ),
		);
		$sent_events = is_array( $post['seb_event'] ?? null ) ? $post['seb_event'] : array();
		$sent_people = is_array( $post['seb_people'] ?? null ) ? $post['seb_people'] : array();
		$sent_fields = is_array( $post['seb_field'] ?? null ) ? $post['seb_field'] : array();
		$fields      = SEB_Form_Fields::get_staff_fields();

		foreach ( $services as $key => $service ) {
			$form   = $service['form'];
			$labels = self::source_fields( $form, $orders, $forms );
			$event  = is_scalar( $sent_events[ $key ] ?? null ) ? absint( $sent_events[ $key ] ) : 0;
			$event  = in_array( $event, $events, true ) ? $event : 0;
			if ( array() === $sent_events ) {
				$event = $service['unclear'] ? 0 : self::suggest_event( array_merge( array( $service['service'] ), $service['names'] ), $events );
			}

			$people  = array();
			$suggest = true;
			foreach ( $event > 0 ? SEB_Event_Type::get_settings( $event )['categories'] : array() as $category ) {
				$value = $sent_people[ $key ][ $category['key'] ] ?? null;
				if ( null === $value && $suggest && $category['counts'] ) {
					// The quantity is most likely the number of people of the first category that uses seats.
					$value = 'quantity';
				}
				$suggest = $suggest && ! $category['counts'];
				$known   = 'quantity' === $value || ( is_string( $value ) && str_starts_with( $value, 'field:' ) && isset( $labels[ substr( $value, strlen( 'field:' ) ) ] ) );

				$people[ $category['key'] ] = $known ? $value : '';
			}
			$mapping['services'][ $key ] = array(
				'event'  => $event,
				'people' => $people,
			);

			foreach ( $fields as $field_key => $field ) {
				$value = $sent_fields[ $form ][ $field_key ] ?? self::suggest_field( $field, $forms[ $form ]['fields'] ?? $labels );
				$known = is_string( $value ) && ( SEB_Importer::EMAIL === $value || isset( $labels[ $value ] ) );

				$mapping['forms'][ $form ][ $field_key ] = $known ? $value : '';
			}
		}

		$sent_checks = is_array( $post['seb_check'] ?? null ) ? $post['seb_check'] : array();
		foreach ( SEB_Importer::check_values( $orders, $mapping ) as $form => $checkboxes ) {
			foreach ( $checkboxes as $field_key => $answers ) {
				foreach ( (array) $answers as $answer_key => $answer ) {
					// Not answered means not checked, but never "Yes".
					$allowed = '' === $answer ? array( 'no' ) : array( 'yes', 'no' );
					$value   = $sent_checks[ $form ][ $field_key ][ $answer_key ] ?? ( '' === $answer ? 'no' : '' );

					$mapping['checks'][ $form ][ $field_key ][ $answer_key ] = in_array( $value, $allowed, true ) ? $value : '';
				}
			}
		}

		return $mapping;
	}

	/**
	 * Fields of a form that were answered, with their labels. Deleted fields are marked.
	 *
	 * @param int                              $form   Form ID.
	 * @param array<int, array<string, mixed>> $orders Orders.
	 * @param array<int, array<string, mixed>> $forms  Forms.
	 * @return array<string, string> Labels keyed by field name, in the order of the form.
	 */
	private static function source_fields( int $form, array $orders, array $forms ): array {
		$answered = array();
		foreach ( $orders as $order ) {
			foreach ( $form === $order['form'] ? array_filter( $order['answers'], 'strlen' ) : array() as $name => $answer ) {
				// Another submission may tell the name of a deleted field.
				if ( ! isset( $answered[ $name ] ) || $answered[ $name ] === $name ) {
					$answered[ $name ] = $order['labels'][ $name ];
				}
			}
		}
		if ( ! isset( $forms[ $form ] ) ) {
			return $answered;
		}

		$fields = array_intersect_key( $forms[ $form ]['fields'], $answered );
		foreach ( array_diff_key( $answered, $fields ) as $name => $label ) {
			/* translators: 1: name of a form field, 2: ID of the field. */
			$fields[ $name ] = sprintf( __( '%1$s (deleted from the form, %2$s)', 'simple-event-booking' ), $label, $name );
		}

		return $fields;
	}

	/**
	 * Event with the same name as a service, or the only event.
	 *
	 * @param string[] $names  Names of the service, the latest first.
	 * @param int[]    $events Events.
	 * @return int 0 if it must be chosen.
	 */
	private static function suggest_event( array $names, array $events ): int {
		if ( 1 === count( $events ) ) {
			return $events[0];
		}
		$titles = array();
		foreach ( $events as $event ) {
			$titles[ $event ] = get_post_field( 'post_title', $event, 'raw' );
		}
		foreach ( $names as $name ) {
			$found = array_keys( $titles, $name, true );
			if ( array() !== $found ) {
				return $found[0];
			}
		}

		return 0;
	}

	/**
	 * Field of the other form that has the same name as a booking form field.
	 *
	 * @param array<string, mixed>  $field  Booking form field.
	 * @param array<string, string> $labels Labels of the other form, keyed by field name.
	 * @return string Empty if it must be chosen.
	 */
	private static function suggest_field( array $field, array $labels ): string {
		if ( 'email' === $field['key'] ) {
			return SEB_Importer::EMAIL;
		}

		return (string) array_search( $field['label'], $labels, true );
	}

	/**
	 * Explains the screen and shows what is left out.
	 *
	 * @param array<string, int> $skipped Counts from SEB_AHB_Source::read().
	 * @return void
	 */
	private static function render_intro( array $skipped ) {
		$reasons = array(
			/* translators: %d: number of bookings. */
			'cancelled'  => __( 'Cancelled or rejected: %d', 'simple-event-booking' ),
			/* translators: %d: number of times. */
			'blocked'    => __( 'Times blocked by the administrator: %d (set them on the Closures screen)', 'simple-event-booking' ),
			/* translators: %d: number of bookings. */
			'anonymized' => __( 'Already anonymized: %d', 'simple-event-booking' ),
			/* translators: %d: number of bookings. */
			'unreadable' => __( 'Could not be read: %d (check them in the other plugin and add them manually)', 'simple-event-booking' ),
		);
		?>
		<p><?php esc_html_e( 'Copies the bookings of the plugin "Appointment Hour Booking" from today on. Its data is only read, never changed. No email is sent, to customers or to the shop.', 'simple-event-booking' ); ?></p>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'Before importing, stop taking bookings in Appointment Hour Booking, and set up the events, schedules and closures of this plugin. Bookings it receives afterwards are not copied until you import again.', 'simple-event-booking' ); ?></p></div>
		<?php
		if ( array_sum( $skipped ) > 0 ) {
			echo '<p>' . esc_html__( 'These are not imported:', 'simple-event-booking' ) . '</p><ul class="ul-disc">';
			foreach ( array_filter( $skipped ) as $reason => $count ) {
				echo '<li>' . esc_html( sprintf( $reasons[ $reason ], $count ) ) . '</li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Starts the form of a step.
	 *
	 * @param string $step Step to send.
	 * @return void
	 */
	private static function open_form( string $step ) {
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( self::NONCE_ACTION );
		self::hidden( 'seb_step', $step );
	}

	/**
	 * Prints a hidden field.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 * @return void
	 */
	private static function hidden( string $name, string $value ) {
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
	}

	/**
	 * Keeps the choices in the form.
	 *
	 * @param array<string, mixed> $mapping Mapping.
	 * @param bool                 $all     Whether to keep the choices of the second step too.
	 * @param bool                 $add     Whether to keep the choice to add sessions (false if the form has it).
	 * @return void
	 */
	private static function keep_mapping( array $mapping, bool $all, bool $add = true ) {
		if ( $add && $mapping['add'] ) {
			self::hidden( 'seb_add', '1' );
		}
		foreach ( $mapping['services'] as $key => $service ) {
			self::hidden( "seb_event[$key]", (string) $service['event'] );
			foreach ( $all ? $service['people'] : array() as $category => $source ) {
				self::hidden( "seb_people[$key][$category]", $source );
			}
		}
		if ( $all ) {
			foreach ( $mapping['forms'] as $form => $fields ) {
				foreach ( $fields as $key => $source ) {
					self::hidden( "seb_field[$form][$key]", $source );
				}
			}
			self::hidden( 'seb_rest', $mapping['rest'] ? '1' : '' );
		}
	}

	/**
	 * Keeps the choices for checkboxes in the form.
	 *
	 * @param array<string, mixed> $mapping Mapping.
	 * @return void
	 */
	private static function keep_checks( array $mapping ) {
		foreach ( $mapping['checks'] as $form => $checkboxes ) {
			foreach ( $checkboxes as $key => $answers ) {
				foreach ( $answers as $answer_key => $meaning ) {
					self::hidden( "seb_check[$form][$key][$answer_key]", $meaning );
				}
			}
		}
	}

	/**
	 * Prints a list to choose from.
	 *
	 * @param string                    $name    Name.
	 * @param array<int|string, string> $options Labels keyed by value.
	 * @param string                    $value   Chosen value.
	 * @param string                    $label   Label for screen readers.
	 * @return void
	 */
	private static function select( string $name, array $options, string $value, string $label ) {
		printf( '<select name="%s" aria-label="%s">', esc_attr( $name ), esc_attr( $label ) );
		foreach ( $options as $option => $text ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $option ), selected( (string) $option, $value, false ), esc_html( $text ) );
		}
		echo '</select>';
	}

	/**
	 * First step: the event of each service.
	 *
	 * @param array<string, array<string, mixed>> $services Services.
	 * @param int[]                               $events   Events.
	 * @param array<int, array<string, mixed>>    $forms    Forms.
	 * @param array<string, mixed>                $mapping  Mapping.
	 * @return void
	 */
	private static function render_events_step( array $services, array $events, array $forms, array $mapping ) {
		$options = array( 0 => __( 'Do not import', 'simple-event-booking' ) );
		foreach ( $events as $event ) {
			$options[ $event ] = get_post_field( 'post_title', $event, 'raw' );
		}

		echo '<h2>' . esc_html__( 'Step 1 of 3: Events', 'simple-event-booking' ) . '</h2>';
		self::open_form( 'sources' );
		?>
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Form', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Service', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Bookings from today on', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Import to this event', 'simple-event-booking' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $services as $key => $service ) : ?>
				<tr>
					<td><?php echo esc_html( $forms[ $service['form'] ]['name'] ?? '#' . $service['form'] ); ?></td>
					<td>
						<?php echo esc_html( $service['label'] ); ?>
						<?php if ( array() !== $service['names'] ) : ?>
							<?php /* translators: %s: names. */ ?>
							<br><span class="description"><?php echo esc_html( sprintf( __( 'Older names: %s', 'simple-event-booking' ), implode( ', ', $service['names'] ) ) ); ?></span>
						<?php endif; ?>
						<?php if ( $service['unclear'] ) : ?>
							<br><strong><?php esc_html_e( 'Needs checking', 'simple-event-booking' ); ?></strong>
							<?php esc_html_e( 'Several services have this name, and these submissions do not tell which one it is. Look at them in the other plugin before you choose.', 'simple-event-booking' ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( number_format_i18n( $service['count'] ) ); ?></td>
					<td><?php self::select( "seb_event[$key]", $options, (string) $mapping['services'][ $key ]['event'], $service['label'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		submit_button( __( 'Next', 'simple-event-booking' ) );
		echo '</form>';
	}

	/**
	 * Second step: where the people and the answers come from.
	 *
	 * @param array<string, array<string, mixed>> $services Services.
	 * @param array<int, array<string, mixed>>    $forms    Forms.
	 * @param array<string, mixed>                $mapping  Mapping.
	 * @param array<int, array<string, mixed>>    $orders   Orders.
	 * @return void
	 */
	private static function render_sources_step( array $services, array $forms, array $mapping, array $orders ) {
		$fields = SEB_Form_Fields::get_staff_fields();
		$used   = array();

		echo '<h2>' . esc_html__( 'Step 2 of 3: People and answers', 'simple-event-booking' ) . '</h2>';
		self::open_form( 'check' );
		self::keep_mapping( $mapping, false );

		echo '<h3>' . esc_html__( 'Number of people', 'simple-event-booking' ) . '</h3>';
		echo '<p>' . esc_html__( 'Choose where the number of people of each category was entered. Mistakes here change the remaining seats, so compare some bookings on the next screen.', 'simple-event-booking' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $services as $key => $service ) {
			$event = $mapping['services'][ $key ]['event'];
			if ( 0 === $event ) {
				continue;
			}
			$used[ $service['form'] ] = true;

			$options = array(
				''         => __( 'None (0 people)', 'simple-event-booking' ),
				'quantity' => __( 'Quantity of the service', 'simple-event-booking' ),
			);
			foreach ( self::source_fields( $service['form'], $orders, $forms ) as $name => $label ) {
				/* translators: %s: name of a form field. */
				$options[ 'field:' . $name ] = sprintf( __( 'Form field: %s', 'simple-event-booking' ), $label );
			}

			$form_name = $forms[ $service['form'] ]['name'] ?? '#' . $service['form'];
			echo '<tr><th scope="row">' . esc_html( $form_name ) . '<br>' . esc_html( $service['label'] ) . '<br>→ ' . esc_html( get_post_field( 'post_title', $event, 'raw' ) ) . '</th><td>';
			foreach ( SEB_Event_Type::get_settings( $event )['categories'] as $category ) {
				echo '<p>' . esc_html( $category['label'] ) . ' ';
				self::select( "seb_people[$key][{$category['key']}]", $options, $mapping['services'][ $key ]['people'][ $category['key'] ], $service['label'] . ' ' . $category['label'] );
				echo '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Answers', 'simple-event-booking' ) . '</h3>';
		foreach ( array_keys( $used ) as $form ) {
			$options = array(
				''                  => __( 'None', 'simple-event-booking' ),
				SEB_Importer::EMAIL => __( 'Address the confirmation was sent to', 'simple-event-booking' ),
			) + self::source_fields( $form, $orders, $forms );

			echo '<h4>' . esc_html( $forms[ $form ]['name'] ?? '#' . $form ) . '</h4><table class="form-table" role="presentation"><tbody>';
			foreach ( $fields as $key => $field ) {
				echo '<tr><th scope="row">' . esc_html( $field['label'] );
				if ( $field['required'] ) {
					echo ' <span class="seb-required">' . esc_html__( '(required)', 'simple-event-booking' ) . '</span>';
				}
				echo '</th><td>';
				self::select( "seb_field[$form][$key]", $options, $mapping['forms'][ $form ][ $key ], $field['label'] );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		if ( isset( $fields['note'] ) ) {
			/* translators: %s: name of the remarks field. */
			$text = sprintf( __( 'Add the answers that were not chosen above to "%s"', 'simple-event-booking' ), $fields['note']['label'] );
			echo '<p><label><input type="checkbox" name="seb_rest" value="1" ' . checked( $mapping['rest'], true, false ) . '> ' . esc_html( $text ) . '</label></p>';
		} else {
			echo '<p>' . esc_html__( 'The remarks field is hidden on the booking form, so answers that were not chosen above are not copied.', 'simple-event-booking' ) . '</p>';
		}
		self::keep_checks( $mapping );
		submit_button( __( 'Check the bookings', 'simple-event-booking' ) );
		echo '</form><p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Start over from step 1', 'simple-event-booking' ) . '</a></p>';
	}

	/**
	 * Third step: the bookings to import, and the import itself.
	 *
	 * @param array<int, array<string, mixed>> $orders   Orders.
	 * @param array<int, array<string, mixed>> $forms    Forms.
	 * @param array<string, mixed>             $mapping  Mapping.
	 * @param bool                             $warnings Whether bookings with a warning are imported too.
	 * @param string|null                      $digest   Digest of the list that the administrator wants to
	 *                                                   import; null to only show the list.
	 * @param DateTimeImmutable                $now      Current time.
	 * @return void
	 */
	private static function render_check_step( array $orders, array $forms, array $mapping, bool $warnings, ?string $digest, DateTimeImmutable $now ) {
		$entries = SEB_Importer::plan( $orders, $mapping, $forms, $warnings, $now );
		$batch   = SEB_Importer::batch( $entries, $warnings );
		if ( null !== $digest && ! hash_equals( SEB_Importer::digest( $batch ), $digest ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Nothing was imported now, because the bookings are no longer the same as in the list you saw (or the button was pressed twice). Check the new list and press the button again.', 'simple-event-booking' ) . '</p></div>';
		} elseif ( null !== $digest ) {
			self::import( $batch, $now );
			// What is left now.
			$entries = SEB_Importer::plan( $orders, $mapping, $forms, $warnings, $now );
			$batch   = SEB_Importer::batch( $entries, $warnings );
		}

		$counts = array_count_values( array_column( $entries, 'result' ) ) + array_fill_keys( array( 'ready', 'warning', 'error', 'done' ), 0 );
		$labels = array(
			'ready'   => __( 'Can be imported', 'simple-event-booking' ),
			'warning' => __( 'Needs checking', 'simple-event-booking' ),
			'error'   => __( 'Cannot be imported', 'simple-event-booking' ),
			'done'    => __( 'Already imported', 'simple-event-booking' ),
		);

		echo '<h2>' . esc_html__( 'Step 3 of 3: Check and import', 'simple-event-booking' ) . '</h2><ul class="ul-disc">';
		foreach ( $labels as $result => $label ) {
			/* translators: 1: result such as "Can be imported", 2: number of bookings. */
			echo '<li>' . esc_html( sprintf( _n( '%1$s: %2$d booking', '%1$s: %2$d bookings', $counts[ $result ], 'simple-event-booking' ), $label, $counts[ $result ] ) ) . '</li>';
		}
		echo '</ul>';

		$missing = array() !== array_filter( array_column( $entries, 'missing' ) );
		self::render_options( $orders, $forms, $mapping, $warnings, $counts['warning'] > 0, $missing );

		/* translators: %d: number of bookings. */
		echo '<h3>' . esc_html( sprintf( __( 'Bookings to import now: %d', 'simple-event-booking' ), count( $batch ) ) ) . '</h3>';
		if ( array() !== $batch ) {
			self::render_entries( $batch, $labels );
			self::open_form( 'import' );
			self::keep_mapping( $mapping, true );
			self::keep_checks( $mapping );
			self::hidden( 'seb_warnings', $warnings ? '1' : '' );
			self::hidden( 'seb_digest', SEB_Importer::digest( $batch ) );
			/* translators: %d: number of bookings. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Up to %d bookings are imported at a time. Afterwards the list shows the next ones. Bookings are never imported twice.', 'simple-event-booking' ), SEB_Importer::LIMIT ) ) . '</p>';
			submit_button( __( 'Import', 'simple-event-booking' ) );
			echo '</form>';
		}
		self::open_form( 'sources' );
		self::keep_mapping( $mapping, true );
		self::keep_checks( $mapping );
		submit_button( __( 'Back to the choices', 'simple-event-booking' ), 'secondary', 'seb_back', true );
		echo '</form>';

		$listed = array_flip( array_column( $batch, 'key' ) );
		$others = array_values( array_filter( $entries, static fn( $entry ) => ! isset( $listed[ $entry['key'] ] ) ) );
		if ( array() === $others ) {
			return;
		}
		$order = array_flip( array( 'error', 'warning', 'ready', 'done' ) );
		usort( $others, static fn( $a, $b ) => array( $order[ $a['result'] ], $a['input']['date'], $a['input']['time'] ) <=> array( $order[ $b['result'] ], $b['input']['date'], $b['input']['time'] ) );

		echo '<h3>' . esc_html__( 'Bookings that are not imported now', 'simple-event-booking' ) . '</h3>';
		if ( count( $others ) > self::MAX_ROWS ) {
			/* translators: 1: number of bookings shown, 2: number of bookings. */
			echo '<p>' . esc_html( sprintf( __( 'Showing %1$d of %2$d bookings, those with problems first.', 'simple-event-booking' ), self::MAX_ROWS, count( $others ) ) ) . '</p>';
		}
		self::render_entries( array_slice( $others, 0, self::MAX_ROWS ), $labels );
	}

	/**
	 * Choices that change the list: what old answers mean for a checkbox, whether sessions are added,
	 * and whether bookings that need checking are imported. They apply after the list was made again.
	 *
	 * @param array<int, array<string, mixed>> $orders   Orders.
	 * @param array<int, array<string, mixed>> $forms    Forms.
	 * @param array<string, mixed>             $mapping  Mapping.
	 * @param bool                             $warnings Whether bookings with a warning are imported too.
	 * @param bool                             $ask      Whether there are bookings with a warning.
	 * @param bool                             $missing  Whether there are bookings without a session.
	 * @return void
	 */
	private static function render_options( array $orders, array $forms, array $mapping, bool $warnings, bool $ask, bool $missing ) {
		$values = SEB_Importer::check_values( $orders, $mapping );
		if ( array() === $values && ! $ask && ! $warnings && ! $missing && ! $mapping['add'] ) {
			return;
		}

		self::open_form( 'check' );
		self::keep_mapping( $mapping, true, false );
		if ( array() !== $values ) {
			$fields = SEB_Form_Fields::get_staff_fields();
			echo '<h3>' . esc_html__( 'Answers for checkboxes', 'simple-event-booking' ) . '</h3>';
			echo '<p>' . esc_html__( 'Choose what each old answer means. Undecided answers are never saved as "Yes" or "No"; they are added to the remarks if the booking form shows that field.', 'simple-event-booking' ) . '</p>';
			echo '<table class="form-table" role="presentation"><tbody>';
			foreach ( $values as $form => $checkboxes ) {
				foreach ( $checkboxes as $key => $answers ) {
					echo '<tr><th scope="row">' . esc_html( $forms[ $form ]['name'] ?? '#' . $form ) . '<br>' . esc_html( $fields[ $key ]['label'] ) . '</th><td>';
					if ( null === $answers ) {
						/* translators: %d: number of answers. */
						echo '<p>' . esc_html( sprintf( __( 'The chosen field has more than %d different answers, so it does not look like a checkbox. All of them are undecided. Go back and choose another field.', 'simple-event-booking' ), SEB_Importer::MAX_VALUES ) ) . '</p>';
					}
					foreach ( (array) $answers as $answer_key => $answer ) {
						$text    = '' !== $answer ? $answer : __( '(empty or not checked)', 'simple-event-booking' );
						$options = array(
							''    => __( 'Undecided', 'simple-event-booking' ),
							'yes' => __( 'Yes', 'simple-event-booking' ),
							'no'  => __( 'No', 'simple-event-booking' ),
						);
						if ( '' === $answer ) {
							unset( $options['yes'] );
						}
						echo '<p>' . esc_html( $text ) . ' → ';
						self::select( "seb_check[$form][$key][$answer_key]", $options, $mapping['checks'][ $form ][ $key ][ $answer_key ], $fields[ $key ]['label'] . ' ' . $text );
						echo '</p>';
					}
					echo '</td></tr>';
				}
			}
			echo '</tbody></table>';
		}
		if ( $missing || $mapping['add'] ) {
			echo '<p><label><input type="checkbox" name="seb_add" value="1" ' . checked( $mapping['add'], true, false ) . '> ' . esc_html__( 'Add a session on that day only for bookings at dates and times that are not in the schedule', 'simple-event-booking' ) . '</label></p>';
			echo '<p class="description">' . esc_html__( 'Each session is added as an "Add session" override of the event, with the capacity of the schedule rule of that day (or the standard capacity). It is a normal session: it is shown on the calendars, and customers can book its remaining seats within the booking period. Sessions stopped on purpose are not added.', 'simple-event-booking' ) . '</p>';
		}
		if ( $ask || $warnings ) {
			echo '<p><label><input type="checkbox" name="seb_warnings" value="1" ' . checked( $warnings, true, false ) . '> ' . esc_html__( 'Also import the bookings that need checking (the reason is in the list)', 'simple-event-booking' ) . '</label></p>';
		}
		submit_button( __( 'Update the list', 'simple-event-booking' ), 'secondary', 'seb_update', true );
		echo '</form>';
	}

	/**
	 * Imports and shows how many bookings were saved, and why others were not.
	 *
	 * @param array<int, array<string, mixed>> $batch Entries from SEB_Importer::batch().
	 * @param DateTimeImmutable                $now   Current time.
	 * @return void
	 */
	private static function import( array $batch, DateTimeImmutable $now ) {
		$result = SEB_Importer::run( $batch, get_current_user_id(), $now );
		$failed = count( $result['failed'] );
		/* translators: %d: number of bookings. */
		$text = sprintf( _n( 'Imported %d booking.', 'Imported %d bookings.', $result['saved'], 'simple-event-booking' ), $result['saved'] );
		if ( $failed > 0 ) {
			/* translators: %d: number of bookings. */
			$text .= ' ' . sprintf( _n( '%d booking could not be saved. Check it below and try again.', '%d bookings could not be saved. Check them below and try again.', $failed, 'simple-event-booking' ), $failed );
		}
		printf(
			'<div class="notice notice-%s inline"><p>%s <a href="%s">%s</a></p>',
			esc_attr( $failed > 0 ? 'warning' : 'success' ),
			esc_html( $text ),
			esc_url( SEB_Bookings_Page::url() ),
			esc_html__( 'Show the bookings', 'simple-event-booking' )
		);
		if ( $failed > 0 ) {
			echo '<ul class="ul-disc">';
			foreach ( $result['failed'] as $failure ) {
				/* translators: 1: number of the submission, 2: reason. */
				echo '<li>' . esc_html( sprintf( __( 'Submission #%1$d: %2$s', 'simple-event-booking' ), $failure['order'], $failure['message'] ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Answers of a booking as they will be saved, without the name.
	 *
	 * @param array<string, mixed> $entry Entry from SEB_Importer::plan().
	 * @return string[] Such as "Phone number: 000-0000-0000".
	 */
	private static function answers( array $entry ): array {
		$fields = SEB_Form_Fields::get_staff_fields();
		$texts  = array();
		foreach ( SEB_Form_Fields::validate( $entry['input']['fields'], $fields )['values'] as $key => $value ) {
			if ( 'name' === $key || in_array( $key, $entry['input']['unanswered'], true ) ) {
				continue;
			}
			$value = SEB_Booking::extra_value(
				array(
					'type'  => $fields[ $key ]['type'],
					'value' => $value,
				)
			);
			if ( '' !== $value ) {
				/* translators: 1: name of a form field, 2: answer. */
				$texts[] = sprintf( __( '%1$s: %2$s', 'simple-event-booking' ), $fields[ $key ]['label'], $value );
			}
		}

		return $texts;
	}

	/**
	 * Lists bookings.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries from SEB_Importer::plan().
	 * @param array<string, string>            $labels  Labels of the results.
	 * @return void
	 */
	private static function render_entries( array $entries, array $labels ) {
		?>
		<table class="widefat striped seb-import-entries">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Result', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Submission', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Date and time', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Event', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'People', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Full name', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Answers', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'simple-event-booking' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $entries as $entry ) : ?>
				<tr>
					<td>
						<strong><?php echo esc_html( $labels[ $entry['result'] ] ); ?></strong>
						<?php if ( '' !== $entry['message'] ) : ?>
							<br><?php echo esc_html( $entry['message'] ); ?>
						<?php endif; ?>
						<?php if ( $entry['added'] ) : ?>
							<br>
							<?php
							/* translators: %d: number of seats. */
							echo esc_html( sprintf( __( 'Adds a session on that day only (capacity %d).', 'simple-event-booking' ), $entry['capacity'] ) );
							?>
						<?php endif; ?>
						<?php if ( array() !== $entry['moved'] ) : ?>
							<br>
							<?php
							/* translators: %s: names of form fields. */
							echo esc_html( sprintf( __( 'Moved to the remarks, because the format is not accepted: %s', 'simple-event-booking' ), implode( ', ', $entry['moved'] ) ) );
							?>
						<?php endif; ?>
						<?php if ( array() !== $entry['undecided'] && ! isset( $entry['doubts']['answers'] ) ) : ?>
							<br>
							<?php
							/* translators: %s: names of form fields. */
							echo esc_html( sprintf( __( 'Moved to the remarks, because it is not decided whether the answer means "Yes" or "No": %s', 'simple-event-booking' ), implode( ', ', $entry['undecided'] ) ) );
							?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( '#' . $entry['order'] ); ?></td>
					<td><?php echo esc_html( trim( SEB_Booking::format_date( $entry['input']['date'] ) . ' ' . $entry['input']['time'] ) ); ?></td>
					<td><?php echo esc_html( get_post_field( 'post_title', $entry['input']['event'], 'raw' ) ); ?></td>
					<td><?php echo esc_html( $entry['people'] ); ?></td>
					<td><?php echo esc_html( $entry['input']['fields']['name'] ?? '' ); ?></td>
					<td><?php echo 'done' === $entry['result'] ? '' : wp_kses_post( nl2br( esc_html( implode( "\n", self::answers( $entry ) ) ) ) ); ?></td>
					<td><?php echo wp_kses_post( SEB_Bookings_Page::status_badge( $entry['status'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
