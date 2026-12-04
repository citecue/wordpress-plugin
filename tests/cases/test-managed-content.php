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

	/**
	 * Sends an ordinary push: one that names no operation.
	 *
	 * @param array $changes Payload fields to override.
	 * @return WP_REST_Response
	 */
	private function push_ordinary( array $changes = array() ) {
		$body      = wp_json_encode(
			array_merge(
				array(
					'external_id' => 'optp_1',
					'type'        => 'page',
					'title'       => 'Manual',
					'content'     => 'Manual content',
					'status'      => 'draft',
				),
				$changes
			)
		);
		$timestamp = time() + ++$this->stamp;
		$request   = new WP_REST_Request( 'POST', '/citecue/v1/content' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-citecue-timestamp', (string) $timestamp );
		$request->set_header( 'x-citecue-signature', 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, self::SECRET ) );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	/**
	 * Runs a callback on a database that does not offer advisory locks.
	 *
	 * @param string   $answer   SQL the database effectively answers GET_LOCK with.
	 * @param callable $callback Work to do meanwhile.
	 * @return array The callback's result, then every RELEASE_LOCK query it sent.
	 */
	private function without_advisory_locks( $answer, callable $callback ) {
		$released = array();
		$refuse   = static function ( $query ) use ( $answer, &$released ) {
			if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
				$released[] = $query;
			}
			return false !== strpos( $query, 'GET_LOCK' ) ? $answer : $query;
		};
		add_filter( 'query', $refuse );
		try {
			$result = $callback();
		} finally {
			remove_filter( 'query', $refuse );
		}
		return array( $result, $released );
	}

	/**
	 * How a database says it has no advisory lock to give: NULL, or an error,
	 * as a strict Galera cluster does.
	 *
	 * @return array
	 */
	public function refused_lock_answers() {
		return array(
			'null'  => array( 'SELECT NULL' ),
			'error' => array( 'SELECT citecue_no_such_lock_function()' ),
		);
	}

	public function test_legacy_update_invalidates_ownership() {
		$id       = $this->send()->get_data()['post_id'];
		$response = $this->push_ordinary();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $id, $response->get_data()['post_id'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertFalse( get_post_meta( $id, '_citecue_managed', true )['ownership_valid'] );
	}

	/**
	 * Ordinary pushes worked without the lock before it existed, so a host whose
	 * database cannot offer it must not lose them.
	 *
	 * @dataProvider refused_lock_answers
	 *
	 * @param string $answer How the database refuses.
	 */
	public function test_ordinary_push_works_where_the_database_has_no_advisory_locks( $answer ) {
		// A refusal must not be printed into the JSON reply either.
		$this->expectOutputString( '' );
		list( $created, $released ) = $this->without_advisory_locks( $answer, array( $this, 'push_ordinary' ) );
		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( array(), $released );

		list( $updated ) = $this->without_advisory_locks(
			$answer,
			function () {
				return $this->push_ordinary( array( 'title' => 'Manual, again' ) );
			}
		);
		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( $created->get_data()['post_id'], $updated->get_data()['post_id'] );
		$this->assertSame( 'Manual, again', get_post( $updated->get_data()['post_id'] )->post_title );
	}

	/**
	 * @dataProvider refused_lock_answers
	 *
	 * @param string $answer How the database refuses.
	 */
	public function test_ordinary_push_without_advisory_locks_still_revokes_ownership( $answer ) {
		$id               = $this->send()->get_data()['post_id'];
		list( $response ) = $this->without_advisory_locks( $answer, array( $this, 'push_ordinary' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( get_post_meta( $id, '_citecue_managed', true )['ownership_valid'] );
	}

	public function test_ordinary_push_waits_for_a_publish_that_holds_the_lock() {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- A second connection is required to exercise the advisory lock.
		$other = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$lock  = Citecue_Managed_Content::lock_name( 'optp_1' );
		$stmt  = $other->prepare( 'SELECT GET_LOCK(?, 1)' );
		$stmt->bind_param( 's', $lock );
		$stmt->execute();
		$this->assertSame( 1, (int) $stmt->get_result()->fetch_row()[0] );
		try {
			$response = $this->push_ordinary();
			$this->assertSame( 503, $response->get_status() );
			$this->assertSame( 'citecue_publication_busy', $response->get_data()['code'] );
			$pages = get_posts(
				array(
					'post_type'   => 'page',
					'post_status' => 'any',
				)
			);
			$this->assertCount( 0, $pages );
		} finally {
			$other->close();
		}
	}

	/**
	 * A conditional write is only safe under the lock, so it stays refused.
	 *
	 * @dataProvider refused_lock_answers
	 *
	 * @param string $answer How the database refuses.
	 */
	public function test_conditional_write_still_requires_an_advisory_lock( $answer ) {
		$this->expectOutputString( '' );
		list( $response ) = $this->without_advisory_locks( $answer, array( $this, 'send' ) );
		$this->assertSame( 503, $response->get_status() );
		$this->assertCount( 0, get_posts( array( 'post_type' => 'page' ) ) );
	}

	/**
	 * The owner must be able to save their own page, and the save must still
	 * take it back from CiteCue.
	 *
	 * @dataProvider refused_lock_answers
	 *
	 * @param string $answer How the database refuses.
	 */
	public function test_owner_can_save_where_the_database_has_no_advisory_locks( $answer ) {
		$this->expectOutputString( '' );
		$id                       = $this->send()->get_data()['post_id'];
		list( $saved, $released ) = $this->without_advisory_locks(
			$answer,
			static function () use ( $id ) {
				return wp_update_post(
					array(
						'ID'         => $id,
						'post_title' => 'Mine now',
					)
				);
			}
		);
		$this->assertSame( $id, $saved );
		$this->assertSame( array(), $released );
		$this->assertSame( 'Mine now', get_post( $id )->post_title );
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

	/**
	 * Two pages must not be created for one operation, so its commands queue
	 * behind each other whatever external ID they name.
	 */
	public function test_write_waits_for_another_command_of_the_same_operation() {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- A second connection is required to exercise the advisory lock.
		$other = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$lock  = Citecue_Managed_Content::operation_lock_name( 'draft_1' );
		$stmt  = $other->prepare( 'SELECT GET_LOCK(?, 1)' );
		$stmt->bind_param( 's', $lock );
		$stmt->execute();
		$this->assertSame( 1, (int) $stmt->get_result()->fetch_row()[0] );
		try {
			$this->assertSame( 'citecue_publication_busy', $this->send()->get_data()['code'] );
			$this->assertSame( 201, $this->send( array( 'operation_id' => 'draft_2' ) )->get_status() );
		} finally {
			$other->close();
		}
	}

	/** A binding another request just committed wins over a cache that says there is none. */
	public function test_stale_options_cache_cannot_replace_an_operation_binding() {
		global $wpdb;
		$key = 'citecue_operation_' . hash( 'sha256', 'draft_1' );
		$this->assertFalse( get_option( $key ) );
		$stored = maybe_serialize(
			array(
				'external_id' => 'optp_other',
				'post_id'     => 999999,
			)
		);
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $key,
				'option_value' => $stored,
				'autoload'     => 'no',
			)
		);

		$this->assertSame( 'citecue_operation_conflict', $this->send()->get_data()['code'] );
		$this->assertSame( $stored, $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ) );
	}

	/**
	 * With a persistent object cache, other requests read what this one caches.
	 * Nothing uncommitted may be there, and an old copy another request cached
	 * before the commit must not outlive it.
	 */
	public function test_shared_cache_never_holds_uncommitted_or_outdated_state() {
		$this->plugin->settings->update( array( 'ingest_post_status' => 'pending' ) );
		$id = $this->send()->get_data()['post_id'];
		$this->plugin->settings->update( array( 'ingest_post_status' => 'publish' ) );
		$old_post  = clone get_post( $id );
		$old_meta  = get_post_meta( $id );
		$at_commit = null;
		$spy       = static function ( $query ) use ( $id, $old_post, $old_meta, &$at_commit ) {
			if ( 'COMMIT' === $query ) {
				$at_commit = array( wp_cache_get( $id, 'posts' ), wp_cache_get( $id, 'post_meta' ) );
				wp_cache_set( $id, $old_post, 'posts' );
				wp_cache_set( $id, $old_meta, 'post_meta' );
			}
			return $query;
		};
		add_filter( 'query', $spy, 5 );
		try {
			$promoted = $this->send(
				array(
					'command_id'        => 'promote_1',
					'expected_revision' => 'rev_1',
					'managed_revision'  => 'rev_2',
				)
			);
		} finally {
			remove_filter( 'query', $spy, 5 );
		}
		$this->assertSame( 200, $promoted->get_status() );
		$this->assertSame( array( false, false ), $at_commit );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'rev_2', get_post_meta( $id, '_citecue_managed', true )['managed_revision'] );
		$this->assertFalse( wp_suspend_cache_addition() );
	}

	/** Page caches purge on this hook, and an observation changes nothing. */
	public function test_observation_does_not_purge_page_caches() {
		$this->send();
		$before   = did_action( 'clean_post_cache' );
		$observed = $this->send(
			array(
				'action'     => 'observe',
				'command_id' => 'observe_1',
			)
		);
		$this->assertTrue( $observed->get_data()['ownership_valid'] );
		$this->assertSame( $before, did_action( 'clean_post_cache' ) );
	}

	public function test_unsaved_ownership_record_rolls_the_command_back() {
		$refuse = static function ( $check, $post_id, $key ) {
			return '_citecue_managed' === $key ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		$refused = $this->send();
		remove_filter( 'update_post_metadata', $refuse, 10 );

		$this->assertSame( 503, $refused->get_status() );
		$this->assertSame( 'citecue_transaction_failed', $refused->get_data()['code'] );
		$this->assertCount( 0, get_posts( array( 'post_type' => 'page' ) ) );
		$this->assertSame( 201, $this->send()->get_status() );
	}

	/**
	 * When the connection drops, wpdb reconnects and sends the statement again.
	 * A COMMIT sent again succeeds on a session that never began the transaction,
	 * after the server rolled the page back with the lost one.
	 */
	public function test_commit_repeated_on_a_new_connection_is_not_reported_as_published() {
		$lost = static function ( $query ) {
			return 'COMMIT' === $query ? 'ROLLBACK TO SAVEPOINT citecue_test_command' : $query;
		};
		add_filter( 'query', $lost, 5 );
		$refused = $this->send();
		remove_filter( 'query', $lost, 5 );

		$this->assertSame( 503, $refused->get_status() );
		$this->assertSame( 'citecue_transaction_failed', $refused->get_data()['code'] );
		$this->assertCount( 0, get_posts( array( 'post_type' => 'page' ) ) );
		$this->assertSame( 201, $this->send()->get_status() );
	}

	/**
	 * A connection lost halfway leaves the rest of the command outside any
	 * transaction, so it must not leave a receipt that replays as a success.
	 */
	public function test_connection_replaced_during_a_command_leaves_no_receipt() {
		$reads   = 0;
		$replace = static function ( $query ) use ( &$reads ) {
			if ( 'SELECT CONNECTION_ID()' !== $query ) {
				return $query;
			}
			return 'SELECT ' . ( ++$reads );
		};
		add_filter( 'query', $replace );
		$refused = $this->send();
		remove_filter( 'query', $replace );

		$this->assertSame( 503, $refused->get_status() );
		$this->assertSame( 'citecue_transaction_failed', $refused->get_data()['code'] );
		$this->assertSame( 201, $this->send()->get_status() );
	}

	/**
	 * A save hook can save another page CiteCue published. That is an ordinary
	 * save of that page, whatever caused it, and it must not wait for a lock
	 * while this command holds its own.
	 */
	public function test_saving_another_managed_page_during_a_command_revokes_that_page_only() {
		$other = $this->send()->get_data()['post_id'];
		$locks = array();
		$spy   = static function ( $query ) use ( &$locks ) {
			if ( false !== strpos( $query, 'GET_LOCK' ) ) {
				$locks[] = $query;
			}
			return $query;
		};
		$done  = false;
		$hook  = static function ( $post_id ) use ( $other, &$done ) {
			if ( ! $done && $post_id !== $other ) {
				$done = true;
				wp_update_post( array( 'ID' => $other ) );
			}
		};
		add_action( 'save_post', $hook );
		add_filter( 'query', $spy );
		$sent = $this->send(
			array(
				'external_id'  => 'optp_2',
				'operation_id' => 'draft_2',
			)
		);
		remove_filter( 'query', $spy );
		remove_action( 'save_post', $hook );

		$this->assertTrue( $done );
		$this->assertSame( 201, $sent->get_status() );
		$this->assertTrue( $sent->get_data()['ownership_valid'] );
		$this->assertFalse( get_post_meta( $other, '_citecue_managed', true )['ownership_valid'] );
		$this->assertCount( 2, $locks );
	}

	/** Plugins that save the same post again from save_post are common. */
	public function test_a_page_saved_again_by_its_own_save_hook_stays_owned() {
		$id   = $this->send()->get_data()['post_id'];
		$done = false;
		$hook = static function ( $post_id ) use ( &$done ) {
			if ( ! $done ) {
				$done = true;
				wp_update_post( array( 'ID' => $post_id ) );
			}
		};
		add_action( 'save_post', $hook );
		$sent = $this->send(
			array(
				'command_id'        => 'update_1',
				'expected_revision' => 'rev_1',
				'managed_revision'  => 'rev_2',
				'title'             => 'A better answer',
			)
		);
		remove_action( 'save_post', $hook );

		$this->assertTrue( $done );
		$this->assertSame( 200, $sent->get_status() );
		$this->assertTrue( $sent->get_data()['ownership_valid'] );
		$this->assertTrue( get_post_meta( $id, '_citecue_managed', true )['ownership_valid'] );
	}

	/** Core's wp_publish_post() writes the row without the hook that revokes ownership. */
	public function test_report_agrees_with_observation_when_a_status_change_skips_the_save_hooks() {
		$this->plugin->settings->update( array( 'ingest_post_status' => 'draft' ) );
		$id = $this->send()->get_data()['post_id'];
		$this->assertTrue( $this->plugin->reporter->build( $id )['ownership_valid'] );
		wp_publish_post( $id );
		$observed = $this->send(
			array(
				'action'     => 'observe',
				'command_id' => 'observe_1',
			)
		);
		$this->assertFalse( $observed->get_data()['ownership_valid'] );
		$this->assertFalse( $this->plugin->reporter->build( $id )['ownership_valid'] );
	}

	/**
	 * @dataProvider malformed_commands
	 *
	 * @param array $fields Fields the contract does not allow.
	 */
	public function test_present_force_and_null_action_are_refused( array $fields ) {
		$response = $this->send( $fields );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'citecue_invalid_operation', $response->get_data()['code'] );
	}

	/**
	 * Fields that are present but carry an empty value.
	 *
	 * @return array
	 */
	public function malformed_commands() {
		return array(
			'force false' => array( array( 'force' => false ) ),
			'force null'  => array( array( 'force' => null ) ),
			'action null' => array( array( 'action' => null ) ),
		);
	}

	/** Block themes render the page through a template, not a theme loop. */
	public function test_marker_is_rendered_by_a_block_template() {
		$id = $this->send()->get_data()['post_id'];
		$this->go_to( get_permalink( $id ) );
		$this->assertFalse( in_the_loop() );
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- What WordPress sets before it renders a block template.
		$GLOBALS['_wp_current_template_id']      = get_stylesheet() . '//page';
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:post-content /-->';
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		try {
			$html = get_the_block_template_html();
		} finally {
			unset( $GLOBALS['_wp_current_template_id'], $GLOBALS['_wp_current_template_content'] );
		}
		$this->assertStringContainsString( '<!-- citecue-publication:draft_1:rev_1:' . $id . ' -->', $html );
	}
}
