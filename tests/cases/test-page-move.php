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

	private function delivery( $action, $command = 'first', $fields = array() ) {
		return $this->post(
			'/page-delivery',
			array_merge(
				array(
					'action'       => $action,
					'external_id'  => 'ans-1',
					'command_id'   => $command,
					'operation_id' => null,
					'site_url'     => home_url( '/' ),
				),
				$fields
			)
		);
	}

	private function expected( $snapshot ) {
		return array(
			'operation_id'         => $snapshot['operation_id'] ?? null,
			'expected_post_id'     => $snapshot['post_id'] ?? null,
			'expected_status'      => $snapshot['status'] ?? null,
			'expected_revision'    => $snapshot['managed_revision'] ?? null,
			'expected_parent_path' => $snapshot['parent_path'] ?? null,
		);
	}

	private function write_page( $snapshot = null ) {
		return $this->expected( $snapshot ) + array(
			'type'    => 'page',
			'title'   => 'An answer',
			'content' => 'The answer',
			'status'  => 'publish',
		);
	}

	private function move_page( $snapshot, $folder = 'articles' ) {
		return $this->expected( $snapshot ) + array(
			'parent_path' => $folder,
			'slug'        => 'answer',
		);
	}

	public function test_private_move_races_a_hand_publish() {
		$id         = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		$old_parent = get_post( $id )->post_parent;
		$observed   = $this->delivery( 'observe' )->get_data();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$response = $this->delivery( 'move_private', 'race', $this->move_page( $observed['current'] ?? null ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( $old_parent, get_post( $id )->post_parent );
		$this->assertSame( 'denied', $response->get_data()['outcome'] );
		$this->assertSame( 'publish', $response->get_data()['current']['status'] );
		$this->assertNull( get_page_by_path( 'articles', OBJECT, 'page' ) );
	}

	public function test_delivery_moves_twice_and_promotes_same_legacy_page() {
		$id = $this->push()->get_data()['post_id'];
		delete_post_meta( $id, '_citecue_page_text_hash' ); // Before the Page text baseline existed.
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$original = $this->delivery( 'observe' )->get_data()['current'];
		$move     = $this->move_page( $original );
		$first    = $this->delivery( 'move_private', 'move-1', $move )->get_data()['current'];
		$this->assertSame( 'draft', $first['status'] );
		$this->assertSame( 'articles', $first['parent_path'] );
		$second = $this->delivery( 'move_private', 'move-2', $this->move_page( $first, 'library' ) )->get_data()['current'];
		$this->assertSame( array( '/articles/answer', '/what-is-acme' ), $second['redirect_paths'] );
		$this->assertFalse( metadata_exists( 'post', $id, '_citecue_page_text_hash' ) );
		$live = $this->delivery( 'upsert', 'promote', $this->write_page( $second ) )->get_data()['current'];
		$this->assertSame( $id, $live['post_id'] );
		$this->assertSame( 'publish', $live['status'] );
		$this->assertSame( home_url( '/library/answer/' ), $live['permalink'] );
		$this->assertGreaterThan( $second['seq'], $live['seq'] );
		$this->assertSame( $second['redirect_paths'], $live['redirect_paths'] );
		$replay = $this->delivery( 'move_private', 'move-1', $move )->get_data();
		$this->assertSame( $first, $replay['receipt'] );
		$this->assertSame( $live, $replay['current'] );
		$this->assertSame( 'applied', $this->delivery( 'resolve', 'move-1' )->get_data()['outcome'] );
		$this->assertSame( 409, $this->delivery( 'move_private', 'move-1', $this->move_page( $original, 'new' ) )->get_status() );
	}

	public function test_delivery_rolls_back_late_promotion_after_status_cap() {
		$this->plugin->settings->update( array( 'ingest_post_status' => 'draft' ) );
		$promote = static function ( $meta_id, $id, $key ) {
			if ( '_citecue_external_id' === $key ) {
				wp_publish_post( $id );
			}
		};
		foreach ( array( null, 'op' ) as $operation ) {
			$fields = array(
				'operation_id'     => $operation,
				'managed_revision' => 'r1',
			) + $this->write_page();
			$key    = $operation ?? 'legacy';
			add_action( 'added_post_meta', $promote, 10, 3 );
			$result = $this->delivery( 'upsert', $key, $fields );
			remove_action( 'added_post_meta', $promote );
			$this->assertSame( 503, $result->get_status() );
			$resolved = $this->delivery( 'resolve', $key )->get_data();
			$this->assertSame( 'cancelled', $resolved['outcome'] );
			$this->assertNull( $resolved['current'] );
		}
	}

	public function test_delivery_rolls_back_late_move_changes() {
		$this->push( array( 'status' => 'draft' ) );
		$before = $this->delivery( 'observe' )->get_data()['current'];
		foreach ( array(
			'post_status' => 'publish',
			'post_name'   => 'changed',
			'post_parent' => 0,
		) as $field => $value ) {
			$change = static function ( $meta_id, $id, $key ) use ( $field, $value ) {
				if ( 0 === strpos( $key, '_citecue_move_path_' ) ) {
					wp_update_post(
						array(
							'ID'   => $id,
							$field => $value,
						)
					);
				}
			};
			add_action( 'added_post_meta', $change, 10, 3 );
			$result = $this->delivery( 'move_private', $field, $this->move_page( $before ) );
			remove_action( 'added_post_meta', $change );
			$this->assertSame( 503, $result->get_status() );
			$resolved = $this->delivery( 'resolve', $field )->get_data();
			$this->assertSame( 'cancelled', $resolved['outcome'] );
			$this->assertSame( $before, $resolved['current'] );
			$this->assertNull( get_page_by_path( 'articles', OBJECT, 'page' ) );
		}
	}

	public function test_delivery_requires_the_new_text_baseline_to_be_stored() {
		add_filter(
			'update_post_metadata',
			static function ( $check, $id, $key ) {
				return '_citecue_page_text_hash' === $key ? false : $check;
			},
			10,
			3
		);
		$this->assertSame( 503, $this->delivery( 'upsert', 'missing', $this->write_page() )->get_status() );
		$this->assertNull( $this->delivery( 'observe' )->get_data()['current'] );
	}

	public function test_delivery_rejects_legacy_page_text_edits_before_observation() {
		$id = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		foreach ( array( 'post_title', 'post_excerpt' ) as $field ) {
			$original = get_post( $id )->$field;
			wp_update_post(
				array(
					'ID'   => $id,
					$field => 'Edited by owner',
				)
			);
			$snapshot = $this->delivery( 'observe' )->get_data()['current'];
			$this->assertFalse( $snapshot['ownership_valid'] );
			$this->assertSame( 'denied', $this->delivery( 'upsert', $field, $this->write_page( $snapshot ) )->get_data()['outcome'] );
			$this->assertSame( 'denied', $this->delivery( 'move_private', $field . '-move', $this->move_page( $snapshot ) )->get_data()['outcome'] );
			$this->assertSame( 'Edited by owner', get_post( $id )->$field );
			wp_update_post(
				array(
					'ID'   => $id,
					$field => $original,
				)
			);
		}
	}

	public function test_delivery_managed_binding_and_maximum_status() {
		$fields = array_merge(
			$this->write_page(),
			array(
				'operation_id'     => 'op',
				'managed_revision' => 'r1',
				'slug'             => 'answer',
			)
		);
		$this->plugin->settings->update( array( 'ingest_post_status' => 'draft' ) );
		$draft = $this->delivery( 'upsert', 'create', $fields )->get_data()['current'];
		$this->assertSame( 'draft', $draft['status'] );
		$this->assertSame( 'op', $draft['operation_id'] );
		$move = $this->move_page( $draft );
		$this->assertSame( 'denied', $this->delivery( 'move_private', 'other', array( 'operation_id' => 'wrong' ) + $move )->get_data()['outcome'] );
		$moved = $this->delivery( 'move_private', 'move', $move )->get_data()['current'];
		$this->assertSame( 'articles', $moved['parent_path'] );
		$this->assertSame( 'r1', $moved['managed_revision'] );
		$this->plugin->settings->update( array( 'ingest_post_status' => 'publish' ) );
		$live = $this->delivery( 'upsert', 'promote', $this->write_page( $moved ) + array( 'managed_revision' => 'r2' ) )->get_data()['current'];
		$this->assertSame( 'publish', $live['status'] );
		$this->assertSame( 'r2', $live['managed_revision'] );
		$this->assertTrue( $live['ownership_valid'] );
		$this->assertSame( $draft['post_id'], $live['post_id'] );
	}

	public function test_delivery_observe_does_not_cancel_but_resolve_blocks_late_creation() {
		$this->assertTrue( $this->post( '/capabilities', array() )->get_data()['page_delivery_v1'] );
		$this->assertSame( 'unknown', $this->delivery( 'observe', 'late' )->get_data()['outcome'] );
		$this->assertSame( 'cancelled', $this->delivery( 'resolve', 'late' )->get_data()['outcome'] );
		$this->assertSame( 'cancelled', $this->delivery( 'upsert', 'late', $this->write_page() )->get_data()['outcome'] );
		$this->assertNull( $this->delivery( 'observe' )->get_data()['current'] );
		$this->assertSame( 'applied', $this->delivery( 'upsert', 'first', $this->write_page() )->get_data()['outcome'] );
		$this->assertSame( 'denied', $this->delivery( 'upsert', 'duplicate', $this->write_page() )->get_data()['outcome'] );
	}

	public function test_delivery_exact_preconditions_and_editor_changes() {
		$id       = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		$observed = $this->delivery( 'observe' )->get_data()['current'];
		$fields   = $this->move_page( $observed );
		foreach ( array(
			'expected_post_id'     => 99999,
			'expected_parent_path' => 'other',
			'expected_revision'    => 'other',
			'external_id'          => 'ANS-1',
		) as $key => $value ) {
			$this->assertSame( 409, $this->delivery( 'move_private', $key, array( $key => $value ) + $fields )->get_status() );
		}
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Edited',
			)
		);
		$edited = $this->delivery( 'observe' )->get_data()['current'];
		$this->assertFalse( $edited['ownership_valid'] );
		$this->assertSame( 'denied', $this->delivery( 'upsert', 'edited', $this->write_page( $edited ) )->get_data()['outcome'] );
		wp_trash_post( $id );
		$this->assertSame( 'denied', $this->delivery( 'move_private', 'trashed', $fields )->get_data()['outcome'] );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertNull( get_page_by_path( 'articles', OBJECT, 'page' ) );
		$this->stamp = -500;
		$this->assertSame( 401, $this->delivery( 'resolve' )->get_status() );
	}

	public function test_delivery_refusal_is_terminal_and_ordinary_plain_link_is_preserved() {
		$fields = $this->write_page() + array(
			'parent_path' => 'category',
			'slug'        => 'answer',
		);
		$result = $this->delivery( 'upsert', 'folder', $fields )->get_data();
		$this->assertSame( 'refused', $result['outcome'] );
		$this->assertSame( 'folder_conflict', $result['reason'] );
		$this->assertNull( $result['current'] );
		$this->assertSame( $result, $this->delivery( 'resolve', 'folder' )->get_data() );
		$this->set_permalink_structure( '' );
		$page = $this->delivery( 'upsert', 'fallback', $this->write_page() )->get_data()['current'];
		$this->assertSame( home_url( '/?page_id=' . $page['post_id'] ), $page['permalink'] );
	}

	public function test_resolve_restores_only_missing_history_of_the_same_private_move() {
		$id       = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		$before   = $this->delivery( 'observe' )->get_data()['current'];
		$receipt  = $this->delivery( 'move_private', 'repair', $this->move_page( $before ) )->get_data()['receipt'];
		$path     = $receipt['redirect_paths'][0];
		$key      = '_citecue_move_path_' . hash( 'sha256', $path );
		$other_id = self::factory()->post->create();
		delete_post_meta( $id, $key );
		add_post_meta( $other_id, $key, $path );
		$this->assertSame( array(), $this->delivery( 'resolve', 'repair' )->get_data()['current']['redirect_paths'] );
		$this->assertFalse( metadata_exists( 'post', $id, $key ) );
		delete_post_meta( $other_id, $key );
		$this->delivery( 'resolve', 'repair', array( 'operation_id' => 'different' ) );
		$this->assertFalse( metadata_exists( 'post', $id, $key ) );
		$this->assertSame( $receipt, $this->delivery( 'resolve', 'repair' )->get_data()['current'] );
		$this->assertSame( $receipt, $this->delivery( 'resolve', 'repair' )->get_data()['current'] );
		$this->delivery( 'move_private', 'newer', $this->move_page( $receipt, 'library' ) );
		delete_post_meta( $id, $key );
		$this->delivery( 'resolve', 'repair' );
		$this->assertFalse( metadata_exists( 'post', $id, $key ) );
	}

	public function test_private_move_refuses_another_pages_history_before_moving() {
		$id       = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		$before   = $this->delivery( 'observe' )->get_data()['current'];
		$path     = untrailingslashit( wp_parse_url( $before['permalink'], PHP_URL_PATH ) );
		$key      = '_citecue_move_path_' . hash( 'sha256', $path );
		$other_id = self::factory()->post->create(
			array(
				'post_status' => 'trash',
				'post_type'   => 'page',
			)
		);
		add_post_meta( $other_id, $key, $path );
		$response = $this->delivery( 'move_private', 'occupied', $this->move_page( $before ) );
		$this->assertSame( 409, $response->get_status() );
		$result = $response->get_data();
		$this->assertSame( 'refused', $result['outcome'] );
		$this->assertSame( 'slug_taken', $result['reason'] );
		$this->assertSame( $before, $result['current'] );
		$this->assertSame( $result, $this->delivery( 'resolve', 'occupied' )->get_data() );
		$this->assertFalse( metadata_exists( 'post', $id, $key ) );
		$this->assertSame( $path, get_post_meta( $other_id, $key, true ) );
		$this->assertNull( get_page_by_path( 'articles', OBJECT, 'page' ) );
	}

	public function test_delivery_rolls_back_silent_redirect_storage_failure() {
		$id     = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		$before = $this->delivery( 'observe' )->get_data()['current'];
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $key ) {
				return 0 === strpos( $key, '_citecue_move_path_' ) ? true : $check;
			},
			10,
			3
		);
		$response = $this->delivery( 'move_private', 'silent', $this->move_page( $before ) );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( 0, (int) get_post( $id )->post_parent );
		$this->assertSame( 'cancelled', $this->delivery( 'resolve', 'silent' )->get_data()['outcome'] );
	}

	public function test_delivery_rolls_back_after_redirect_storage_failure() {
		$id     = $this->push( array( 'status' => 'draft' ) )->get_data()['post_id'];
		$before = $this->delivery( 'observe' )->get_data()['current'];
		add_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $key ) {
				return 0 === strpos( $key, '_citecue_move_path_' ) ? false : $check;
			},
			10,
			3
		);
		$response = $this->delivery( 'move_private', 'failed', $this->move_page( $before ) );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( 0, (int) get_post( $id )->post_parent );
		$this->assertNull( get_page_by_path( 'articles', OBJECT, 'page' ) );
		$result = $this->delivery( 'resolve', 'failed' )->get_data();
		$this->assertSame( 'cancelled', $result['outcome'] );
		$this->assertSame( $before, $result['current'] );
	}

	public function test_delivery_disallows_force_site_mismatch_and_in_place_retargeting() {
		$this->assertSame( 400, $this->delivery( 'upsert', 'a', array( 'force' => true ) + $this->write_page() )->get_status() );
		$this->assertSame( 400, $this->delivery( 'upsert', 'b', array( 'site_url' => home_url( '/elsewhere' ) ) + $this->write_page() )->get_status() );
		$live = $this->delivery( 'upsert', 'create', $this->write_page() + array( 'slug' => 'answer' ) )->get_data()['current'];
		$this->assertSame( 400, $this->delivery( 'upsert', 'rename', $this->write_page( $live ) + array( 'slug' => 'new' ) )->get_status() );
		$this->assertSame( 'denied', $this->delivery( 'move_private', 'move', $this->move_page( $live ) )->get_data()['outcome'] );
		$this->assertSame( $live, $this->delivery( 'observe' )->get_data()['current'] );
	}

	public function test_delivery_refused_managed_creation_preserves_the_occupied_page() {
		$existing = $this->push(
			array(
				'external_id' => 'other',
				'parent_path' => 'articles',
			)
		)->get_data();
		$fields   = array_merge(
			$this->write_page(),
			array(
				'operation_id'     => 'op',
				'managed_revision' => 'r1',
				'parent_path'      => 'articles',
				'slug'             => 'what-is-acme',
			)
		);
		$result   = $this->delivery( 'upsert', 'collision', $fields )->get_data();
		$this->assertSame( 'slug_taken', $result['reason'] );
		$this->assertNull( $result['current'] );
		$fields['slug']             = 'what-is-acme-2';
		$fields['managed_revision'] = 'r2';
		$stored                     = $this->delivery( 'upsert', 'suffix', $fields )->get_data()['current'];
		$this->assertNotSame( $existing['post_id'], $stored['post_id'] );
		$this->assertSame( 'what-is-acme-2', $stored['slug'] );
		$this->assertSame( 'articles', $stored['parent_path'] );
		$this->assertSame( 'refused', $this->delivery( 'resolve', 'collision' )->get_data()['outcome'] );
	}

	public function test_delivery_cannot_raise_maximum_status_via_save_hook() {
		$this->plugin->settings->update( array( 'ingest_post_status' => 'draft' ) );
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) {
				$data['post_status'] = 'publish';
				return $data;
			}
		);
		$this->assertSame( 503, $this->delivery( 'upsert', 'blocked', $this->write_page() )->get_status() );
		$this->assertNull( $this->delivery( 'resolve', 'blocked' )->get_data()['current'] );
	}
}
