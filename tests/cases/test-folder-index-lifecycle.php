<?php
/**
 * Folder index lifecycle: the publish-once sweep, the upgrade and parking on
 * deactivation.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Folder_Index_Lifecycle
 */
class Test_Citecue_Folder_Index_Lifecycle extends Citecue_Folder_Index_Test_Case {

	/**
	 * Locks this test took, released in tear_down.
	 *
	 * @var string[]
	 */
	private $locks = array();

	/**
	 * Log file error_log writes to during a test, when one was set.
	 *
	 * @var string|null
	 */
	private $log = null;

	/**
	 * The error_log setting before the test.
	 *
	 * @var string|false
	 */
	private $log_backup = false;

	/**
	 * Starts each test with no sweep requested.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->set_requested( false );
	}

	/**
	 * @return void
	 */
	public function tear_down() {
		foreach ( $this->locks as $lock ) {
			Citecue_Page_Folders::release_lock( $lock );
		}
		$this->locks = array();
		if ( null !== $this->log ) {
			ini_set( 'error_log', (string) $this->log_backup ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			if ( file_exists( $this->log ) ) {
				unlink( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			$this->log = null;
		}
		$this->set_requested( false );
		parent::tear_down();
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
	 * Whether a sweep is requested.
	 *
	 * @return bool
	 */
	private function requested() {
		$property = new ReflectionProperty( 'Citecue_Folder_Index_Lifecycle', 'requested' );
		$property->setAccessible( true );
		return (bool) $property->getValue();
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
	 * Holds the folder lock another request would hold.
	 *
	 * @param string $path Folder path.
	 * @return void
	 */
	private function hold_lock( $path ) {
		$lock = Citecue_Page_Folders::acquire_lock( $path );
		$this->assertNotFalse( $lock );
		$this->locks[] = $lock;
	}

	/**
	 * Releases every lock this test holds.
	 *
	 * @return void
	 */
	private function release_locks() {
		foreach ( $this->locks as $lock ) {
			Citecue_Page_Folders::release_lock( $lock );
		}
		$this->locks = array();
	}

	/**
	 * Sends error_log to a file this test can read.
	 *
	 * @return void
	 */
	private function capture_log() {
		$this->log = tempnam( sys_get_temp_dir(), 'citecue-log' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->log_backup = ini_set( 'error_log', $this->log );
	}

	/**
	 * What error_log wrote during this test.
	 *
	 * @return string
	 */
	private function logged() {
		return (string) file_get_contents( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Counts the times a post goes from another status to `publish`.
	 *
	 * @param int $id Post ID.
	 * @return ArrayObject Its `count` key, live.
	 */
	private function count_publishes( $id ) {
		$counter = new ArrayObject( array( 'count' => 0 ) );
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( $id, $counter ) {
				if ( (int) $post->ID === $id && 'publish' === $new_status && 'publish' !== $old_status ) {
					++$counter['count'];
				}
			},
			10,
			3
		);
		return $counter;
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
	 * @return void
	 */
	public function test_the_index_is_published_at_request_end_once_a_published_child_lands() {
		$folder = $this->create_folder_page( 'articles' );
		$this->assertFalse( $this->requested() );

		$in_option = null;
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( $folder, &$in_option ) {
				if ( (int) $post->ID === $folder && 'publish' === $new_status && 'publish' !== $old_status && null === $in_option ) {
					$in_option = in_array( $folder, Citecue_Folder_Index::index_pages(), true );
				}
			},
			10,
			3
		);

		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );

		// Deferred: nothing is published inside the write.
		$this->assertTrue( $this->requested() );
		$this->assertSame( 'draft', $this->status( $folder ) );

		$this->end_request();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertSame( array( $folder ), get_option( Citecue_Folder_Index::OPTION_PAGES ) );
		$this->assertTrue( $in_option, 'the option is written before the publish' );
		$this->assertSame( Citecue_Folder_Index::MARKUP, get_post( $folder )->post_content );
		$this->assertFalse( $this->requested() );
	}

	/**
	 * @return void
	 */
	public function test_a_save_that_publishes_nothing_requests_no_sweep() {
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00', array( 'post_status' => 'draft' ) );
		self::factory()->post->create( array( 'post_type' => 'attachment' ) );

		$this->assertFalse( $this->requested() );
	}

	/**
	 * @return void
	 */
	public function test_the_sweep_does_not_run_without_a_request() {
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );
		$this->set_requested( false );

		$this->end_request();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_a_folder_with_nothing_listed_stays_a_draft() {
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'draft-one', '2026-11-01 10:00:00', array( 'post_status' => 'draft' ) );
		$this->create_answer_page( $folder, 'private-one', '2026-11-02 10:00:00', array( 'post_status' => 'private' ) );
		$this->create_answer_page( $folder, 'locked-one', '2026-11-03 10:00:00', array( 'post_password' => 'secret' ) );

		$this->assertFalse( Citecue_Folder_Index_Lifecycle::sweep() );

		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * @return void
	 */
	public function test_a_page_already_in_the_option_is_never_published() {
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );
		update_option( Citecue_Folder_Index::OPTION_PAGES, array( $folder ) );

		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_a_busy_lock_skips_the_folder_and_a_later_sweep_publishes_it_once() {
		$fixture = $this->create_aeotools_fixture();
		$folder  = $fixture['folder'];
		$count   = $this->count_publishes( $folder );
		$this->hold_lock( 'articles' );

		$this->assertTrue( Citecue_Folder_Index_Lifecycle::sweep(), 'a busy lock is reported' );
		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );

		$this->release_locks();
		$this->assertFalse( Citecue_Folder_Index_Lifecycle::sweep() );
		$this->assertFalse( Citecue_Folder_Index_Lifecycle::sweep() );

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertSame( 1, $count['count'] );
		$this->assertSame( array( $folder ), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * Two concurrent sweeps: the second takes the lock after the first wrote
	 * the option, so it reads the row again and publishes nothing.
	 *
	 * @return void
	 */
	public function test_the_option_is_read_again_under_the_lock() {
		global $wpdb;
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );
		$count = $this->count_publishes( $folder );

		// The "other request" finishes its sweep while this one waits for the lock.
		$other = null;
		$other = static function ( $query ) use ( $folder, &$other, $wpdb ) {
			if ( false !== strpos( $query, 'INSERT IGNORE INTO' ) && false !== strpos( $query, 'citecue_folder_lock_' ) ) {
				remove_filter( 'query', $other );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", Citecue_Folder_Index::OPTION_PAGES, maybe_serialize( array( $folder ) ) ) );
			}
			return $query;
		};
		add_filter( 'query', $other );

		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( 0, $count['count'] );
	}

	/**
	 * @return void
	 */
	public function test_a_failed_publish_stays_a_draft_in_the_option_is_logged_and_never_retried() {
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );
		$this->capture_log();
		$fail = static function ( $maybe_empty, $postarr ) use ( $folder ) {
			return isset( $postarr['ID'] ) && (int) $postarr['ID'] === $folder ? true : $maybe_empty;
		};
		add_filter( 'wp_insert_post_empty_content', $fail, 10, 2 );

		$this->assertFalse( Citecue_Folder_Index_Lifecycle::sweep() );

		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( array( $folder ), Citecue_Folder_Index::index_pages() );
		$this->assertStringContainsString( (string) $folder, $this->logged() );
		$this->assertStringContainsString( 'CiteCue', $this->logged() );

		remove_filter( 'wp_insert_post_empty_content', $fail, 10 );
		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_an_index_the_customer_drafted_stays_drafted() {
		$fixture = $this->create_aeotools_fixture();
		$folder  = $fixture['folder'];
		Citecue_Folder_Index_Lifecycle::sweep();
		$this->assertSame( 'publish', $this->status( $folder ) );

		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'draft',
			)
		);
		$this->create_answer_page( $folder, 'answer-8', '2026-12-10 10:00:00' );
		$this->end_request();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_an_index_trashed_and_restored_is_never_republished() {
		$fixture = $this->create_aeotools_fixture();
		$folder  = $fixture['folder'];
		Citecue_Folder_Index_Lifecycle::sweep();
		$this->assertSame( 'publish', $this->status( $folder ) );

		wp_trash_post( $folder );
		$this->create_answer_page( $folder, 'answer-8', '2026-12-10 10:00:00' );
		$this->end_request();
		$this->assertSame( 'trash', $this->status( $folder ) );

		wp_untrash_post( $folder );
		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->create_answer_page( $folder, 'answer-9', '2026-12-11 10:00:00' );
		$this->end_request();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * A duplication plugin copies the content and the post meta, not the
	 * children and not the option.
	 *
	 * @return void
	 */
	public function test_a_duplicated_folder_page_is_never_published() {
		$fixture   = $this->create_aeotools_fixture();
		$duplicate = $this->create_folder_page( 'articles-2' );
		update_post_meta( $duplicate, '_citecue_external_id', 'copied' );

		Citecue_Folder_Index_Lifecycle::sweep();
		$this->create_answer_page( $fixture['folder'], 'answer-8', '2026-12-10 10:00:00' );
		$this->end_request();

		$this->assertSame( 'publish', $this->status( $fixture['folder'] ) );
		$this->assertSame( 'draft', $this->status( $duplicate ) );
		$this->assertSame( array( $fixture['folder'] ), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * @return void
	 */
	public function test_a_folder_page_the_customer_published_is_left_alone() {
		$folder = $this->create_folder_page( 'articles', 0, '<p>Our articles.</p>', 'publish' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );
		$before = get_post( $folder );

		$this->end_request();
		Citecue_Folder_Index_Lifecycle::sweep();

		$after = get_post( $folder );
		$this->assertSame( 'publish', $after->post_status );
		$this->assertSame( '<p>Our articles.</p>', $after->post_content );
		$this->assertSame( $before->post_modified_gmt, $after->post_modified_gmt );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * A folder page the customer published and switched back to Draft is
	 * theirs, even with the block still in it: it is never published.
	 *
	 * @return void
	 */
	public function test_a_folder_page_the_customer_published_then_drafted_is_never_published() {
		$folder = $this->create_folder_page( 'articles' );
		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'draft',
			)
		);
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );

		$this->end_request();
		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * @return void
	 */
	public function test_a_draft_that_differs_from_the_markup_by_one_character_is_never_published() {
		$edited = substr( Citecue_Folder_Index::MARKUP, 0, -1 ) . ' >';
		$this->assertSame( strlen( Citecue_Folder_Index::MARKUP ) + 1, strlen( $edited ) );
		$folder = $this->create_folder_page( 'articles', 0, $edited );
		$other  = $this->create_folder_page( 'guides', 0, Citecue_Folder_Index::MARKUP . ' ' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00' );
		$this->create_answer_page( $other, 'answer-2', '2026-11-02 10:00:00' );

		$this->end_request();

		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( 'draft', $this->status( $other ) );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * @return void
	 */
	public function test_a_two_segment_folder_publishes_only_its_deepest_level() {
		$root  = $this->create_folder_page( 'resources' );
		$guide = $this->create_folder_page( 'guides', $root );
		$this->create_answer_page( $guide, 'answer-1', '2026-11-01 10:00:00' );
		// A customer page directly under the upper level gives it something to list.
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'about-resources',
				'post_parent' => $root,
			)
		);

		$this->end_request();

		$this->assertSame( 'publish', $this->status( $guide ) );
		$this->assertSame( 'draft', $this->status( $root ) );
		$this->assertSame( array( $guide ), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * Maximum status Draft: CiteCue's own pages stay drafts, so the index goes
	 * live only with a customer child page, and stays published (answering
	 * 404, empty) when that page goes back to draft.
	 *
	 * @return void
	 */
	public function test_maximum_status_draft_publishes_only_after_a_customer_child_is_published() {
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'answer-1', '2026-11-01 10:00:00', array( 'post_status' => 'draft' ) );
		$this->create_answer_page( $folder, 'answer-2', '2026-11-02 10:00:00', array( 'post_status' => 'draft' ) );
		Citecue_Folder_Index_Lifecycle::sweep();
		$this->assertSame( 'draft', $this->status( $folder ) );

		$customer = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'our-own-article',
				'post_parent' => $folder,
			)
		);
		$this->end_request();
		$this->assertSame( 'publish', $this->status( $folder ) );

		wp_update_post(
			array(
				'ID'          => $customer,
				'post_status' => 'draft',
			)
		);
		$this->end_request();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertSame( array(), Citecue_Folder_Index::listed_items( $folder )['items'] );
	}

	/**
	 * @return void
	 */
	public function test_a_publish_during_the_sweep_does_not_start_another_one() {
		$fixture = $this->create_aeotools_fixture();
		$this->set_requested( true );

		$this->end_request();

		$this->assertSame( 'publish', $this->status( $fixture['folder'] ) );
		$this->assertFalse( $this->requested(), 'the index publish did not request a second sweep' );
	}

	/**
	 * Builds an aeotools.tech site as plugin 1.9 left it: an empty draft
	 * folder page and Calendar posts with no `_citecue_calendar`.
	 *
	 * @return array{folder:int,answers:int[],calendar:int[]}
	 */
	private function create_legacy_site() {
		$fixture = $this->create_aeotools_fixture();
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => '' ), array( 'ID' => $fixture['folder'] ) );
		clean_post_cache( $fixture['folder'] );
		foreach ( $fixture['calendar'] as $id ) {
			delete_post_meta( $id, '_citecue_calendar' );
		}
		delete_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION );
		return $fixture;
	}

	/**
	 * @return void
	 */
	public function test_the_upgrade_gives_an_empty_folder_draft_the_block_and_publishes_it() {
		$fixture       = $this->create_legacy_site();
		$calendar_page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'calendar-page',
			)
		);
		update_post_meta( $calendar_page, '_citecue_source', 'citecue_calendar:calendar-page' );
		$plain = self::factory()->post->create();
		update_post_meta( $plain, '_citecue_source', 'answer_page:plain' );

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$folder = get_post( $fixture['folder'] );
		$this->assertSame( Citecue_Folder_Index::MARKUP, $folder->post_content );
		$this->assertSame( 'publish', $folder->post_status );
		$this->assertSame( array( $fixture['folder'] ), Citecue_Folder_Index::index_pages() );
		foreach ( array_merge( $fixture['calendar'], array( $calendar_page ) ) as $id ) {
			$this->assertSame( '1', get_post_meta( $id, '_citecue_calendar', true ) );
		}
		$this->assertSame( '', get_post_meta( $plain, '_citecue_calendar', true ) );
		$this->assertNotFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );

		// The Calendar posts are on the index now.
		$listed = wp_list_pluck( Citecue_Folder_Index::listed_items( $fixture['folder'] )['items'], 'ID' );
		foreach ( $fixture['calendar'] as $id ) {
			$this->assertContains( $id, $listed );
		}
	}

	/**
	 * @return void
	 */
	public function test_the_upgrade_leaves_a_draft_the_customer_wrote_into_alone() {
		$fixture = $this->create_legacy_site();
		wp_update_post(
			array(
				'ID'           => $fixture['folder'],
				'post_content' => '<p>Coming soon.</p>',
			)
		);

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$folder = get_post( $fixture['folder'] );
		$this->assertSame( '<p>Coming soon.</p>', $folder->post_content );
		$this->assertSame( 'draft', $folder->post_status );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
		$this->assertNotFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );
	}

	/**
	 * @return void
	 */
	public function test_the_upgrade_leaves_a_folder_page_the_customer_published_alone() {
		$fixture = $this->create_legacy_site();
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $fixture['folder'] ) );
		clean_post_cache( $fixture['folder'] );
		$before = get_post( $fixture['folder'] );

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$after = get_post( $fixture['folder'] );
		$this->assertSame( '', $after->post_content );
		$this->assertSame( 'publish', $after->post_status );
		$this->assertSame( $before->post_modified_gmt, $after->post_modified_gmt );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * An empty folder draft that was published once (the customer published
	 * it, then drafted it) gets no block and stays a draft.
	 *
	 * @return void
	 */
	public function test_the_upgrade_leaves_an_empty_folder_page_the_customer_published_then_drafted_alone() {
		$fixture = $this->create_legacy_site();
		wp_update_post(
			array(
				'ID'          => $fixture['folder'],
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $fixture['folder'],
				'post_status' => 'draft',
			)
		);

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$folder = get_post( $fixture['folder'] );
		$this->assertSame( '', $folder->post_content );
		$this->assertSame( 'draft', $folder->post_status );
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );
		$this->assertNotFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );
	}

	/**
	 * @return void
	 */
	public function test_the_upgrade_leaves_the_upper_level_of_a_two_segment_folder_empty() {
		$root  = $this->create_folder_page( 'resources', 0, '' );
		$guide = $this->create_folder_page( 'guides', $root, '' );
		$this->create_answer_page( $guide, 'answer-1', '2026-11-01 10:00:00' );
		delete_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION );

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$this->assertSame( '', get_post( $root )->post_content );
		$this->assertSame( 'draft', $this->status( $root ) );
		$this->assertSame( Citecue_Folder_Index::MARKUP, get_post( $guide )->post_content );
		$this->assertSame( 'publish', $this->status( $guide ) );
	}

	/**
	 * @return void
	 */
	public function test_the_upgrade_is_not_marked_done_while_a_lock_was_busy() {
		$fixture = $this->create_legacy_site();
		$this->hold_lock( 'articles' );

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$this->assertFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );
		$this->assertSame( Citecue_Folder_Index::MARKUP, get_post( $fixture['folder'] )->post_content );
		$this->assertSame( 'draft', $this->status( $fixture['folder'] ) );

		$this->release_locks();
		delete_transient( Citecue_Folder_Index_Lifecycle::UPGRADE_RETRY_TRANSIENT );
		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$this->assertSame( 'publish', $this->status( $fixture['folder'] ) );
		$this->assertNotFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );
	}

	/**
	 * A busy lock is not retried on every visitor request.
	 *
	 * @return void
	 */
	public function test_a_busy_upgrade_sets_a_retry_transient_and_the_next_call_does_nothing() {
		$fixture = $this->create_legacy_site();
		$this->hold_lock( 'articles' );

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();
		$this->assertNotFalse( get_transient( Citecue_Folder_Index_Lifecycle::UPGRADE_RETRY_TRANSIENT ) );

		$this->release_locks();
		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$this->assertSame( 'draft', $this->status( $fixture['folder'] ) );
		$this->assertFalse( get_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION ) );
	}

	/**
	 * @return void
	 */
	public function test_the_upgrade_runs_once() {
		$fixture = $this->create_legacy_site();
		update_option( Citecue_Folder_Index_Lifecycle::UPGRADED_OPTION, 1 );

		Citecue_Folder_Index_Lifecycle::maybe_upgrade();

		$this->assertSame( '', get_post( $fixture['folder'] )->post_content );
		$this->assertSame( 'draft', $this->status( $fixture['folder'] ) );
	}

	/**
	 * Publishes the fixture's index through the sweep.
	 *
	 * @return array{folder:int,answers:int[],calendar:int[]}
	 */
	private function create_published_index() {
		$fixture = $this->create_aeotools_fixture();
		Citecue_Folder_Index_Lifecycle::sweep();
		$this->assertSame( 'publish', $this->status( $fixture['folder'] ) );
		return $fixture;
	}

	/**
	 * @return void
	 */
	public function test_deactivation_parks_published_index_pages_and_reactivation_restores_them() {
		$fixture = $this->create_published_index();
		$folder  = $fixture['folder'];

		Citecue_Plugin::deactivate();

		$this->assertSame( 'draft', $this->status( $folder ) );
		$this->assertSame( array( $folder ), get_option( Citecue_Folder_Index::OPTION_PARKED ) );
		$this->assertSame( array( $folder ), Citecue_Folder_Index::index_pages() );

		Citecue_Plugin::activate();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertFalse( get_option( Citecue_Folder_Index::OPTION_PARKED ) );
		$this->assertSame( array( $folder ), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * @return void
	 */
	public function test_an_index_the_customer_drafted_before_deactivating_stays_drafted() {
		$fixture = $this->create_published_index();
		$folder  = $fixture['folder'];
		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'draft',
			)
		);

		Citecue_Folder_Index_Lifecycle::park();
		$this->assertSame( array(), get_option( Citecue_Folder_Index::OPTION_PARKED, array() ) );
		Citecue_Folder_Index_Lifecycle::unpark();

		$this->assertSame( 'draft', $this->status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_a_parked_page_the_customer_trashed_meanwhile_stays_trashed() {
		$fixture = $this->create_published_index();
		$folder  = $fixture['folder'];

		Citecue_Folder_Index_Lifecycle::park();
		wp_trash_post( $folder );
		Citecue_Folder_Index_Lifecycle::unpark();

		$this->assertSame( 'trash', $this->status( $folder ) );
		$this->assertFalse( get_option( Citecue_Folder_Index::OPTION_PARKED ) );
	}

	/**
	 * A customer who removed the block has taken the page over: it does not
	 * go empty without the plugin, and CiteCue never re-statuses it.
	 *
	 * @return void
	 */
	public function test_an_index_whose_block_the_customer_removed_is_not_parked() {
		$fixture = $this->create_published_index();
		$folder  = $fixture['folder'];
		wp_update_post(
			array(
				'ID'           => $folder,
				'post_content' => '<p>Our own list.</p>',
			)
		);

		Citecue_Folder_Index_Lifecycle::park();

		$this->assertSame( 'publish', $this->status( $folder ) );
		$this->assertSame( array(), get_option( Citecue_Folder_Index::OPTION_PARKED, array() ) );
	}

	/**
	 * A page the customer edited while the plugin was off is theirs.
	 *
	 * @return void
	 */
	public function test_a_parked_page_edited_meanwhile_is_not_republished_on_activation() {
		$edited = $this->create_published_index()['folder'];
		$locked = $this->create_folder_page( 'guides' );
		$this->create_answer_page( $locked, 'g1', '2026-11-01 10:00:00' );
		Citecue_Folder_Index_Lifecycle::sweep();
		$this->assertSame( 'publish', $this->status( $locked ) );

		Citecue_Folder_Index_Lifecycle::park();
		wp_update_post(
			array(
				'ID'           => $edited,
				'post_content' => '<p>Our own list.</p>',
			)
		);
		wp_update_post(
			array(
				'ID'            => $locked,
				'post_password' => 'secret',
			)
		);

		Citecue_Plugin::activate();

		$this->assertSame( 'draft', $this->status( $edited ) );
		$this->assertSame( 'draft', $this->status( $locked ) );
		$this->assertFalse( get_option( Citecue_Folder_Index::OPTION_PARKED ) );
	}

	/**
	 * A write another folder's sweep made since this request cached the option
	 * is merged, not overwritten: the option is re-read from its row under the
	 * option lock.
	 *
	 * @return void
	 */
	public function test_recording_an_index_keeps_ids_another_request_wrote() {
		$a = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $a, 'a1', '2026-11-01 10:00:00' );
		update_option( Citecue_Folder_Index::OPTION_PAGES, array( 111 ) );
		// A stale options cache, as in a request that loaded before the other write.
		wp_cache_set( Citecue_Folder_Index::OPTION_PAGES, array( 111 ), 'options' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", maybe_serialize( array( 111, 222 ) ), Citecue_Folder_Index::OPTION_PAGES ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		Citecue_Folder_Index_Lifecycle::sweep();

		$pages = Citecue_Folder_Index::index_pages();
		$this->assertContains( 111, $pages );
		$this->assertContains( 222, $pages );
		$this->assertContains( $a, $pages );
		$this->assertSame( 'publish', $this->status( $a ) );
	}

	/**
	 * The option lock is held while the option is written, and released after.
	 *
	 * @return void
	 */
	public function test_a_busy_option_lock_leaves_the_page_a_draft() {
		$a = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $a, 'a1', '2026-11-01 10:00:00' );
		$this->hold_lock( Citecue_Folder_Index_Lifecycle::OPTION_LOCK );
		$this->capture_log();

		Citecue_Folder_Index_Lifecycle::sweep();

		$this->assertSame( 'draft', $this->status( $a ) );
		$this->assertNotContains( $a, Citecue_Folder_Index::index_pages() );
	}

	/**
	 * A network deactivation parks the index of every site, and a network
	 * activation brings them back.
	 *
	 * @group multisite
	 * @return void
	 */
	public function test_network_wide_deactivation_parks_every_site_and_activation_restores_them() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires a multisite install.' );
		}

		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		Citecue_Folder_Index::reset();
		$folder = $this->create_folder_page( 'articles' );
		$this->create_answer_page( $folder, 'a1', '2026-11-01 10:00:00' );
		Citecue_Folder_Index_Lifecycle::sweep();
		$this->assertSame( 'publish', $this->status( $folder ) );
		restore_current_blog();
		Citecue_Folder_Index::reset();

		Citecue_Plugin::deactivate( true );

		switch_to_blog( $other );
		$this->assertSame( 'draft', $this->status( $folder ) );
		restore_current_blog();

		Citecue_Plugin::activate( true );

		switch_to_blog( $other );
		$this->assertSame( 'publish', $this->status( $folder ) );
		restore_current_blog();
	}
}
