<?php
/**
 * WordPress serves a published page whose parent is a draft page.
 *
 * Folder pages are created as drafts, so CiteCue relies on core serving the
 * child at /<parent>/<child>/ while the bare /<parent>/ stays a 404.
 *
 * @package Citecue
 */

/**
 * Serving of folder pages under a draft parent.
 */
class Test_Citecue_Page_Folders_Serving extends Citecue_Test_Case {

	/**
	 * Published child id.
	 *
	 * @var int
	 */
	private $child_id;

	/**
	 * Draft parent id.
	 *
	 * @var int
	 */
	private $parent_id;

	/**
	 * Creates a draft parent and a published child under pretty permalinks.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		flush_rewrite_rules();

		$this->parent_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'Resources',
				'post_name'   => 'resources',
			)
		);
		$this->child_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Child',
				'post_name'   => 'child',
				'post_parent' => $this->parent_id,
			)
		);
		wp_set_current_user( 0 );
	}

	/**
	 * The child's permalink nests under the draft parent's slug.
	 *
	 * @return void
	 */
	public function test_child_permalink_includes_draft_parent_slug() {
		$this->assertSame( home_url( '/resources/child/' ), get_permalink( $this->child_id ) );
	}

	/**
	 * Anonymous visitors get the child page.
	 *
	 * @return void
	 */
	public function test_child_is_served_publicly() {
		$this->go_to( home_url( '/resources/child/' ) );

		$this->assertFalse( is_404() );
		$this->assertTrue( is_page() );
		$this->assertSame( $this->child_id, get_queried_object_id() );
	}

	/**
	 * Canonical redirects leave the nested URL alone.
	 *
	 * @return void
	 */
	public function test_canonical_does_not_redirect_child() {
		$this->go_to( home_url( '/resources/child/' ) );

		$this->assertNull( redirect_canonical( home_url( '/resources/child/' ), false ) );
	}

	/**
	 * The draft parent itself is not public.
	 *
	 * @return void
	 */
	public function test_draft_parent_is_404_for_anonymous() {
		$this->go_to( home_url( '/resources/' ) );

		$this->assertTrue( is_404() );
	}
}
