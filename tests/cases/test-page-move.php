<?php
/**
 * Page folders: pushes of new pages into a folder, and the slug check.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Page_Folders
 * @covers Citecue_Ingest::handle_slug_check
 */
class Test_Citecue_Page_Move extends Citecue_Test_Case {

	const SECRET = 'cws_testsecret0123456789';

	/**
	 * Request counter, so every signature is fresh.
	 *
	 * @var int
	 */
	private $stamp = 0;

	/**
	 * Boots a REST server with ingest enabled and pretty permalinks.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server, $wp_rewrite;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->plugin->settings->update(
			array(
				'ingest_enabled'     => true,
				'ingest_secret'      => self::SECRET,
				'ingest_post_status' => 'publish',
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		$this->plugin->reporter->set_spawner( '__return_null' );
		// WordPress's test runner already owns a surrounding transaction.
		add_filter( 'query', array( $this, 'nested_transaction' ) );
	}

	/**
	 * Maps the command's transaction onto a savepoint.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function nested_transaction( $query ) {
		$map = array(
			'START TRANSACTION' => 'SAVEPOINT citecue_test_command',
			'COMMIT'            => 'RELEASE SAVEPOINT citecue_test_command',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT citecue_test_command',
		);
		return isset( $map[ $query ] ) ? $map[ $query ] : $query;
	}

	/**
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'nested_transaction' ) );
		$this->plugin->reporter->set_spawner( null );
		parent::tear_down();
	}

	/**
	 * Sends a signed request.
	 *
	 * @param string $route   Route under citecue/v1.
	 * @param array  $params  Body.
	 * @param bool   $signed  Whether to sign it.
	 * @return WP_REST_Response
	 */
	private function post( $route, array $params, $signed = true ) {
		$body      = wp_json_encode( $params );
		$timestamp = time() + ++$this->stamp;
		$request   = new WP_REST_Request( 'POST', '/citecue/v1' . $route );
		$request->set_header( 'content-type', 'application/json' );
		if ( $signed ) {
			$request->set_header( 'x-citecue-timestamp', (string) $timestamp );
			$request->set_header( 'x-citecue-signature', 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, self::SECRET ) );
		}
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	/**
	 * Pushes a page.
	 *
	 * @param array $changes Overrides.
	 * @return WP_REST_Response
	 */
	private function push( array $changes = array() ) {
		return $this->post(
			'/content',
			array_merge(
				array(
					'external_id' => 'ans-1',
					'type'        => 'page',
					'title'       => 'What is Acme?',
					'content'     => '<p>A company.</p>',
					'slug'        => 'what-is-acme',
					'status'      => 'publish',
				),
				$changes
			)
		);
	}

	/** @return void */
	public function test_signed_move_and_stable_replay() {
		$id     = $this->push()->get_data()['post_id'];
		$params = array(
			'external_id'          => 'ans-1',
			'parent_path'          => 'resources/guides',
			'slug'                 => 'answer',
			'expected_parent_path' => '',
		);
		$this->assertSame( 401, $this->post( '/move', $params, false )->get_status() );
		$response = $this->post( '/move', $params );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( $id, $data['post_id'] );
		$this->assertSame( home_url( '/what-is-acme/' ), $data['previous_permalink'] );
		$this->assertSame( home_url( '/resources/guides/answer/' ), $data['permalink'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 1, $data['seq'] );
		$this->plugin->reporter->build( get_post( $id ) );
		$this->assertSame( $data, $this->post( '/move', $params )->get_data() );
	}

	/** @return void */
	public function test_source_fence_and_slug_conflict_leave_state_unchanged() {
		$id     = $this->push()->get_data()['post_id'];
		$params = array(
			'external_id'          => 'ans-1',
			'parent_path'          => 'resources',
			'slug'                 => 'answer',
			'expected_parent_path' => 'old',
		);
		$this->assertSame( 'citecue_moved_elsewhere', $this->post( '/move', $params )->get_data()['code'] );
		$params['expected_parent_path'] = '';
		$params['slug']                 = 'Bad Slug';
		$this->assertSame( 'citecue_slug_taken', $this->post( '/move', $params )->get_data()['code'] );
		$this->assertSame( 0, (int) get_post( $id )->post_parent );
		$this->assertNull( get_page_by_path( 'resources', OBJECT, 'page' ) );
	}

	/** @return void */
	public function test_draft_root_move_and_managed_ownership_survive() {
		$response = $this->push(
			array(
				'operation_id'      => 'op-1',
				'command_id'        => 'cmd-1',
				'managed_revision'  => 'rev-1',
				'expected_revision' => null,
				'status'            => 'draft',
				'parent_path'       => 'library',
			)
		);
		$id       = $response->get_data()['post_id'];
		$before   = get_post_meta( $id, '_citecue_managed', true );
		$result   = $this->post(
			'/move',
			array(
				'external_id'          => 'ans-1',
				'parent_path'          => '',
				'slug'                 => 'new-answer',
				'expected_parent_path' => 'library',
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( home_url( '/new-answer/' ), $result->get_data()['permalink'] );
		$managed = get_post_meta( $id, '_citecue_managed', true );
		$this->assertSame( $before['operation_id'], $managed['operation_id'] );
		$this->assertSame( $before['managed_revision'], $managed['managed_revision'] );
		$this->assertTrue( Citecue_Managed_Content::owns( get_post( $id ), $managed ) );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'manual',
			)
		);
		$this->assertSame( '', get_post_meta( $id, '_citecue_move_receipt', true ) );
		$this->assertSame(
			'citecue_edited_locally',
			$this->post(
				'/move',
				array(
					'external_id' => 'ans-1',
					'parent_path' => '',
					'slug'        => 'another',
				)
			)->get_data()['code']
		);
	}

	/** @return void */
	public function test_failed_receipt_rolls_back_page_folders_sequence_and_history() {
		$id = $this->push()->get_data()['post_id'];
		add_filter(
			'add_post_metadata',
			function ( $check, $object_id, $key ) {
				return '_citecue_move_receipt' === $key ? false : $check;
			},
			10,
			3
		);
		$result = $this->post(
			'/move',
			array(
				'external_id' => 'ans-1',
				'parent_path' => 'new/deep',
				'slug'        => 'answer',
			)
		);
		$this->assertSame( 503, $result->get_status() );
		$this->assertSame( 'what-is-acme', get_post( $id )->post_name );
		$this->assertSame( 0, (int) get_post( $id )->post_parent );
		$this->assertNull( get_page_by_path( 'new', OBJECT, 'page' ) );
		$this->assertSame( 0, $this->plugin->reporter->current_seq( $id ) );
		$this->assertSame( '', get_post_meta( $id, '_citecue_move_receipt', true ) );
	}

	/** @return void */
	public function test_children_and_exact_identity_are_fenced() {
		$id = $this->push()->get_data()['post_id'];
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $id,
			)
		);
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => 'new',
			'slug'        => 'answer',
		);
		$this->assertSame( 'citecue_folder_conflict', $this->post( '/move', $params )->get_data()['code'] );
		$params['external_id'] = 'ANS-1';
		$this->assertSame( 404, $this->post( '/move', $params )->get_status() );
		$params['external_id'] = 'ans-1';
		$duplicate             = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $duplicate, '_citecue_external_id', 'ans-1' );
		$this->assertSame( 404, $this->post( '/move', $params )->get_status() );
	}

	/** @return void */
	public function test_folder_lock_contention_and_stale_replacement() {
		$this->push();
		$key = 'citecue_folder_lock_' . md5( 'new' );
		add_option( $key, time(), '', 'no' );
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => 'new',
			'slug'        => 'answer',
		);
		$this->assertSame( 'citecue_busy', $this->post( '/move', $params )->get_data()['code'] );
		update_option( $key, time() - 120 );
		$this->assertSame( 200, $this->post( '/move', $params )->get_status() );
		$this->assertFalse( get_option( $key ) );
	}

	/** @return void */
	public function test_return_move_replaces_receipt_and_ignores_revisions() {
		$id     = $this->push()->get_data()['post_id'];
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => 'new',
			'slug'        => 'answer',
		);
		$this->assertSame( 200, $this->post( '/move', $params )->get_status() );
		wp_save_post_revision( $id );
		$params['parent_path'] = '';
		$params['slug']        = 'what-is-acme';
		$result                = $this->post( '/move', $params );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( home_url( '/new/answer/' ), $result->get_data()['previous_permalink'] );
		$this->assertSame( 2, $result->get_data()['seq'] );
	}

	/** @return void */
	public function test_report_delivery_is_deferred_and_receipt_stable_after_callback() {
		update_option( 'home', 'https://example.org' );
		$this->plugin->settings->update( array( 'api_key' => self::API_KEY ) );
		$this->plugin->reporter->set_spawner( '__return_null' );
		$id        = $this->push(
			array(
				'source'      => 'citecue_autofix:ans-1',
				'status'      => 'draft',
				'parent_path' => 'library',
			)
		)->get_data()['post_id'];
		$scheduled = 0;
		$this->plugin->reporter->set_spawner(
			function () use ( &$scheduled, $id ) {
				++$scheduled;
				$this->assertIsArray( get_post_meta( $id, '_citecue_move_receipt', true ) );
			}
		);
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => '',
			'slug'        => 'answer',
		);
		$result = $this->post( '/move', $params );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 1, $scheduled );
		$report = $this->plugin->reporter->build( get_post( $id ) );
		$this->assertSame( home_url( '/answer/' ), $report['permalink'] );
		$this->assertSame( $result->get_data(), $this->post( '/move', $params )->get_data() );
		$this->assertSame( 1, $scheduled );
	}

	/** @return void */
	public function test_malformed_body_and_cross_route_payload_are_refused() {
		$this->push();
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => 'new',
			'slug'        => 'answer',
		);
		$this->assertSame( 400, $this->post( '/move', array_merge( $params, array( 'content' => 'signed content payload' ) ) )->get_status() );
		$this->assertSame( 400, $this->post( '/move', array_merge( $params, array( 'slug' => '' ) ) )->get_status() );
		$this->assertSame( 400, $this->post( '/move', array_merge( $params, array( 'expected_parent_path' => null ) ) )->get_status() );
		$this->assertSame( 'citecue_bad_parent_path', $this->post( '/move', array_merge( $params, array( 'parent_path' => '/new/' ) ) )->get_data()['code'] );
	}

	/** @return void */
	public function test_lock_loss_after_save_rolls_back() {
		$id  = $this->push()->get_data()['post_id'];
		$key = 'citecue_folder_lock_' . md5( 'new' );
		add_action(
			'post_updated',
			function ( $updated ) use ( $id, $key ) {
				if ( $updated === $id ) {
					update_option( $key, time() . ':replacement' );
				}
			}
		);
		$result = $this->post(
			'/move',
			array(
				'external_id' => 'ans-1',
				'parent_path' => 'new',
				'slug'        => 'answer',
			)
		);
		$this->assertSame( 503, $result->get_status() );
		$this->assertSame( 'what-is-acme', get_post( $id )->post_name );
		$this->assertNull( get_page_by_path( 'new', OBJECT, 'page' ) );
	}

	/** @return void */
	public function test_unavailable_named_lock_fails_closed() {
		$this->push();
		add_filter(
			'query',
			function ( $query ) {
				return false !== strpos( $query, 'SELECT GET_LOCK(' ) ? 'SELECT NULL' : $query;
			}
		);
		$this->assertSame(
			'citecue_busy',
			$this->post(
				'/move',
				array(
					'external_id' => 'ans-1',
					'parent_path' => 'new',
					'slug'        => 'answer',
				)
			)->get_data()['code']
		);
	}

	/** @return void */
	public function test_self_parent_and_taken_slug_create_nothing() {
		$id     = $this->push()->get_data()['post_id'];
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => 'what-is-acme/deep',
			'slug'        => 'answer',
		);
		$this->assertSame( 'citecue_folder_conflict', $this->post( '/move', $params )->get_data()['code'] );
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'answer',
			)
		);
		$params['parent_path'] = '';
		$this->assertSame( 'citecue_slug_taken', $this->post( '/move', $params )->get_data()['code'] );
		$this->assertSame( 0, (int) get_post( $id )->post_parent );
		$this->assertSame( 0, $this->plugin->reporter->current_seq( $id ) );
	}

	/** @return void */
	public function test_subdirectory_install_uses_hierarchy_for_source_fence() {
		update_option( 'home', 'https://example.org/site' );
		$id     = $this->push( array( 'parent_path' => 'old' ) )->get_data()['post_id'];
		$result = $this->post(
			'/move',
			array(
				'external_id'          => 'ans-1',
				'parent_path'          => 'new',
				'slug'                 => 'answer',
				'expected_parent_path' => 'old',
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'https://example.org/site/new/answer/', $result->get_data()['permalink'] );
		$this->assertSame( $id, $result->get_data()['post_id'] );
	}

	/** @return void */
	public function test_signature_is_single_use() {
		$this->push();
		$body      = wp_json_encode(
			array(
				'external_id' => 'ans-1',
				'parent_path' => 'new',
				'slug'        => 'answer',
			)
		);
		$timestamp = time() + 50;
		$request   = new WP_REST_Request( 'POST', '/citecue/v1/move' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-citecue-timestamp', (string) $timestamp );
		$request->set_header( 'x-citecue-signature', 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, self::SECRET ) );
		$request->set_body( $body );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 401, rest_do_request( $request )->get_status() );
	}

	/** @return void */
	public function test_transaction_disables_reconnect_and_restores_it_on_every_exit() {
		global $wpdb;
		$id       = $this->push()->get_data()['post_id'];
		$original = $wpdb->reconnect_retries;
		$seen     = 0;
		add_action(
			'pre_post_update',
			function ( $updated ) use ( $id, &$seen ) {
				global $wpdb;
				if ( $updated === $id ) {
					++$seen;
					$this->assertSame( 0, $wpdb->reconnect_retries );
				}
			}
		);
		$params = array(
			'external_id' => 'ans-1',
			'parent_path' => 'new',
			'slug'        => 'answer',
		);
		$this->assertSame( 200, $this->post( '/move', $params )->get_status() );
		$this->assertSame( $original, $wpdb->reconnect_retries );
		add_filter(
			'update_post_metadata',
			function ( $check, $object_id, $key ) {
				return '_citecue_move_receipt' === $key ? false : $check;
			},
			10,
			3
		);
		$params['slug'] = 'another';
		$this->assertSame( 503, $this->post( '/move', $params )->get_status() );
		$this->assertSame( $original, $wpdb->reconnect_retries );
		$this->assertSame( 'answer', get_post( $id )->post_name );
		$this->assertSame( 2, $seen );
	}

	/** @return void */
	public function test_missing_parent_still_checks_publish_safe_slug() {
		$id = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		foreach ( array( 'feed', 'embed', '123' ) as $slug ) {
			$result = $this->post(
				'/move',
				array(
					'external_id' => 'ans-1',
					'parent_path' => 'new',
					'slug'        => $slug,
				)
			);
			$this->assertSame( 409, $result->get_status() );
			$this->assertSame( 'citecue_slug_taken', $result->get_data()['code'] );
			$this->assertNull( get_page_by_path( 'new', OBJECT, 'page' ) );
		}
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'answer',
			)
		);
		$result = $this->post(
			'/move',
			array(
				'external_id' => 'ans-1',
				'parent_path' => 'new',
				'slug'        => 'answer',
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}
}
