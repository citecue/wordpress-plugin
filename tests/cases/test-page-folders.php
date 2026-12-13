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
class Test_Citecue_Page_Folders extends Citecue_Test_Case {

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

	/**
	 * Page IDs of every page, any status.
	 *
	 * @return int[]
	 */
	private function page_ids() {
		return get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
	}

	/**
	 * @return void
	 */
	public function test_a_new_page_is_inserted_under_a_created_draft_folder() {
		$response = $this->push( array( 'parent_path' => 'resources' ) );

		$this->assertSame( 201, $response->get_status() );
		$page   = get_post( $response->get_data()['post_id'] );
		$folder = get_post( $page->post_parent );
		$this->assertSame( 'resources', $folder->post_name );
		$this->assertSame( 'Resources', $folder->post_title );
		$this->assertSame( 'draft', $folder->post_status );
		$this->assertSame( 'page', $folder->post_type );
		$this->assertSame( 'publish', $page->post_status );
		$this->assertSame( 'what-is-acme', $page->post_name );
		$this->assertSame( home_url( '/resources/what-is-acme/' ), get_permalink( $page ) );
	}

	/**
	 * The folder page holds the index block from its first push, through kses:
	 * a signed push runs as no user, so the content filters are on.
	 *
	 * @return void
	 */
	public function test_a_created_folder_holds_the_index_block_through_kses() {
		wp_set_current_user( 0 );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );

		$response = $this->push( array( 'parent_path' => 'resources' ) );

		$this->assertSame( 201, $response->get_status() );
		$folder = get_post( get_post( $response->get_data()['post_id'] )->post_parent );
		$this->assertSame( Citecue_Folder_Index::MARKUP, $folder->post_content );
		$this->assertSame( 'draft', $folder->post_status );
	}

	/**
	 * Only the deepest level becomes an index; the levels above it stay empty.
	 *
	 * @return void
	 */
	public function test_only_the_deepest_created_level_holds_the_index_block() {
		$response = $this->push( array( 'parent_path' => 'resources/guides' ) );

		$this->assertSame( 201, $response->get_status() );
		$guide = get_post( get_post( $response->get_data()['post_id'] )->post_parent );
		$root  = get_post( $guide->post_parent );
		$this->assertSame( Citecue_Folder_Index::MARKUP, $guide->post_content );
		$this->assertSame( '', $root->post_content );
	}

	/**
	 * A level that already exists is never given the block.
	 *
	 * @return void
	 */
	public function test_an_existing_level_is_not_given_the_index_block() {
		$root = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_name'    => 'resources',
				'post_content' => '',
			)
		);

		$response = $this->push( array( 'parent_path' => 'resources/guides' ) );

		$this->assertSame( 201, $response->get_status() );
		$guide = get_post( get_post( $response->get_data()['post_id'] )->post_parent );
		$this->assertSame( $root, (int) $guide->post_parent );
		$this->assertSame( Citecue_Folder_Index::MARKUP, $guide->post_content );
		$this->assertSame( '', get_post( $root )->post_content );
	}

	/**
	 * @return void
	 */
	public function test_an_update_never_changes_the_parent() {
		$first  = $this->push( array( 'parent_path' => 'resources' ) )->get_data()['post_id'];
		$other  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'elsewhere',
			)
		);
		$before = (int) get_post( $first )->post_parent;

		$response = $this->push(
			array(
				'parent_path' => 'elsewhere',
				'title'       => 'Edited title',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, (int) get_post( $first )->post_parent );
		$this->assertNotSame( $other, (int) get_post( $first )->post_parent );
		$this->assertSame( 'Edited title', get_post( $first )->post_title );
	}

	/**
	 * @return void
	 */
	public function test_a_two_segment_folder_creates_both_levels() {
		$response = $this->push( array( 'parent_path' => 'resources/guides' ) );

		$this->assertSame( 201, $response->get_status() );
		$page  = get_post( $response->get_data()['post_id'] );
		$guide = get_post( $page->post_parent );
		$root  = get_post( $guide->post_parent );
		$this->assertSame( 'guides', $guide->post_name );
		$this->assertSame( 'Guides', $guide->post_title );
		$this->assertSame( 'resources', $root->post_name );
		$this->assertSame( 0, (int) $root->post_parent );
		$this->assertSame( home_url( '/resources/guides/what-is-acme/' ), get_permalink( $page ) );
	}

	/**
	 * @return void
	 */
	public function test_an_existing_published_parent_is_used_and_left_untouched() {
		$parent = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'resources',
				'post_title'   => 'Our library',
				'post_content' => 'Owner text',
			)
		);
		$before = get_post( $parent );

		$response = $this->push( array( 'parent_path' => 'resources' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $parent, (int) get_post( $response->get_data()['post_id'] )->post_parent );
		$after = get_post( $parent );
		$this->assertSame( 'publish', $after->post_status );
		$this->assertSame( 'Our library', $after->post_title );
		$this->assertSame( 'Owner text', $after->post_content );
		$this->assertSame( $before->post_modified_gmt, $after->post_modified_gmt );
		$this->assertCount( 2, $this->page_ids() );
	}

	/**
	 * @return void
	 */
	public function test_a_taken_slug_is_refused_and_creates_nothing() {
		$parent = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'resources',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'what-is-acme',
				'post_parent' => $parent,
			)
		);
		$count = count( $this->page_ids() );

		$response = $this->push( array( 'parent_path' => 'resources' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'citecue_slug_taken', $response->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
	}

	/**
	 * A taken slug under a folder that would also need creating creates no folder.
	 *
	 * @return void
	 */
	public function test_a_folder_conflict_is_refused_and_creates_nothing() {
		self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_name'   => 'resources',
			)
		);
		$count = count( $this->page_ids() );

		$response = $this->push( array( 'parent_path' => 'resources/guides' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'citecue_folder_conflict', $response->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
		$this->assertNull( get_page_by_path( 'ans-1', OBJECT, 'page' ) );
	}

	/**
	 * @return void
	 */
	public function test_an_autopilot_operation_honours_parent_path_and_refuses_cleanly() {
		$send = function ( array $changes ) {
			return $this->post(
				'/content',
				array_merge(
					array(
						'external_id'       => 'optp_1',
						'operation_id'      => 'draft_1',
						'command_id'        => 'create_1',
						'expected_revision' => null,
						'managed_revision'  => 'rev_1',
						'type'              => 'page',
						'title'             => 'An answer',
						'content'           => '<p>The answer.</p>',
						'slug'              => 'an-answer',
						'status'            => 'publish',
						'parent_path'       => 'resources',
					),
					$changes
				)
			);
		};

		$ok = $send( array() );
		$this->assertSame( 201, $ok->get_status() );
		$page = get_post( $ok->get_data()['post_id'] );
		$this->assertSame( 'resources', get_post( $page->post_parent )->post_name );

		$count   = count( $this->page_ids() );
		$refused = $send(
			array(
				'external_id'      => 'optp_2',
				'operation_id'     => 'draft_2',
				'command_id'       => 'create_2',
				'managed_revision' => 'rev_2',
			)
		);
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'citecue_slug_taken', $refused->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
	}

	/**
	 * @return void
	 */
	public function test_slug_check_sees_a_draft_holding_the_slug() {
		$parent = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'resources',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'faq',
				'post_parent' => $parent,
			)
		);

		$data = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'resources',
				'slug'        => 'faq',
			)
		)->get_data();

		$this->assertTrue( $data['ok'] );
		$this->assertSame( 'faq-2', $data['slug'] );
	}

	/**
	 * @return void
	 */
	public function test_slug_check_sees_a_private_page_holding_the_slug() {
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'private',
				'post_name'   => 'faq',
			)
		);

		$data = $this->post(
			'/slug-check',
			array(
				'parent_path' => '',
				'slug'        => 'faq',
			)
		)->get_data();

		$this->assertTrue( $data['ok'] );
		$this->assertSame( 'faq-2', $data['slug'] );
	}

	/**
	 * @return void
	 */
	public function test_slug_check_for_a_missing_parent_is_free_and_writes_nothing() {
		$before = count( $this->page_ids() );
		$posts  = (int) wp_count_posts( 'page' )->draft;

		$data = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'resources/guides',
				'slug'        => 'faq',
			)
		)->get_data();

		$this->assertSame(
			array(
				'ok'   => true,
				'slug' => 'faq',
			),
			$data
		);
		$this->assertCount( $before, $this->page_ids() );
		$this->assertSame( $posts, (int) wp_count_posts( 'page' )->draft );
	}

	/**
	 * @return void
	 */
	public function test_slug_check_reports_a_folder_conflict() {
		$data = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'category/resources',
				'slug'        => 'faq',
			)
		)->get_data();
		$this->assertFalse( $data['ok'], 'the category base is not a folder' );
		$this->assertSame( 'folder_conflict', $data['error'] );

		self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
				'post_name'   => 'news',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_name'   => 'news',
			)
		);
		$conflict = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'news',
				'slug'        => 'faq',
			)
		)->get_data();
		$this->assertSame(
			array(
				'ok'    => false,
				'error' => 'folder_conflict',
			),
			$conflict
		);
	}

	/**
	 * @return void
	 */
	public function test_an_unsigned_slug_check_is_rejected() {
		$response = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'resources',
				'slug'        => 'faq',
			),
			false
		);

		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * @return void
	 */
	public function test_a_draft_page_reports_its_pretty_permalink() {
		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		$this->plugin->settings->update( array( 'api_key' => self::API_KEY ) );
		$this->plugin->reporter->set_spawner( '__return_null' );

		$response = $this->push(
			array(
				'parent_path' => 'resources',
				'status'      => 'draft',
				'source'      => 'citecue_autofix:optp_1',
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'draft', $data['status'] );
		$this->assertSame( 'https://example.org/resources/what-is-acme/', $data['permalink'] );

		$report = $this->plugin->reporter->build( get_post( $data['post_id'] ) );
		$this->assertSame( 'https://example.org/resources/what-is-acme/', $report['permalink'] );
	}

	/**
	 * @return void
	 */
	public function test_a_post_permalink_front_is_a_folder_conflict() {
		$this->set_permalink_structure( '/blog/%postname%/' );
		$count = count( $this->page_ids() );

		$check = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'blog',
				'slug'        => 'faq',
			)
		)->get_data();
		$this->assertSame( 'folder_conflict', $check['error'] );

		$response = $this->push( array( 'parent_path' => 'blog' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'citecue_folder_conflict', $response->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
	}

	/**
	 * @return void
	 */
	public function test_a_top_level_post_slug_does_not_affect_another_folder() {
		self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_name'   => 'faq',
			)
		);

		$data = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'resources',
				'slug'        => 'faq',
			)
		)->get_data();

		$this->assertSame(
			array(
				'ok'   => true,
				'slug' => 'faq',
			),
			$data
		);
	}

	/**
	 * @return void
	 */
	public function test_a_custom_post_type_slug_is_a_folder_conflict() {
		register_post_type(
			'cc_guide',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'guides' ),
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		$count = count( $this->page_ids() );

		$check = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'guides',
				'slug'        => 'faq',
			)
		)->get_data();
		$this->assertSame( 'folder_conflict', $check['error'] );

		$response = $this->push( array( 'parent_path' => 'guides' ) );
		unregister_post_type( 'cc_guide' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'citecue_folder_conflict', $response->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
	}

	/**
	 * A post that the permalink structure puts at the child URL takes the slug.
	 *
	 * @return void
	 */
	public function test_a_post_at_the_child_url_takes_the_slug() {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$term = self::factory()->category->create( array( 'slug' => 'resources' ) );
		$post = self::factory()->post->create(
			array(
				'post_type'     => 'post',
				'post_status'   => 'publish',
				'post_name'     => 'faq',
				'post_category' => array( $term ),
			)
		);
		$this->assertSame( home_url( '/resources/faq/' ), get_permalink( $post ), 'fixture: the post lives at the child URL' );

		$check = $this->post(
			'/slug-check',
			array(
				'parent_path' => 'resources',
				'slug'        => 'faq',
			)
		)->get_data();
		$this->assertTrue( $check['ok'] );
		$this->assertSame( 'faq-2', $check['slug'] );

		$count    = count( $this->page_ids() );
		$response = $this->push(
			array(
				'parent_path' => 'resources',
				'slug'        => 'faq',
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'citecue_slug_taken', $response->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
	}

	/**
	 * @return void
	 */
	public function test_a_held_folder_lock_returns_a_retryable_busy_error() {
		add_option( 'citecue_folder_lock_' . md5( 'resources' ), time(), '', 'no' );
		$count = count( $this->page_ids() );

		$response = $this->push( array( 'parent_path' => 'resources/guides' ) );

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'citecue_busy', $response->get_data()['code'] );
		$this->assertCount( $count, $this->page_ids() );
	}

	/**
	 * @return void
	 */
	public function test_a_stale_folder_lock_is_taken_over_and_released() {
		add_option( 'citecue_folder_lock_' . md5( 'resources' ), time() - 120, '', 'no' );

		$response = $this->push( array( 'parent_path' => 'resources' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertFalse( get_option( 'citecue_folder_lock_' . md5( 'resources' ) ) );
	}

	/**
	 * @return void
	 */
	public function test_a_failed_child_insert_removes_the_folders_it_created() {
		add_filter(
			'wp_insert_post_empty_content',
			function ( $is_empty, $postarr ) {
				return 'what-is-acme' === $postarr['post_name'] ? true : $is_empty;
			},
			10,
			2
		);
		$count = count( $this->page_ids() );

		$response = $this->push( array( 'parent_path' => 'resources/guides' ) );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertCount( $count, $this->page_ids() );
		$this->assertNull( get_page_by_path( 'resources', OBJECT, 'page' ) );
		$this->assertFalse( get_option( 'citecue_folder_lock_' . md5( 'resources' ) ) );
	}
}
