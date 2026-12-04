<?php
/**
 * Conditional native publication contract and owner precedence.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Managed_Content
 */
class Test_Citecue_Managed_Content extends Citecue_Test_Case {
	const SECRET = 'cws_conditional_test';
	/** @var int Fresh signature offset. */
	private $stamp = 0;

	public function set_up() {
		parent::set_up();
		$this->plugin->reporter->set_spawner( static function () {} );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->plugin->settings->update(
			array(
				'ingest_enabled'     => true,
				'ingest_secret'      => self::SECRET,
				'ingest_post_status' => 'publish',
			)
		);
		// WordPress's test runner already owns a surrounding transaction.
		add_filter( 'query', array( $this, 'nested_transaction' ) );
	}

	public function nested_transaction( $query ) {
		$map = array(
			'START TRANSACTION' => 'SAVEPOINT citecue_test_command',
			'COMMIT'            => 'RELEASE SAVEPOINT citecue_test_command',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT citecue_test_command',
		);
		return isset( $map[ $query ] ) ? $map[ $query ] : $query;
	}

	public function tear_down() {
		remove_filter( 'query', array( $this, 'nested_transaction' ) );
		$this->plugin->reporter->set_spawner( null );
		parent::tear_down();
	}

	private function send( array $changes = array(), $route = '/content' ) {
		$params    = array_merge(
			array(
				'external_id'       => 'optp_1',
				'operation_id'      => 'draft_1',
				'command_id'        => 'create_1',
				'expected_revision' => null,
				'managed_revision'  => 'rev_1',
				'type'              => 'page',
				'title'             => 'An answer',
				'content'           => '<p>The answer.</p>',
				'status'            => 'publish',
				'source'            => 'citecue_autofix:optp_1',
			),
			$changes
		);
		$body      = wp_json_encode( $params );
		$timestamp = time() + ++$this->stamp;
		$request   = new WP_REST_Request( 'POST', '/citecue/v1' . $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-citecue-timestamp', (string) $timestamp );
		$request->set_header( 'x-citecue-signature', 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, self::SECRET ) );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	public function test_stale_settings_cache_cannot_publish_above_current_cap() {
		$this->assertSame( 'publish', $this->plugin->settings->get( 'ingest_post_status' ) );
		$stored                       = get_option( Citecue_Settings::OPTION );
		$stored['ingest_post_status'] = 'draft';
		update_option( Citecue_Settings::OPTION, $stored );
		$response = $this->send();
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'draft', $response->get_data()['status'] );
	}

	public function test_stale_settings_cache_cannot_write_after_revocation() {
		$this->assertTrue( (bool) $this->plugin->settings->get( 'ingest_enabled' ) );
		$stored                   = get_option( Citecue_Settings::OPTION );
		$stored['ingest_enabled'] = false;
		update_option( Citecue_Settings::OPTION, $stored );
		$this->assertSame( 403, $this->send()->get_status() );
		$this->assertCount( 0, get_posts( array( 'post_type' => 'page' ) ) );
	}

	public function test_collation_equivalent_identifiers_share_an_advisory_lock() {
		$this->assertSame( Citecue_Managed_Content::lock_name( 'OPTp_1' ), Citecue_Managed_Content::lock_name( 'optP_1' ) );
	}

	public function test_concurrent_case_variant_create_waits_for_same_database_lock() {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- A second connection is required to exercise the advisory lock.
		$other = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$lock  = Citecue_Managed_Content::lock_name( 'OPTP_1' );
		$stmt  = $other->prepare( 'SELECT GET_LOCK(?, 1)' );
		$stmt->bind_param( 's', $lock );
		$stmt->execute();
		$this->assertSame( 1, (int) $stmt->get_result()->fetch_row()[0] );
		try {
			$response = $this->send();
			$this->assertSame( 503, $response->get_status() );
			$this->assertCount( 0, get_posts( array( 'post_type' => 'page' ) ) );
		} finally {
			$stmt = $other->prepare( 'SELECT RELEASE_LOCK(?)' );
			$stmt->bind_param( 's', $lock );
			$stmt->execute();
			$other->close();
		}
		$this->assertSame( 201, $this->send()->get_status() );
	}

	public function test_legacy_update_invalidates_ownership() {
		$id        = $this->send()->get_data()['post_id'];
		$body      = wp_json_encode(
			array(
				'external_id' => 'optp_1',
				'type'        => 'page',
				'title'       => 'Manual',
				'content'     => 'Manual content',
				'status'      => 'draft',
			)
		);
		$timestamp = time() + ++$this->stamp;
		$request   = new WP_REST_Request( 'POST', '/citecue/v1/content' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-citecue-timestamp', (string) $timestamp );
		$request->set_header( 'x-citecue-signature', 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, self::SECRET ) );
		$request->set_body( $body );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $id, $response->get_data()['post_id'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertFalse( get_post_meta( $id, '_citecue_managed', true )['ownership_valid'] );
	}

	public function test_retry_returns_receipt_without_another_page_or_revision() {
		$first = $this->send();
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 'publish', $first->get_data()['status'] );
		$this->assertSame( $first->get_data(), $this->send()->get_data() );
		$this->assertCount( 1, get_posts( array( 'post_type' => 'page' ) ) );
		$this->assertSame( 409, $this->send( array( 'title' => 'Changed' ) )->get_status() );
	}

	public function test_cap_restoration_promotes_same_copy_and_conditional_undo_restores_draft() {
		$this->plugin->settings->update( array( 'ingest_post_status' => 'pending' ) );
		$first = $this->send()->get_data();
		$this->assertSame( 'pending', $first['status'] );
		$this->assertFalse( $this->send( array(), '/capabilities' )->get_data()['publish_live'] );
		$this->plugin->settings->update( array( 'ingest_post_status' => 'publish' ) );
		$this->assertTrue( $this->send( array(), '/capabilities' )->get_data()['publish_live'] );
		$promoted = $this->send(
			array(
				'command_id'        => 'promote_1',
				'expected_revision' => 'rev_1',
				'managed_revision'  => 'rev_2',
			)
		);
		$this->assertSame( 200, $promoted->get_status() );
		$this->assertSame( $first['post_id'], $promoted->get_data()['post_id'] );
		$this->assertSame( 'publish', $promoted->get_data()['status'] );
		$undone = $this->send(
			array(
				'action'            => 'undo',
				'command_id'        => 'undo_1',
				'expected_revision' => 'rev_2',
				'managed_revision'  => 'rev_3',
			)
		);
		$this->assertSame( 'draft', $undone->get_data()['status'] );
		// A delayed original create is only a receipt; it cannot re-publish.
		$this->send();
		$this->assertSame( 'draft', get_post_status( $first['post_id'] ) );
	}

	public function test_identical_owner_save_revokes_promotion_and_undo_and_marker() {
		$id = $this->send()->get_data()['post_id'];
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => get_post( $id )->post_content,
			)
		);
		foreach ( array( 'upsert', 'undo' ) as $action ) {
			$result = $this->send(
				array(
					'action'            => $action,
					'command_id'        => $action,
					'expected_revision' => 'rev_1',
					'managed_revision'  => 'rev_2',
				)
			);
			$this->assertSame( 'citecue_revision_conflict', $result->get_data()['code'] );
		}
		$observed = $this->send(
			array(
				'action'     => 'observe',
				'command_id' => 'observe',
			)
		)->get_data();
		$this->assertFalse( $observed['ownership_valid'] );
		$this->assertSame( 'publish', $observed['status'] );
		$this->go_to( get_permalink( $id ) );
		the_post();
		$this->assertStringNotContainsString( 'citecue-publication:', apply_filters( 'the_content', get_post( $id )->post_content ) );
	}

	public function test_unpublish_and_trash_are_owner_decisions() {
		$id = $this->send()->get_data()['post_id'];
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame(
			409,
			$this->send(
				array(
					'command_id'        => 'promote',
					'expected_revision' => 'rev_1',
					'managed_revision'  => 'rev_2',
				)
			)->get_status()
		);
		wp_trash_post( $id );
		$this->assertSame(
			410,
			$this->send(
				array(
					'command_id'        => 'undo',
					'action'            => 'undo',
					'expected_revision' => 'rev_1',
					'managed_revision'  => 'rev_2',
				)
			)->get_status()
		);
	}

	public function test_unrelated_operation_and_stale_revision_cannot_write() {
		$this->send();
		$this->assertSame( 'citecue_operation_conflict', $this->send( array( 'operation_id' => 'other' ) )->get_data()['code'] );
		$this->assertSame(
			'citecue_revision_conflict',
			$this->send(
				array(
					'command_id'        => 'stale',
					'expected_revision' => 'wrong',
					'managed_revision'  => 'rev_2',
				)
			)->get_data()['code']
		);
		$this->assertSame( 'citecue_invalid_operation', $this->send( array( 'force' => true ) )->get_data()['code'] );
		$this->assertSame(
			404,
			$this->send(
				array(
					'action'       => 'observe',
					'external_id'  => 'absent',
					'operation_id' => 'absent_operation',
				)
			)->get_status()
		);
	}

	public function test_deleted_copy_is_not_recreated_by_a_new_command() {
		$id = $this->send()->get_data()['post_id'];
		wp_delete_post( $id, true );
		$this->assertSame( 410, $this->send( array( 'command_id' => 'new_create' ) )->get_status() );
		$this->assertSame(
			410,
			$this->send(
				array(
					'action'     => 'observe',
					'command_id' => 'observe',
				)
			)->get_status()
		);
	}

	public function test_failed_post_hook_rolls_back_page_and_command_for_safe_retry() {
		$fail = static function () {
			throw new RuntimeException( 'injected_after_insert' );
		};
		add_action( 'wp_after_insert_post', $fail );
		try {
			$this->send();
			$this->fail( 'Expected injected failure' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'injected_after_insert', $error->getMessage() );
		} finally {
			remove_action( 'wp_after_insert_post', $fail );
		}
		$this->assertCount( 0, get_posts( array( 'post_type' => 'page' ) ) );
		$this->assertSame( 201, $this->send()->get_status() );
		$this->assertCount( 1, get_posts( array( 'post_type' => 'page' ) ) );
	}

	public function test_revision_tokens_cannot_be_reused_after_undo() {
		$this->send();
		$this->send(
			array(
				'action'            => 'undo',
				'command_id'        => 'undo',
				'expected_revision' => 'rev_1',
				'managed_revision'  => 'rev_2',
			)
		);
		$this->assertSame(
			409,
			$this->send(
				array(
					'command_id'        => 'again',
					'expected_revision' => 'rev_2',
				)
			)->get_status()
		);
	}

	public function test_marker_requires_anonymous_public_rendering_and_current_owned_source() {
		$id = $this->send()->get_data()['post_id'];
		$this->go_to( get_permalink( $id ) );
		the_post();
		$this->assertStringContainsString( '<!-- citecue-publication:draft_1:rev_1:' . $id . ' -->', apply_filters( 'the_content', get_post( $id )->post_content ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringNotContainsString( 'citecue-publication:', apply_filters( 'the_content', get_post( $id )->post_content ) );
		wp_set_current_user( 0 );
	}

	public function test_report_identifies_operation_even_after_identical_editor_save() {
		$id = $this->send()->get_data()['post_id'];
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => get_post( $id )->post_content,
			)
		);
		$report = $this->plugin->reporter->build( $id );
		$this->assertSame( 'draft_1', $report['operation_id'] );
		$this->assertSame( 'rev_1', $report['managed_revision'] );
		$this->assertFalse( $report['ownership_valid'] );
	}

	public function test_capabilities_require_bound_hmac_and_enabled_content_push() {
		$this->assertTrue( $this->send( array(), '/capabilities' )->get_data()['content_revision_v2'] );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'POST', '/citecue/v1/capabilities' ) )->get_status() );
		$this->plugin->settings->update( array( 'ingest_enabled' => false ) );
		$this->assertSame( 403, $this->send( array(), '/capabilities' )->get_status() );
	}

	/**
	 * A rolled-back read is not a reason to empty the whole object cache.
	 * Conflicts are ordinary protocol outcomes — a lost reply, a stale
	 * revision — and on a site with a persistent cache a flush per retry is a
	 * site-wide cost paid for nothing.
	 *
	 * @return void
	 */
	public function test_read_only_conflict_leaves_the_object_cache_alone() {
		$this->send();
		wp_cache_set( 'probe', 'kept', 'citecue_probe' );

		$this->assertSame( 'citecue_operation_conflict', $this->send( array( 'operation_id' => 'other' ) )->get_data()['code'] );

		$this->assertSame( 'kept', wp_cache_get( 'probe', 'citecue_probe' ) );
	}

	/**
	 * An observation writes nothing, so it neither opens a transaction nor
	 * takes the row locks a write needs. A read that blocks an editor's save,
	 * or that a storage-engine check can refuse, is a write in all but name.
	 *
	 * @return void
	 */
	public function test_observation_neither_opens_a_transaction_nor_locks_rows() {
		$post_id = $this->send()->get_data()['post_id'];
		$queries = array();
		$spy     = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};

		add_filter( 'query', $spy );
		try {
			$observed = $this->send(
				array(
					'action'     => 'observe',
					'command_id' => 'observe_1',
				)
			);
		} finally {
			remove_filter( 'query', $spy );
		}

		$this->assertSame( 200, $observed->get_status() );
		$this->assertSame( $post_id, $observed->get_data()['post_id'] );
		$sql = implode( "\n", $queries );
		$this->assertStringNotContainsString( 'START TRANSACTION', $sql );
		$this->assertStringNotContainsString( 'SAVEPOINT citecue_test_command', $sql );
		$this->assertStringNotContainsString( 'FOR UPDATE', $sql );
		$this->assertStringNotContainsString( 'LOCK IN SHARE MODE', $sql );
		$this->assertStringNotContainsString( 'information_schema', $sql );
	}

	/**
	 * Dropping the transaction must not drop the consent re-read: a revoked
	 * content push cannot be observed through a stale settings cache.
	 *
	 * @return void
	 */
	public function test_observation_still_honours_consent_revoked_behind_a_stale_cache() {
		$this->send();
		$stored                   = get_option( Citecue_Settings::OPTION );
		$stored['ingest_enabled'] = false;
		update_option( Citecue_Settings::OPTION, $stored );

		$this->assertSame(
			403,
			$this->send(
				array(
					'action'     => 'observe',
					'command_id' => 'observe_1',
				)
			)->get_status()
		);
	}
}
