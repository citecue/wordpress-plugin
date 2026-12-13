<?php
/**
 * What the folder index lists: the data layer behind the block, the empty-404
 * rule and the publish-once sweep.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Folder_Index
 */
class Test_Citecue_Folder_Index_Items extends Citecue_Folder_Index_Test_Case {

	/**
	 * IDs of the listed items.
	 *
	 * @param int $page_id Folder page ID.
	 * @param int $offset  Items to skip.
	 * @param int $limit   Items wanted.
	 * @return int[]
	 */
	private function ids( $page_id, $offset = 0, $limit = 20 ) {
		$list = Citecue_Folder_Index::listed_items( $page_id, $offset, $limit );
		return array_map( 'intval', wp_list_pluck( $list['items'], 'ID' ) );
	}

	/**
	 * @return void
	 */
	public function test_the_aeotools_site_lists_answers_and_calendar_newest_first() {
		$site = $this->create_aeotools_fixture();

		$expected = array_merge(
			array_reverse( $site['calendar'] ),
			array_reverse( $site['answers'] )
		);

		$this->assertSame( $expected, $this->ids( $site['folder'] ) );
	}

	/**
	 * @return void
	 */
	public function test_items_that_are_not_public_are_never_listed() {
		$folder = $this->create_folder_page();
		$shown  = $this->create_answer_page( $folder, 'shown', '2026-11-01 10:00:00' );
		$this->create_answer_page( $folder, 'secret', '2026-11-02 10:00:00', array( 'post_password' => 'pw' ) );
		$this->create_answer_page( $folder, 'private', '2026-11-03 10:00:00', array( 'post_status' => 'private' ) );
		$this->create_answer_page( $folder, 'draft', '2026-11-04 10:00:00', array( 'post_status' => 'draft' ) );
		$this->create_answer_page( $folder, 'pending', '2026-11-05 10:00:00', array( 'post_status' => 'pending' ) );
		$this->create_answer_page( $folder, 'future', gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ), array( 'post_status' => 'future' ) );
		$cal = $this->create_calendar_post( 'cal-shown', '2026-11-06 10:00:00' );
		$this->create_calendar_post( 'cal-secret', '2026-11-07 10:00:00', array( 'post_password' => 'pw' ) );
		$this->create_calendar_post( 'cal-draft', '2026-11-08 10:00:00', array( 'post_status' => 'draft' ) );

		$this->assertSame( array( $cal, $shown ), $this->ids( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_customer_made_children_are_listed() {
		$folder   = $this->create_folder_page();
		$answer   = $this->create_answer_page( $folder, 'answer', '2026-11-01 10:00:00' );
		$customer = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $folder,
				'post_date'   => '2026-11-02 10:00:00',
			)
		);

		$this->assertSame( array( $customer, $answer ), $this->ids( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_calendar_posts_are_listed_on_the_current_folder_only() {
		$current = $this->create_folder_page( 'articles' );
		$other   = $this->create_folder_page( 'guides' );
		$this->create_answer_page( $current, 'newest', '2026-12-01 10:00:00' );
		$this->create_answer_page( $other, 'older', '2026-11-01 10:00:00' );
		$cal = $this->create_calendar_post( 'cal', '2026-11-15 10:00:00' );

		$this->assertContains( $cal, $this->ids( $current ) );
		$this->assertNotContains( $cal, $this->ids( $other ) );
	}

	/**
	 * @return void
	 */
	public function test_a_calendar_page_is_listed_once_as_a_child() {
		$folder = $this->create_folder_page();
		$page   = $this->create_calendar_post(
			'cal-page',
			'2026-12-01 10:00:00',
			array(
				'post_type'   => 'page',
				'post_parent' => $folder,
			)
		);
		$this->create_answer_page( $folder, 'answer', '2026-11-01 10:00:00' );

		$ids = $this->ids( $folder );
		$this->assertSame( 1, count( array_keys( $ids, $page, true ) ) );
		$this->assertSame( 2, count( $ids ) );
	}

	/**
	 * @return void
	 */
	public function test_the_current_folder_is_the_parent_of_the_newest_citecue_page() {
		$old = $this->create_folder_page( 'old' );
		$new = $this->create_folder_page( 'new' );
		$this->create_answer_page( $old, 'a', '2026-11-01 10:00:00' );
		$this->create_answer_page( $new, 'b', '2026-12-01 10:00:00' );

		$this->assertSame( $new, Citecue_Folder_Index::current_folder() );
	}

	/**
	 * @return void
	 */
	public function test_a_tie_for_the_newest_page_goes_to_the_lowest_id() {
		$first  = $this->create_folder_page( 'first' );
		$second = $this->create_folder_page( 'second' );
		$this->create_answer_page( $second, 'b', '2026-12-01 10:00:00' );
		$this->create_answer_page( $first, 'a', '2026-12-01 10:00:00' );

		$this->assertSame( min( $first, $second ), Citecue_Folder_Index::current_folder() );
	}

	/**
	 * @return void
	 */
	public function test_with_no_current_folder_only_children_are_listed() {
		$folder = $this->create_folder_page();
		$this->create_calendar_post( 'cal', '2026-12-01 10:00:00' );
		$customer = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $folder,
			)
		);

		$this->assertSame( 0, Citecue_Folder_Index::current_folder() );
		$this->assertSame( array( $customer ), $this->ids( $folder ) );
	}

	/**
	 * A published page of the customer's own, or a CiteCue page that does not
	 * sit under a folder page, never makes a folder current.
	 *
	 * @return void
	 */
	public function test_only_citecue_pages_under_a_folder_page_make_it_current() {
		$folder = $this->create_folder_page();
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $folder,
			)
		);
		$plain_parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->create_answer_page( $plain_parent, 'loose', '2026-12-01 10:00:00' );

		$this->assertSame( 0, Citecue_Folder_Index::current_folder() );
	}

	/**
	 * @return void
	 */
	public function test_only_the_deepest_level_of_a_folder_is_current() {
		$top  = $this->create_folder_page( 'resources' );
		$deep = $this->create_folder_page( 'guides', $top );
		$this->create_answer_page( $deep, 'a', '2026-12-01 10:00:00' );
		$this->create_answer_page( $top, 'b', '2026-12-02 10:00:00' );

		$this->assertSame( $deep, Citecue_Folder_Index::current_folder() );
		$this->assertTrue( Citecue_Folder_Index::is_deepest_folder( $deep ) );
		$this->assertFalse( Citecue_Folder_Index::is_deepest_folder( $top ) );
		$this->assertSame( array( $deep ), Citecue_Folder_Index::deepest_folder_pages() );
	}

	/**
	 * @return void
	 */
	public function test_a_folder_move_hands_the_calendar_posts_to_the_new_folder() {
		$old = $this->create_folder_page( 'articles' );
		$new = $this->create_folder_page( 'guides' );
		$a   = $this->create_answer_page( $old, 'a', '2026-11-01 10:00:00' );
		$cal = $this->create_calendar_post( 'cal', '2026-11-02 10:00:00' );

		$this->assertContains( $cal, $this->ids( $old ) );

		wp_update_post(
			array(
				'ID'          => $a,
				'post_parent' => $new,
			)
		);
		Citecue_Folder_Index::reset();

		$this->assertSame( array( $cal, $a ), $this->ids( $new ) );
		$this->assertNotContains( $cal, $this->ids( $old ) );
		$this->assertSame( array(), $this->ids( $old ) );
	}

	/**
	 * @return void
	 */
	public function test_the_offset_window_and_the_has_more_flag() {
		$site = $this->create_aeotools_fixture();
		$all  = $this->ids( $site['folder'] );
		$this->assertCount( 10, $all );

		$first = Citecue_Folder_Index::listed_items( $site['folder'], 0, 4 );
		$this->assertSame( array_slice( $all, 0, 4 ), array_map( 'intval', wp_list_pluck( $first['items'], 'ID' ) ) );
		$this->assertTrue( $first['has_more'] );

		$last = Citecue_Folder_Index::listed_items( $site['folder'], 8, 4 );
		$this->assertSame( array_slice( $all, 8 ), array_map( 'intval', wp_list_pluck( $last['items'], 'ID' ) ) );
		$this->assertFalse( $last['has_more'] );

		$exact = Citecue_Folder_Index::listed_items( $site['folder'], 6, 4 );
		$this->assertCount( 4, $exact['items'] );
		$this->assertFalse( $exact['has_more'] );

		$past = Citecue_Folder_Index::listed_items( $site['folder'], 40, 20 );
		$this->assertSame( array(), $past['items'] );
		$this->assertFalse( $past['has_more'] );
	}

	/**
	 * @return void
	 */
	public function test_the_default_window_is_one_page_of_twenty() {
		$folder = $this->create_folder_page();
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->create_answer_page( $folder, 'p-' . $i, sprintf( '2026-10-%02d 10:00:00', $i ) );
		}

		$list = Citecue_Folder_Index::listed_items( $folder );
		$this->assertCount( Citecue_Folder_Index::PER_PAGE, $list['items'] );
		$this->assertTrue( $list['has_more'] );
	}

	/**
	 * @return void
	 */
	public function test_index_pages_reads_the_option_row_and_ignores_the_cache() {
		$this->assertSame( array(), Citecue_Folder_Index::index_pages() );

		update_option( Citecue_Folder_Index::OPTION_PAGES, array( 5, '7', 5 ) );
		// A stale object-cache entry must not win over the row.
		wp_cache_set( Citecue_Folder_Index::OPTION_PAGES, array( 99 ), 'options' );

		$this->assertSame( array( 5, 7 ), Citecue_Folder_Index::index_pages() );
	}

	/**
	 * @return void
	 */
	public function test_page_zero_or_a_non_page_lists_nothing() {
		$this->create_answer_page( 0, 'top-level', '2026-11-01 10:00:00' );
		$post = self::factory()->post->create();

		$this->assertSame( array(), Citecue_Folder_Index::listed_items( 0 )['items'] );
		$this->assertSame( array(), Citecue_Folder_Index::listed_items( $post )['items'] );
		$this->assertSame( array(), Citecue_Folder_Index::listed_items( 999999 )['items'] );
	}

	/**
	 * @return void
	 */
	public function test_a_list_is_worked_out_once_per_request_until_reset() {
		$folder = $this->create_folder_page();
		$this->create_answer_page( $folder, 'one', '2026-11-01 10:00:00' );
		$queries = 0;
		$count   = function ( $sql ) use ( &$queries ) {
			++$queries;
			return $sql;
		};

		Citecue_Folder_Index::listed_items( $folder, 0, 20 );
		add_filter( 'query', $count );
		Citecue_Folder_Index::listed_items( $folder, 0, 20 );
		remove_filter( 'query', $count );

		$this->assertSame( 0, $queries );
		$this->assertSame( 20, Citecue_Folder_Index::PER_PAGE );
		$this->assertSame( 500, Citecue_Folder_Index::MAX_PAGE );
	}
}
