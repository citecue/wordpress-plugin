<?php
/**
 * The folder index front end: the block, the empty-404 rule, paging, canonical
 * URLs and the back link.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Folder_Index_Front
 */
class Test_Citecue_Folder_Index_Front extends Citecue_Folder_Index_Test_Case {

	/**
	 * Registers a page as an index page, as the sweep would.
	 *
	 * @param int $id Page ID.
	 * @return void
	 */
	private function make_index( $id ) {
		update_option( Citecue_Folder_Index::OPTION_PAGES, array( (int) $id ) );
		Citecue_Folder_Index::reset();
	}

	/**
	 * Publishes a folder page and registers it as an index.
	 *
	 * @param int $id Page ID.
	 * @return void
	 */
	private function publish_index( $id ) {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->make_index( $id );
	}

	/**
	 * Visits the page and runs the 404 rule, as WordPress does.
	 *
	 * @param int      $id   Page ID.
	 * @param int|null $page ?citecue_page value.
	 * @return void
	 */
	private function visit( $id, $page = null ) {
		Citecue_Folder_Index::reset();
		$url = '/?page_id=' . $id;
		if ( null !== $page ) {
			$url .= '&citecue_page=' . $page;
		}
		$this->go_to( $url );
		do_action( 'template_redirect' );
	}

	/**
	 * Renders the page's block output on the current request.
	 *
	 * @param int $id Page ID.
	 * @return string
	 */
	private function render( $id ) {
		return do_blocks( get_post_field( 'post_content', $id ) );
	}

	/**
	 * @return void
	 */
	public function test_block_lists_items_with_escaped_title_date_and_summary() {
		$folder = $this->create_folder_page();
		$one    = $this->create_answer_page(
			$folder,
			'one',
			'2026-11-01 10:00:00',
			array(
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>Body <b>text</b> here.</p><!-- /wp:paragraph -->[gallery]',
			)
		);
		// Bypass kses, as an importer or a privileged user can.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'A <script>alert(1)</script> & B' ), array( 'ID' => $one ) );
		clean_post_cache( $one );
		$this->create_answer_page( $folder, 'two', '2026-11-02 10:00:00', array( 'post_excerpt' => 'Hand written <i>excerpt</i>' ) );
		$this->publish_index( $folder );
		$this->visit( $folder );

		$html = $this->render( $folder );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'A &lt;script&gt;', $html );
		$this->assertStringContainsString( get_permalink( get_page_by_path( 'articles/one' ) ), $html );
		$this->assertStringContainsString( 'Body text here.', $html );
		$this->assertStringNotContainsString( '[gallery]', $html );
		$this->assertStringContainsString( 'Hand written excerpt', $html );
		$this->assertLessThan( strpos( $html, 'A &lt;script' ), strpos( $html, 'Two' ), 'Newest first.' );
	}

	/**
	 * @return void
	 */
	public function test_block_paginates_twenty_per_page_with_links() {
		$folder = $this->create_folder_page();
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->create_answer_page( $folder, 'a-' . $i, sprintf( '2026-10-%02d 10:00:00', $i ) );
		}
		$this->publish_index( $folder );

		$this->visit( $folder );
		$html = $this->render( $folder );
		$this->assertSame( 20, substr_count( $html, 'citecue-folder-index__item' ) );
		$this->assertStringContainsString( 'citecue_page=2', $html );
		$this->assertStringNotContainsString( 'citecue_page=0', $html );

		$this->visit( $folder, 2 );
		$this->assertFalse( is_404() );
		$html = $this->render( $folder );
		$this->assertSame( 5, substr_count( $html, 'citecue-folder-index__item' ) );
		$this->assertStringNotContainsString( 'citecue_page=3', $html );
		$this->assertStringContainsString( get_permalink( $folder ), $html );
	}

	/**
	 * @return void
	 */
	public function test_zero_and_garbage_page_numbers_mean_page_one() {
		$folder = $this->create_folder_page();
		$this->create_answer_page( $folder, 'one', '2026-11-01 10:00:00' );
		$this->publish_index( $folder );

		foreach ( array( '0', 'abc', '-3' ) as $bad ) {
			$this->visit( $folder, $bad );
			$this->assertFalse( is_404(), "citecue_page=$bad" );
			$this->assertStringContainsString( 'citecue-folder-index__item', $this->render( $folder ) );
		}
	}

	/**
	 * A page number above the cap is past the end.
	 *
	 * @return void
	 */
	public function test_a_huge_page_number_is_404() {
		$folder = $this->create_folder_page();
		$this->create_answer_page( $folder, 'one', '2026-11-01 10:00:00' );
		$this->publish_index( $folder );
		$this->visit( $folder, Citecue_Folder_Index::MAX_PAGE + 1 );
		$this->assertTrue( is_404() );
		$this->assertSame( '', $this->render( $folder ) );
		$this->visit( $folder, 100000 );
		$this->assertTrue( is_404() );
		$this->assertSame( 500, Citecue_Folder_Index::MAX_PAGE );
	}

	/**
	 * @return void
	 */
	public function test_past_the_end_is_404() {
		$folder = $this->create_folder_page();
		$this->create_answer_page( $folder, 'one', '2026-11-01 10:00:00' );
		$this->publish_index( $folder );

		$this->visit( $folder, 2 );

		$this->assertTrue( is_404() );
	}

	/**
	 * @return void
	 */
	public function test_empty_index_is_404_and_serves_again_after_an_item_is_published() {
		$folder = $this->create_folder_page();
		$child  = $this->create_answer_page( $folder, 'one', '2026-11-01 10:00:00', array( 'post_status' => 'draft' ) );
		$this->publish_index( $folder );

		$this->visit( $folder );
		$this->assertTrue( is_404() );

		wp_update_post(
			array(
				'ID'          => $child,
				'post_status' => 'publish',
			)
		);
		$this->visit( $folder );

		$this->assertFalse( is_404() );
		$this->assertSame( 'publish', get_post_status( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_page_without_the_block_is_served_normally_even_when_empty() {
		$folder = $this->create_folder_page( 'articles', 0, 'Customer wrote this.' );
		$this->publish_index( $folder );

		$this->visit( $folder );

		$this->assertFalse( is_404() );
	}

	/**
	 * @return void
	 */
	public function test_page_not_in_the_option_gets_no_404_rule_and_no_list() {
		$folder = $this->create_folder_page();
		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'publish',
			)
		);
		Citecue_Folder_Index::reset();

		$this->visit( $folder );

		$this->assertFalse( is_404() );
		$this->assertSame( '', trim( $this->render( $folder ) ) );
	}

	/**
	 * @return void
	 */
	public function test_other_pages_and_non_page_requests_are_untouched() {
		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->make_index( $this->create_folder_page() );

		$this->visit( $other );
		$this->assertFalse( is_404() );

		Citecue_Folder_Index::reset();
		$this->go_to( '/' );
		do_action( 'template_redirect' );
		$this->assertFalse( is_404() );
	}

	/**
	 * @return void
	 */
	public function test_the_404_handler_runs_after_the_proxy_and_before_canonical_redirects() {
		global $wp_filter;
		$found = null;
		foreach ( $wp_filter['template_redirect']->callbacks[1] as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Citecue_Folder_Index_Front && 'maybe_404' === $callback['function'][1] ) {
				$found = true;
			}
		}
		$this->assertTrue( $found );
	}

	/**
	 * @return void
	 */
	public function test_citecue_page_is_not_redirected_by_canonical_redirect() {
		$this->set_permalink_structure( '/%postname%/' );
		$folder = $this->create_folder_page();
		for ( $i = 1; $i <= 22; $i++ ) {
			$this->create_answer_page( $folder, 'a-' . $i, sprintf( '2026-10-%02d 10:00:00', $i ) );
		}
		$this->publish_index( $folder );

		$this->go_to( home_url( '/articles/?citecue_page=2' ) );

		$this->assertTrue( is_page() );
		$this->assertNull( redirect_canonical( home_url( '/articles/?citecue_page=2' ), false ) );
	}

	/**
	 * @return void
	 */
	public function test_canonical_is_its_own_url_on_later_pages_and_bare_on_page_one() {
		$folder = $this->create_folder_page();
		for ( $i = 1; $i <= 22; $i++ ) {
			$this->create_answer_page( $folder, 'a-' . $i, sprintf( '2026-10-%02d 10:00:00', $i ) );
		}
		$this->publish_index( $folder );

		$this->visit( $folder, 2 );
		$this->assertSame( add_query_arg( 'citecue_page', 2, get_permalink( $folder ) ), wp_get_canonical_url( $folder ) );
		$this->assertSame( add_query_arg( 'citecue_page', 2, get_permalink( $folder ) ), apply_filters( 'wpseo_canonical', 'x' ) );
		$this->assertSame( add_query_arg( 'citecue_page', 2, get_permalink( $folder ) ), apply_filters( 'rank_math/frontend/canonical', 'x' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Rank Math's hook name.

		$this->visit( $folder );
		$this->assertSame( get_permalink( $folder ), wp_get_canonical_url( $folder ) );
		$this->assertSame( 'x', apply_filters( 'wpseo_canonical', 'x' ) );

		$this->visit( $folder, 1 );
		$this->assertSame( get_permalink( $folder ), wp_get_canonical_url( $folder ) );
	}

	/**
	 * @return void
	 */
	public function test_back_link_shows_only_while_the_parent_is_published_and_in_the_option() {
		$folder = $this->create_folder_page( 'articles', 0, null, 'publish' );
		$child  = $this->create_answer_page( $folder, 'one', '2026-11-01 10:00:00' );
		wp_update_post(
			array(
				'ID'         => $folder,
				'post_title' => 'Guides & <b>Tips</b>',
			)
		);

		$this->make_index( $folder );
		$this->go_to( '/?page_id=' . $child );
		$html = $this->content_of( $child );
		$this->assertStringContainsString( 'More from', $html );
		$this->assertStringContainsString( 'Guides &amp; ', $html );
		$this->assertStringNotContainsString( '<b>Tips</b>', $html );
		$this->assertStringContainsString( get_permalink( $folder ), $html );

		delete_option( Citecue_Folder_Index::OPTION_PAGES );
		$this->assertStringNotContainsString( 'More from', $this->content_of( $child ) );

		$this->make_index( $folder );
		wp_update_post(
			array(
				'ID'          => $folder,
				'post_status' => 'draft',
			)
		);
		$this->assertStringNotContainsString( 'More from', $this->content_of( $child ) );
	}

	/**
	 * Runs the_content for a singular main-query request, inside the loop.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private function content_of( $id ) {
		$this->go_to( '/?page_id=' . $id );
		global $wp_query;
		$this->assertTrue( have_posts() );
		$wp_query->the_post();
		$out = apply_filters( 'the_content', get_post_field( 'post_content', $id ) );
		wp_reset_postdata();
		return $out;
	}

	/**
	 * @return void
	 */
	public function test_block_is_registered_and_the_editor_script_is_enqueued_for_it() {
		$type = WP_Block_Type_Registry::get_instance()->get_registered( Citecue_Folder_Index::BLOCK );
		$this->assertNotNull( $type );
		$this->assertSame( 'citecue-folder-index-block', $type->editor_script );
		$this->assertTrue( wp_script_is( 'citecue-folder-index-block', 'registered' ) );
	}

	/**
	 * @return void
	 */
	public function test_citecue_page_is_a_public_query_var() {
		global $wp;
		$this->assertContains( 'citecue_page', apply_filters( 'query_vars', $wp->public_query_vars ) );
	}
}
