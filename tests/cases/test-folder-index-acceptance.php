<?php
/**
 * Folder index acceptance: end-to-end scenarios across the data layer, the
 * front end and the lifecycle, on a site that mirrors aeotools.tech.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Folder_Index
 * @covers Citecue_Folder_Index_Front
 * @covers Citecue_Folder_Index_Lifecycle
 */
class Test_Citecue_Folder_Index_Acceptance extends Citecue_Folder_Index_Test_Case {

	const SECRET = 'cws_testsecret0123456789';

	/**
	 * Request counter, so every signed push has a fresh timestamp.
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
		$this->set_permalink_structure( '/%postname%/' );
		$this->set_requested( false );
		// WordPress's test runner already owns a surrounding transaction.
		add_filter( 'query', array( $this, 'nested_transaction' ) );
	}

	/**
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'nested_transaction' ) );
		$this->plugin->reporter->set_spawner( null );
		$this->set_requested( false );
		// The rewrite object outlives the test's transaction: give the next test plain permalinks.
		$this->set_permalink_structure( '' );
		parent::tear_down();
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
	 * Sets whether a sweep is requested for this "request".
	 *
	 * @param bool $value Value.
	 * @return void
	 */
	private function set_requested( $value ) {
		$property = new ReflectionProperty( 'Citecue_Folder_Index_Lifecycle', 'requested' );
		$property->setAccessible( true );
		$property->setValue( null, $value );
	}

	/**
	 * Ends the "request": what the `shutdown` action runs.
	 *
	 * @return void
	 */
	private function end_request() {
		Citecue_Folder_Index::reset();
		Citecue_Folder_Index_Lifecycle::on_shutdown();
	}

	/**
	 * Sends a signed content push of an answer page into `articles`.
	 *
	 * @param string $slug    Slug.
	 * @param array  $changes Overrides.
	 * @return WP_REST_Response
	 */
	private function push_answer( $slug, array $changes = array() ) {
		$body      = wp_json_encode(
			array_merge(
				array(
					'external_id' => 'ans-' . $slug,
					'type'        => 'page',
					'title'       => ucwords( str_replace( '-', ' ', $slug ) ),
					'content'     => '<p>Answer text for ' . $slug . '.</p>',
					'slug'        => $slug,
					'status'      => 'publish',
					'parent_path' => 'articles',
					'source'      => 'answer_page:' . $slug,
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
	 * Status of a post, read past the object cache.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private function status( $id ) {
		clean_post_cache( $id );
		return (string) get_post_status( $id );
	}

	/**
	 * Visits a URL and runs the 404 rule, as WordPress does.
	 *
	 * @param string $url URL.
	 * @return void
	 */
	private function visit( $url ) {
		Citecue_Folder_Index::reset();
		$this->go_to( $url );
		do_action( 'template_redirect' );
	}

	/**
	 * Renders the main query page's content as the theme would.
	 *
	 * @return string
	 */
	private function rendered() {
		return apply_filters( 'the_content', get_post_field( 'post_content', get_queried_object_id() ) );
	}

	/**
	 * Publishes an index through a real push: the folder, then the sweep.
	 *
	 * @return int Folder page ID.
	 */
	private function index_through_pushes() {
		$first = $this->push_answer( 'what-is-acme' );
		$this->assertSame( 201, $first->get_status() );
		$this->push_answer( 'how-does-acme-work' );
		$folder = (int) get_post( $first->get_data()['post_id'] )->post_parent;
		$this->assertSame( 'draft', $this->status( $folder ), 'Not live until the request ends.' );
		$this->end_request();
		return $folder;
	}

	/**
	 * @return void
	 */
	public function test_pushed_answer_pages_publish_the_folder_and_it_renders_the_list() {
		$folder = $this->index_through_pushes();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertSame( array( $folder ), Citecue_Folder_Index::index_pages() );

		$this->visit( home_url( '/articles/' ) );
		$this->assertFalse( is_404() );
		$this->assertTrue( is_page() );
		$this->assertSame( $folder, get_queried_object_id() );
		$html = $this->rendered();
		$this->assertStringContainsString( 'citecue-folder-index', $html );
		$this->assertStringContainsString( home_url( '/articles/what-is-acme/' ), $html );
		$this->assertStringContainsString( home_url( '/articles/how-does-acme-work/' ), $html );

		// A child links back to the index.
		$this->visit( home_url( '/articles/what-is-acme/' ) );
		$this->assertFalse( is_404() );
		$this->assertSame( 'What Is Acme', get_the_title() );
	}

	/**
	 * @return void
	 */
	public function test_a_later_push_of_a_second_answer_changes_no_status() {
		$folder = $this->index_through_pushes();
		$this->push_answer( 'third-answer' );
		$this->end_request();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->visit( home_url( '/articles/' ) );
		$this->assertStringContainsString( home_url( '/articles/third-answer/' ), $this->rendered() );
	}

	/**
	 * Maximum status Draft: the index 404s with nothing to list but is never
	 * unpublished; a republished child brings it back with no status change.
	 *
	 * @return void
	 */
	public function test_maximum_status_draft_end_to_end_404s_and_comes_back() {
		$folder   = $this->index_through_pushes();
		$children = get_posts(
			array(
				'post_type'      => 'page',
				'post_parent'    => $folder,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 2, $children );

		foreach ( $children as $id ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'draft',
				)
			);
		}
		$this->end_request();

		$this->assertSame( 'publish', $this->status( $folder ), 'Never unpublished.' );
		$sent = array();
		$spy  = static function ( $header, $code ) use ( &$sent ) {
			$sent[] = (int) $code;
			return $header;
		};
		add_filter( 'status_header', $spy, 10, 2 );
		$this->visit( home_url( '/articles/' ) );
		remove_filter( 'status_header', $spy, 10 );
		$this->assertTrue( is_404() );
		$this->assertContains( 404, $sent, 'The HTTP status is 404.' );

		wp_update_post(
			array(
				'ID'          => $children[0],
				'post_status' => 'publish',
			)
		);
		$this->end_request();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->visit( home_url( '/articles/' ) );
		$this->assertFalse( is_404() );
		$this->assertStringContainsString( 'citecue-folder-index', $this->rendered() );
	}

	/**
	 * @return void
	 */
	public function test_an_index_the_customer_drafted_is_never_republished_by_a_sweep() {
		$folder = $this->index_through_pushes();
		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'draft',
			)
		);

		$this->push_answer( 'another-answer' );
		$this->end_request();
		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_an_index_the_customer_trashed_is_never_republished_by_a_sweep() {
		$folder = $this->index_through_pushes();
		wp_trash_post( $folder );

		$this->push_answer( 'another-answer' );
		$this->end_request();
		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'trash', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_an_edited_draft_folder_page_is_never_published() {
		$fixture = $this->create_aeotools_fixture();
		wp_update_post(
			array(
				'ID'           => $fixture['folder'],
				'post_content' => Citecue_Folder_Index::MARKUP . '<p>Our intro.</p>',
			)
		);

		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $fixture['folder'] ) );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * A 1.9.0 install: an empty deepest draft folder page, published answers.
	 *
	 * @return void
	 */
	public function test_upgrade_from_1_9_0_writes_the_block_publishes_and_is_a_no_op_after() {
		$fixture = $this->create_aeotools_fixture();
		wp_update_post(
			array(
				'ID'           => $fixture['folder'],
				'post_content' => '',
			)
		);
		delete_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION );
		delete_option( Citecue_Folder_Index::OPTION_PAGES );
		foreach ( $fixture['calendar'] as $id ) {
			delete_post_meta( $id, '_citecue_calendar' );
		}

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$folder = get_post( $fixture['folder'] );
		$this->assertSame( Citecue_Folder_Index::MARKUP, $folder->post_content );
		$this->assertSame( 'publish', $this->status( $fixture['folder'] ) );
		$this->assertNotFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );
		$this->assertSame( array( $fixture['folder'] ), Citecue_Folder_Index::index_pages() );

		$this->visit( home_url( '/articles/' ) );
		$this->assertFalse( is_404() );
		$this->assertStringContainsString( home_url( '/articles/answer-7/' ), $this->rendered() );

		// A customer who drafts it after the upgrade keeps it drafted.
		wp_update_post(
			array(
				'ID'          => $fixture['folder'],
				'post_status' => 'draft',
			)
		);
		Citecue_Folder_Index_Lifecycle::maybe_upgrade();
		$this->assertSame( 'draft', $this->status( $fixture['folder'] ) );
		$this->assertSame( Citecue_Folder_Index::MARKUP, get_post( $fixture['folder'] )->post_content );
	}

	/**
	 * Deactivation drafts the index; reactivation publishes it and the list is back.
	 *
	 * @return void
	 */
	public function test_deactivate_then_reactivate_round_trip() {
		$folder = $this->index_through_pushes();

		Citecue_Plugin::deactivate();
		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->visit( home_url( '/articles/' ) );
		$this->assertTrue( is_404() );

		Citecue_Plugin::activate();
		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertFalse( get_option( Citecue_Folder_Index::OPTION_PARKED ) );
		$this->visit( home_url( '/articles/' ) );
		$this->assertFalse( is_404() );
		$this->assertStringContainsString( 'citecue-folder-index', $this->rendered() );
	}
}
