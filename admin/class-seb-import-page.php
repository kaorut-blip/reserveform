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
 * other personal data are read again for every step and never put in the URL or saved in between.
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
	 * Most bookings listed on the check screen.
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
		$services = SEB_Importer::services( $source['orders'] );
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
			self::render_check_step( $source['orders'], $forms, $mapping, ! empty( $post['seb_warnings'] ), 'import' === $step, $now );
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
			'rest'     => isset( $post['seb_people'] ) ? ! empty( $post['seb_rest'] ) : true,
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
				$event = self::suggest_event( $service['service'], $events );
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
				$value = $sent_fields[ $form ][ $field_key ] ?? self::suggest_field( $field, $labels );
				$known = is_string( $value ) && ( SEB_Importer::EMAIL === $value || isset( $labels[ $value ] ) );

				$mapping['forms'][ $form ][ $field_key ] = $known ? $value : '';
			}
		}

		return $mapping;
	}

	/**
	 * Fields of a form that were answered, with their labels.
	 *
	 * @param int                              $form   Form ID.
	 * @param array<int, array<string, mixed>> $orders Orders.
	 * @param array<int, array<string, mixed>> $forms  Forms.
	 * @return array<string, string> Labels keyed by field name, in the order of the form.
	 */
	private static function source_fields( int $form, array $orders, array $forms ): array {
		$answered = array();
		foreach ( $orders as $order ) {
			if ( $form === $order['form'] ) {
				$answered += array_filter( $order['answers'], 'strlen' );
			}
		}
		$labels = $forms[ $form ]['fields'] ?? array();

		return array_intersect_key( $labels, $answered ) + array_combine( array_keys( $answered ), array_keys( $answered ) );
	}

	/**
	 * Event with the same name as a service, or the only event.
	 *
	 * @param string $service Service name.
	 * @param int[]  $events  Events.
	 * @return int 0 if it must be chosen.
	 */
	private static function suggest_event( string $service, array $events ): int {
		if ( 1 === count( $events ) ) {
			return $events[0];
		}
		foreach ( $events as $event ) {
			if ( get_post_field( 'post_title', $event, 'raw' ) === $service ) {
				return $event;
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
	 * @return void
	 */
	private static function keep_mapping( array $mapping, bool $all ) {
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
					<td><?php echo esc_html( $service['service'] ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $service['count'] ) ); ?></td>
					<td><?php self::select( "seb_event[$key]", $options, (string) $mapping['services'][ $key ]['event'], $service['service'] ); ?></td>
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

			echo '<tr><th scope="row">' . esc_html( $service['service'] ) . '<br>→ ' . esc_html( get_post_field( 'post_title', $event, 'raw' ) ) . '</th><td>';
			foreach ( SEB_Event_Type::get_settings( $event )['categories'] as $category ) {
				echo '<p>' . esc_html( $category['label'] ) . ' ';
				self::select( "seb_people[$key][{$category['key']}]", $options, $mapping['services'][ $key ]['people'][ $category['key'] ], $service['service'] . ' ' . $category['label'] );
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
	 * @param bool                             $import   Whether to import now.
	 * @param DateTimeImmutable                $now      Current time.
	 * @return void
	 */
	private static function render_check_step( array $orders, array $forms, array $mapping, bool $warnings, bool $import, DateTimeImmutable $now ) {
		$entries = SEB_Importer::plan( $orders, $mapping, $forms, $now );
		if ( $import ) {
			self::import( $entries, $warnings, $now );
			// What is left now.
			$entries = SEB_Importer::plan( $orders, $mapping, $forms, $now );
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

		if ( $counts['ready'] + $counts['warning'] > 0 ) {
			self::open_form( 'import' );
			self::keep_mapping( $mapping, true );
			if ( $counts['warning'] > 0 ) {
				echo '<p><label><input type="checkbox" name="seb_warnings" value="1" ' . checked( $warnings, true, false ) . '> ' . esc_html__( 'Also import the bookings that need checking (closed days, over the capacity)', 'simple-event-booking' ) . '</label></p>';
			}
			/* translators: %d: number of bookings. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Up to %d bookings are imported at a time. Press the button again for the rest. Bookings are never imported twice.', 'simple-event-booking' ), SEB_Importer::LIMIT ) ) . '</p>';
			submit_button( __( 'Import', 'simple-event-booking' ) );
			echo '</form>';
		}
		self::open_form( 'sources' );
		self::keep_mapping( $mapping, true );
		submit_button( __( 'Back to the choices', 'simple-event-booking' ), 'secondary', 'seb_back', true );
		echo '</form>';

		self::render_entries( $entries, $labels );
	}

	/**
	 * Imports and shows how many bookings were saved.
	 *
	 * @param array<int, array<string, mixed>> $entries  Entries from SEB_Importer::plan().
	 * @param bool                             $warnings Whether bookings with a warning are imported too.
	 * @param DateTimeImmutable                $now      Current time.
	 * @return void
	 */
	private static function import( array $entries, bool $warnings, DateTimeImmutable $now ) {
		$saved = SEB_Importer::run( $entries, get_current_user_id(), $warnings, $now );
		/* translators: %d: number of bookings. */
		$text = sprintf( _n( 'Imported %d booking.', 'Imported %d bookings.', $saved['saved'], 'simple-event-booking' ), $saved['saved'] );
		if ( $saved['failed'] > 0 ) {
			/* translators: %d: number of bookings. */
			$text .= ' ' . sprintf( _n( '%d booking could not be saved. Check it below and try again.', '%d bookings could not be saved. Check them below and try again.', $saved['failed'], 'simple-event-booking' ), $saved['failed'] );
		}
		printf(
			'<div class="notice notice-%s inline"><p>%s <a href="%s">%s</a></p></div>',
			esc_attr( $saved['failed'] > 0 ? 'warning' : 'success' ),
			esc_html( $text ),
			esc_url( SEB_Bookings_Page::url() ),
			esc_html__( 'Show the bookings', 'simple-event-booking' )
		);
	}

	/**
	 * Lists the bookings, those with problems first.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries from SEB_Importer::plan().
	 * @param array<string, string>            $labels  Labels of the results.
	 * @return void
	 */
	private static function render_entries( array $entries, array $labels ) {
		if ( array() === $entries ) {
			return;
		}
		$order = array_flip( array( 'error', 'warning', 'ready', 'done' ) );
		usort( $entries, static fn( $a, $b ) => array( $order[ $a['result'] ], $a['input']['date'], $a['input']['time'] ) <=> array( $order[ $b['result'] ], $b['input']['date'], $b['input']['time'] ) );

		if ( count( $entries ) > self::MAX_ROWS ) {
			/* translators: 1: number of bookings shown, 2: number of bookings. */
			echo '<p>' . esc_html( sprintf( __( 'Showing %1$d of %2$d bookings, those with problems first.', 'simple-event-booking' ), self::MAX_ROWS, count( $entries ) ) ) . '</p>';
		}
		?>
		<table class="widefat striped seb-import-entries">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Result', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Submission', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Date and time', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Event', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'People', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Full name', 'simple-event-booking' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'simple-event-booking' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( array_slice( $entries, 0, self::MAX_ROWS ) as $entry ) : ?>
				<tr>
					<td>
						<strong><?php echo esc_html( $labels[ $entry['result'] ] ); ?></strong>
						<?php if ( '' !== $entry['message'] ) : ?>
							<br><?php echo esc_html( $entry['message'] ); ?>
						<?php endif; ?>
						<?php if ( array() !== $entry['moved'] ) : ?>
							<br>
							<?php
							/* translators: %s: names of form fields. */
							echo esc_html( sprintf( __( 'Moved to the remarks, because the format is not accepted: %s', 'simple-event-booking' ), implode( ', ', $entry['moved'] ) ) );
							?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( '#' . $entry['order'] ); ?></td>
					<td><?php echo esc_html( trim( SEB_Booking::format_date( $entry['input']['date'] ) . ' ' . $entry['input']['time'] ) ); ?></td>
					<td><?php echo esc_html( get_post_field( 'post_title', $entry['input']['event'], 'raw' ) ); ?></td>
					<td><?php echo esc_html( $entry['people'] ); ?></td>
					<td><?php echo esc_html( $entry['input']['fields']['name'] ?? '' ); ?></td>
					<td><?php echo wp_kses_post( SEB_Bookings_Page::status_badge( $entry['status'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
