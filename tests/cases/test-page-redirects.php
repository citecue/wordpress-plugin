<?php
/**
 * Historical page addresses and safe delivery redirects.
 *
 * @package Citecue
 */

/** Historical redirect behavior. */
class Test_Citecue_Page_Redirects extends Citecue_Test_Case {
	public function set_up() {
		parent::set_up();
		update_option( 'home', 'https://example.org' );
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function test_history_resolves_current_address_and_return_removes_destination() {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'latest',
			)
		);
		$this->assertTrue( Citecue_Page_Redirects::record( $id, home_url( '/first/' ), home_url( '/middle/' ) ) );
		$this->assertTrue( Citecue_Page_Redirects::record( $id, home_url( '/middle/' ), get_permalink( $id ) ) );
		$this->assertSame( array( '/first', '/middle' ), Citecue_Page_Redirects::paths( $id ) );
		$this->fake_crawler_request( '/first/?a=1&a=2&space=%20' );
		$this->assertSame( get_permalink( $id ) . '?a=1&a=2&space=%20', $this->proxy()->decide()['redirect'] );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'first',
			)
		);
		$this->assertTrue( Citecue_Page_Redirects::record( $id, home_url( '/latest/' ), get_permalink( $id ) ) );
		$this->assertSame( array(), get_post_meta( $id, '_citecue_move_path_' . hash( 'sha256', '/first' ), false ) );
		$this->fake_crawler_request( '/middle/' );
		$this->assertSame( get_permalink( $id ), $this->proxy()->decide()['redirect'] );
	}

	public function test_unpublished_history_blocks_cached_crawler_delivery_and_republishing_restores_redirect() {
		$this->configure_delivery();
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'new',
			)
		);
		Citecue_Page_Redirects::record( $id, home_url( '/old/' ), home_url( '/new/' ) );
		$url = $this->fake_crawler_request( '/old/' );
		$this->prime_page_cache( $url, 'private stale copy' );
		$this->assertPassedThrough( 'local-history', $this->proxy()->decide() );
		$this->assertSame( 0, $this->http->count( 'page' ) );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( get_permalink( $id ), $this->proxy()->decide()['redirect'] );
		wp_trash_post( $id );
		$this->assertPassedThrough( 'local-history', $this->proxy()->decide() );
	}

	public function test_real_replacement_page_is_never_redirected() {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'new',
			)
		);
		Citecue_Page_Redirects::record( $id, home_url( '/old/' ), get_permalink( $id ) );
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'old',
			)
		);
		$this->fake_crawler_request( '/old/' );
		$this->assertArrayNotHasKey( 'redirect', $this->proxy()->decide() );
	}

	public function test_root_and_query_only_drafts_are_not_recorded() {
		$id = self::factory()->post->create();
		Citecue_Page_Redirects::record( $id, home_url( '/?page_id=123' ), home_url( '/new/' ) );
		$this->assertSame( array(), get_post_meta( $id, '_citecue_move_path_' . hash( 'sha256', '' ), false ) );
	}

	public function test_subdirectory_history_head_and_ambiguous_owners() {
		update_option( 'home', 'https://example.org/blog' );
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'new',
			)
		);
		Citecue_Page_Redirects::record( $id, home_url( '/old/' ), get_permalink( $id ) );
		$this->fake_crawler_request( '/old/' );
		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		$this->assertSame( get_permalink( $id ), $this->proxy()->decide()['redirect'] );
		$other = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		Citecue_Page_Redirects::record( $other, home_url( '/old/' ), get_permalink( $other ) );
		$this->assertSame( array(), Citecue_Page_Redirects::paths( $id ) );
		$this->assertPassedThrough( 'local-history', $this->proxy()->decide() );
	}

	public function test_target_validation_and_query_fidelity() {
		$this->fake_crawler_request( '/old/?a=1&a=2&x=%2F' );
		$_SERVER['HTTP_HOST'] = 'attacker.example';
		$this->assertSame( 'https://example.org/new/?q=1&a=1&a=2&x=%2F', Citecue_Page_Redirects::target( 'https://example.org/new/?q=1' ) );
		foreach ( array( 'http://example.org/new/', 'https://other.example/new/', 'https://example.org:444/new/', 'https://user@example.org/new/', 'https://example.org/new/#x', "https://example.org/new/\r\nX: y", 'https://example.org/\\evil', 'https://example.org/old/', 'https://example.org/new/%0d%0a' ) as $bad ) {
			$this->assertSame( '', Citecue_Page_Redirects::target( $bad ), $bad );
		}
	}
	public function test_deleted_owner_removes_history_and_failed_history_write_returns_error() {
		$id   = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'new',
			)
		);
		$fail = static function ( $check, $object_id, $key ) {
			return 0 === strpos( $key, '_citecue_move_path_' ) ? false : $check;
		};
		add_filter( 'update_post_metadata', $fail, 10, 3 );
		$this->assertWPError( Citecue_Page_Redirects::record( $id, home_url( '/old/' ), get_permalink( $id ) ) );
		remove_filter( 'update_post_metadata', $fail, 10 );
		$this->assertTrue( Citecue_Page_Redirects::record( $id, home_url( '/old/' ), get_permalink( $id ) ) );
		wp_delete_post( $id, true );
		$this->fake_crawler_request( '/old/' );
		$this->assertFalse( Citecue_Page_Redirects::lookup()['known'] );
	}

	public function test_http_home_never_emits_redirect_and_manual_slug_change_keeps_history() {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'new',
			)
		);
		Citecue_Page_Redirects::record( $id, home_url( '/old/' ), get_permalink( $id ) );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'manual',
			)
		);
		$this->fake_crawler_request( '/old/' );
		$this->assertSame( get_permalink( $id ), $this->proxy()->decide()['redirect'] );
		update_option( 'home', 'http://example.org' );
		$this->assertPassedThrough( 'local-history', $this->proxy()->decide() );
	}
}
