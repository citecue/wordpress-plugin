<?php
/**
 * Capability self-refresh: after a plugin update (or a changed declared map)
 * the plugin re-sends its capabilities from WP-Cron with its own site key.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Connect
 */
class Test_Citecue_Capability_Refresh extends Citecue_Test_Case {

	/**
	 * Connects the site and clears cron and refresh state.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->plugin->settings->update(
			array(
				'api_key'    => self::API_KEY,
				'public_key' => self::PUBLIC_KEY,
			)
		);
		wp_clear_scheduled_hook( Citecue_Connect::REFRESH_HOOK );
		delete_option( Citecue_Connect::REFRESH_ATTEMPTS_OPTION );
	}

	/**
	 * Marks the current version and map as already sent.
	 *
	 * @return void
	 */
	private function mark_sent() {
		$this->plugin->settings->update(
			array(
				'capabilities_sent_version' => CITECUE_VERSION,
				'capabilities_sent_hash'    => Citecue_Connect::capabilities_hash( $this->plugin->settings->declared_capabilities() ),
			)
		);
	}

	public function test_declares_page_folders_but_not_as_a_reconnect_capability() {
		$this->assertTrue( $this->plugin->settings->declared_capabilities()['page_folders'] );
		$this->assertNotContains( 'page_folders', $this->plugin->settings->active_delivery_capabilities() );
	}

	public function test_declares_folder_index_but_not_as_a_reconnect_capability() {
		$this->assertTrue( $this->plugin->settings->declared_capabilities()['folder_index'] );
		$this->assertNotContains( 'folder_index', $this->plugin->settings->active_delivery_capabilities() );
	}

	public function test_upgrade_from_page_folders_sends_moves_without_reconnect() {
		$before = $this->plugin->settings->declared_capabilities();
		unset( $before['page_move'] );
		$this->plugin->settings->update(
			array(
				'capabilities_sent_version' => '1.7.0',
				'capabilities_sent_hash'    => Citecue_Connect::capabilities_hash( $before ),
			)
		);

		$this->plugin->connect->maybe_schedule_capability_refresh();
		$this->assertNotFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
		$this->http->queue( 'capabilities', 200, '{"ok":true}' );
		$this->plugin->connect->refresh_capabilities();

		$request = $this->http->last( 'capabilities' );
		$body    = json_decode( $request['args']['body'], true );
		$this->assertTrue( $body['capabilities']['page_folders'] );
		$this->assertTrue( $body['capabilities']['page_move'] );
		$this->assertNotContains( 'page_move', $this->plugin->settings->active_delivery_capabilities() );
		$this->assertSame( CITECUE_VERSION, $this->plugin->settings->get( 'capabilities_sent_version' ) );
	}

	public function test_upgrade_from_1_9_0_declares_folder_index_without_reconnect() {
		$before = $this->plugin->settings->declared_capabilities();
		unset( $before['folder_index'] );
		$this->plugin->settings->update(
			array(
				'capabilities_sent_version' => '1.9.0',
				'capabilities_sent_hash'    => Citecue_Connect::capabilities_hash( $before ),
			)
		);

		$this->plugin->connect->maybe_schedule_capability_refresh();
		$this->assertNotFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
		$this->http->queue( 'capabilities', 200, '{"ok":true}' );
		$this->plugin->connect->refresh_capabilities();

		$request = $this->http->last( 'capabilities' );
		$body    = json_decode( $request['args']['body'], true );
		$this->assertTrue( $body['capabilities']['folder_index'] );
		$this->assertTrue( $body['capabilities']['page_folders'] );
		$this->assertNotContains( 'folder_index', $this->plugin->settings->active_delivery_capabilities() );
		$this->assertSame( CITECUE_VERSION, $this->plugin->settings->get( 'capabilities_sent_version' ) );
	}

	public function test_scheduled_on_a_version_bump() {
		$this->mark_sent();
		$this->plugin->settings->update( array( 'capabilities_sent_version' => '0.0.1' ) );

		$this->plugin->connect->maybe_schedule_capability_refresh();

		$this->assertNotFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
		$this->assertSame( 0, $this->http->count(), 'never inline' );
	}

	public function test_scheduled_when_the_map_hash_differs() {
		$this->mark_sent();
		$this->plugin->settings->update( array( 'capabilities_sent_hash' => 'stale' ) );

		$this->plugin->connect->maybe_schedule_capability_refresh();

		$this->assertNotFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
	}

	public function test_not_scheduled_when_unchanged() {
		$this->mark_sent();

		$this->plugin->connect->maybe_schedule_capability_refresh();

		$this->assertFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
	}

	public function test_not_scheduled_when_not_connected() {
		$this->plugin->settings->update(
			array(
				'api_key'    => '',
				'public_key' => '',
			)
		);

		$this->plugin->connect->maybe_schedule_capability_refresh();

		$this->assertFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
	}

	public function test_success_stores_version_and_hash_and_resets_attempts() {
		update_option( Citecue_Connect::REFRESH_ATTEMPTS_OPTION, 2 );
		$this->http->queue( 'capabilities', 200, '{"ok":true}' );

		$this->plugin->connect->refresh_capabilities();

		$this->assertSame( CITECUE_VERSION, $this->plugin->settings->get( 'capabilities_sent_version' ) );
		$this->assertSame(
			Citecue_Connect::capabilities_hash( $this->plugin->settings->declared_capabilities() ),
			$this->plugin->settings->get( 'capabilities_sent_hash' )
		);
		$this->assertFalse( get_option( Citecue_Connect::REFRESH_ATTEMPTS_OPTION ) );
		$this->assertFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
	}

	public function test_request_carries_bearer_and_body() {
		$this->http->queue( 'capabilities', 200, '{}' );

		$this->plugin->connect->refresh_capabilities();

		$request = $this->http->last( 'capabilities' );
		$this->assertSame( 'Bearer ' . self::API_KEY, $request['args']['headers']['Authorization'] );
		$this->assertStringEndsWith( '/api/delivery/v2/connect/capabilities', $request['url'] );
		$body = json_decode( $request['args']['body'], true );
		$this->assertSame( $this->plugin->settings->declared_capabilities(), $body['capabilities'] );
		$this->assertTrue( $body['capabilities']['page_folders'] );
	}

	public function test_failures_back_off_1h_6h_then_24h() {
		$this->http->queue( 'capabilities', 503, '' );
		$expected = array( HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS, DAY_IN_SECONDS );

		foreach ( $expected as $i => $delay ) {
			wp_clear_scheduled_hook( Citecue_Connect::REFRESH_HOOK );
			$before = time();
			$this->plugin->connect->refresh_capabilities();
			$next = wp_next_scheduled( Citecue_Connect::REFRESH_HOOK );
			$this->assertNotFalse( $next );
			$this->assertEqualsWithDelta( $before + $delay, $next, 5, 'attempt ' . ( $i + 1 ) );
			$this->assertSame( $i + 1, (int) get_option( Citecue_Connect::REFRESH_ATTEMPTS_OPTION ) );
		}
		$this->assertSame( '', $this->plugin->settings->get( 'capabilities_sent_version' ) );
	}

	public function test_transport_error_reschedules() {
		$this->http->queue_error( 'capabilities' );

		$this->plugin->connect->refresh_capabilities();

		$this->assertNotFalse( wp_next_scheduled( Citecue_Connect::REFRESH_HOOK ) );
	}

	public function test_handler_does_nothing_when_not_connected() {
		$this->plugin->settings->update( array( 'api_key' => '' ) );

		$this->plugin->connect->refresh_capabilities();

		$this->assertSame( 0, $this->http->count() );
	}
}
