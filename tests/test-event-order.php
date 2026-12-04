<?php
/**
 * Tests for the display order of the events.
 *
 * @package Simple_Event_Booking
 */

/**
 * SEB_Event_Type::ordered_ids() and the up and down buttons of SEB_Event_List.
 */
class SEB_Event_Order_Test extends WP_UnitTestCase {

	/**
	 * Resets the list state and the request.
	 */
	public function tear_down() {
		$state = array(
			'in_display_order' => false,
			'ordered_ids'      => null,
		);
		foreach ( $state as $name => $value ) {
			$property = new ReflectionProperty( 'SEB_Event_List', $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
		$_GET     = array();
		$_REQUEST = array();
		unset( $_SERVER['HTTP_REFERER'] );
		parent::tear_down();
	}

	/**
	 * Creates an event.
	 *
	 * @param string $title  Title.
	 * @param string $status Post status.
	 * @return int
	 */
	private function create_event( string $title, string $status = 'publish' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => SEB_Event_Type::POST_TYPE,
				'post_status' => $status,
				'post_title'  => $title,
			)
		);
	}

	/**
	 * Sets the number of every event to 0, as for events saved before the display order existed.
	 */
	private function reset_numbers() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET menu_order = 0 WHERE post_type = %s', $wpdb->posts, SEB_Event_Type::POST_TYPE ) );
		foreach ( SEB_Event_Type::ordered_ids() as $id ) {
			clean_post_cache( $id );
		}
	}

	/**
	 * A new event comes after the others; saving an event again keeps its place.
	 */
	public function test_new_event_comes_last() {
		$first  = $this->create_event( 'B' );
		$second = $this->create_event( 'A' );
		$this->assertSame( array( $first, $second ), SEB_Event_Type::ordered_ids() );
		$this->assertSame( get_post_field( 'menu_order', $first ) + 1, get_post_field( 'menu_order', $second ) );

		wp_update_post(
			array(
				'ID'         => $first,
				'post_title' => 'B (renamed)',
			)
		);
		$this->assertSame( array( $first, $second ), SEB_Event_Type::ordered_ids() );

		$other_type = self::factory()->post->create();
		$this->assertSame( 0, get_post_field( 'menu_order', $other_type ), 'Other post types are not changed.' );
	}

	/**
	 * Events that were never moved are ordered by title, then by ID; events in the trash are left out.
	 */
	public function test_same_number_by_title() {
		$tour    = $this->create_event( 'Tour' );
		$tasting = $this->create_event( 'Tasting' );
		$again   = $this->create_event( 'Tasting' );
		$draft   = $this->create_event( 'Draft', 'draft' );
		$trashed = $this->create_event( 'Archive' );
		wp_trash_post( $trashed );
		$this->reset_numbers();

		$this->assertSame( array( $draft, $tasting, $again, $tour ), SEB_Event_Type::ordered_ids() );
		$this->assertSame( array( $tasting, $tour ), SEB_Event_Type::sort_by_display_order( array( $tour, $tasting, $tour, 0 ) ) );
		$this->assertSame( array(), SEB_Event_Type::sort_by_display_order( array( self::factory()->post->create() ) ), 'Not an event.' );
	}

	/**
	 * Moving swaps an event with its neighbour and numbers every event from 1.
	 */
	public function test_move() {
		$a = $this->create_event( 'A' );
		$b = $this->create_event( 'B' );
		$c = $this->create_event( 'C' );
		$this->reset_numbers();

		$this->assertTrue( SEB_Event_List::move( $c, 'up' ) );
		$this->assertSame( array( $a, $c, $b ), SEB_Event_Type::ordered_ids() );
		$this->assertSame( array( 1, 2, 3 ), array_map( 'intval', array( get_post_field( 'menu_order', $a ), get_post_field( 'menu_order', $c ), get_post_field( 'menu_order', $b ) ) ) );

		$this->assertTrue( SEB_Event_List::move( $a, 'down' ) );
		$this->assertSame( array( $c, $a, $b ), SEB_Event_Type::ordered_ids() );

		$this->assertFalse( SEB_Event_List::move( $c, 'up' ), 'Already first.' );
		$this->assertFalse( SEB_Event_List::move( $b, 'down' ), 'Already last.' );
		$this->assertFalse( SEB_Event_List::move( self::factory()->post->create(), 'up' ), 'Not an event.' );
		$this->assertSame( array( $c, $a, $b ), SEB_Event_Type::ordered_ids() );

		$d = $this->create_event( 'D' );
		$this->assertSame( array( $c, $a, $b, $d ), SEB_Event_Type::ordered_ids(), 'A new event comes after the moved ones.' );
	}

	/**
	 * The button moves the event and goes back to the list; it needs the right to edit the event and
	 * a valid nonce.
	 */
	public function test_handle_move() {
		$a = $this->create_event( 'A' );
		$b = $this->create_event( 'B' );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Read by the test, never shown.
			}
		);

		$_GET['id']              = (string) $b;
		$_GET['direction']       = 'up';
		$_SERVER['HTTP_REFERER'] = admin_url( 'edit.php?post_type=' . SEB_Event_Type::POST_TYPE . '#post-' . $a );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Event_List::move_nonce_action( $b ) );
		try {
			SEB_Event_List::handle_move();
			$this->fail( 'Editors cannot change the order.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array( $a, $b ), SEB_Event_Type::ordered_ids() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Event_List::move_nonce_action( $a ) );
		try {
			SEB_Event_List::handle_move();
			$this->fail( 'The nonce of another event is refused.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array( $a, $b ), SEB_Event_Type::ordered_ids() );
		}

		$_REQUEST['_wpnonce'] = wp_create_nonce( SEB_Event_List::move_nonce_action( $b ) );
		try {
			SEB_Event_List::handle_move();
			$this->fail( 'Must redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( admin_url( 'edit.php?post_type=' . SEB_Event_Type::POST_TYPE . '#post-' . $b ), $e->getMessage() );
		}
		$this->assertSame( array( $b, $a ), SEB_Event_Type::ordered_ids() );
	}

	/**
	 * The list is in the display order unless a column was clicked to sort it.
	 */
	public function test_list_sorting() {
		global $wp_the_query;

		$main         = $wp_the_query;
		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		SEB_Event_List::sort_list( $query );
		$this->assertSame( SEB_Event_Type::DISPLAY_ORDER, $query->get( 'orderby' ) );

		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.

		$_GET['orderby'] = 'title';
		SEB_Event_List::sort_list( $query );
		$this->assertSame( '', $query->get( 'orderby' ) );

		$wp_the_query = $main; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring.
	}

	/**
	 * The column shows the place and the buttons; the first cannot go up and the last cannot go down.
	 */
	public function test_order_column() {
		$a = $this->create_event( 'First' );
		$b = $this->create_event( 'Middle' );
		$c = $this->create_event( 'Last' );

		$columns = SEB_Event_List::add_order_column(
			array(
				'cb'    => '',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', SEB_Event_List::ORDER_COLUMN, 'date' ), array_keys( $columns ) );

		$render = static function ( int $id ): string {
			ob_start();
			SEB_Event_List::render_order_column( SEB_Event_List::ORDER_COLUMN, $id );
			return (string) ob_get_clean();
		};
		$this->assertStringNotContainsString( 'seb-order-button', $render( $a ), 'No buttons while the list is sorted by a column.' );

		$property = new ReflectionProperty( 'SEB_Event_List', 'in_display_order' );
		$property->setAccessible( true );
		$property->setValue( null, true );

		$first = $render( $a );
		$this->assertStringContainsString( '>1</span>', $first );
		$this->assertStringContainsString( 'disabled', $first );
		$this->assertStringNotContainsString( 'direction=up', $first );
		$this->assertStringContainsString( esc_url( SEB_Event_List::move_url( $a, 'down' ) ), $first );
		$this->assertStringContainsString( 'aria-label="Move &quot;First&quot; down"', $first );

		$middle = $render( $b );
		$this->assertStringContainsString( '>2</span>', $middle );
		$this->assertStringNotContainsString( 'disabled', $middle );
		$this->assertSame( 2, substr_count( $middle, '<a ' ) );

		$last = $render( $c );
		$this->assertStringContainsString( 'direction=up', $last );
		$this->assertStringNotContainsString( 'direction=down', $last );

		$this->assertSame( '&mdash;', $render( 0 ), 'Not an event.' );
		ob_start();
		SEB_Event_List::render_order_column( 'title', $a );
		$this->assertSame( '', ob_get_clean(), 'Other columns are left alone.' );
	}
}
