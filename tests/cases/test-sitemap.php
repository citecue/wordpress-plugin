<?php
/**
 * The /citecue-sitemap.xml endpoint and its robots.txt line.
 *
 * The sitemap lists pages this plugin serves to AI crawlers and to nobody
 * else, so the property that matters most is who is told about it: a search
 * engine following one of these URLs gets WordPress's 404.
 *
 * @package Citecue
 */

/**
 * @covers Citecue_Sitemap
 */
class Test_Citecue_Sitemap extends Citecue_Test_Case {

	const BODY = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.org/ai-answers/a</loc></url></urlset>';

	const LINE = 'Sitemap: http://example.org/citecue-sitemap.xml';

	const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

	/**
	 * Sets up a configured site with GPTBot requesting the sitemap.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->configure_delivery();
		$this->fake_crawler_request( '/citecue-sitemap.xml' );
	}

	/**
	 * @return void
	 */
	public function test_a_crawler_gets_the_sitemap_and_it_is_cached() {
		$this->http->queue( 'sitemap', 200, self::BODY, array( 'etag' => '"v1"' ) );

		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertSame( 1, $this->http->count( 'sitemap' ) );

		$request = $this->http->last( 'sitemap' );
		$this->assertStringContainsString( 'k=' . self::PUBLIC_KEY, $request['url'] );
		$this->assertSame( 'Bearer ' . self::API_KEY, $request['args']['headers']['Authorization'] );
	}

	/**
	 * Search engines and people get a 404 for the pages listed, so they are
	 * not given the list.
	 *
	 * @dataProvider user_agents_without_access
	 * @param string $user_agent User agent.
	 * @return void
	 */
	public function test_nobody_else_gets_it( $user_agent ) {
		$this->plugin->cache->set_sitemap( self::BODY, '"v1"' );
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;

		$this->assertPassedThrough( 'not-a-crawler', $this->sitemap()->decide() );
		$this->assertSame( "User-agent: *\n", $this->sitemap()->add_robots_line( "User-agent: *\n", true ) );
		$this->assertSame( 0, $this->http->count() );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function user_agents_without_access() {
		return array(
			'Googlebot' => array( self::GOOGLEBOT ),
			'bingbot'   => array( 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)' ),
			'a browser' => array( 'Mozilla/5.0 (Macintosh) Chrome/126.0.0.0 Safari/537.36' ),
			'nothing'   => array( '' ),
		);
	}

	/**
	 * @return void
	 */
	public function test_other_urls_and_methods_are_left_alone() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertPassedThrough( 'not-sitemap', $this->sitemap()->decide() );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/wp-sitemap.xml';
		$this->assertPassedThrough( 'not-sitemap', $this->sitemap()->decide() );
		$this->assertSame( 0, $this->http->count() );
	}

	/**
	 * With page serving off, the listed pages would not open for anyone.
	 *
	 * @return void
	 */
	public function test_it_is_off_when_page_serving_is_off() {
		$this->configure_delivery( array( 'serve_enabled' => false ) );

		$this->assertPassedThrough( 'not-configured', $this->sitemap()->decide() );
		$this->assertSame( '', $this->sitemap()->add_robots_line( '', true ) );
		$this->assertSame( 0, $this->http->count() );
	}

	/**
	 * @return void
	 */
	public function test_the_serving_veto_applies() {
		add_filter( 'citecue_should_serve', '__return_false' );

		$this->assertPassedThrough( 'vetoed', $this->sitemap()->decide() );
		$this->assertSame( '', $this->sitemap()->add_robots_line( '', true ) );
		$this->assertSame( 0, $this->http->count() );
	}

	/**
	 * @return void
	 */
	public function test_a_stale_copy_is_revalidated() {
		$this->stale_cache();
		$this->http->queue( 'sitemap', 304 );

		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertSame( 1, $this->http->count( 'sitemap' ) );
		$this->assertSame( '"v1"', $this->http->last( 'sitemap' )['args']['headers']['If-None-Match'] );
	}

	/**
	 * CiteCue answers 404 for "nothing to list" and for "discovery is off".
	 *
	 * @return void
	 */
	public function test_404_evicts_the_copy_and_is_remembered() {
		$this->stale_cache();
		$this->http->queue( 'sitemap', 404 );

		$this->assertPassedThrough( 'nothing-upstream', $this->sitemap()->decide() );
		$this->assertNull( $this->plugin->cache->get_sitemap() );
		$this->assertPassedThrough( 'recent-miss', $this->sitemap()->decide() );
		$this->assertSame( 1, $this->http->count( 'sitemap' ) );
	}

	/**
	 * @return void
	 */
	public function test_failures_serve_the_stale_copy_and_open_the_circuit() {
		$this->stale_cache();
		$this->http->queue_error( 'sitemap' );

		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertTrue( $this->plugin->cache->is_circuit_open() );
		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertSame( 1, $this->http->count( 'sitemap' ) );
	}

	/**
	 * @return void
	 */
	public function test_failures_without_a_copy_pass_through() {
		$this->http->queue( 'sitemap', 500, 'Internal Server Error' );

		$this->assertPassedThrough( 'server-error', $this->sitemap()->decide() );
		$this->assertPassedThrough( 'circuit-open', $this->sitemap()->decide() );
	}

	/**
	 * @return void
	 */
	public function test_401_records_the_auth_failure_and_backs_off() {
		$this->http->queue( 'sitemap', 401 );

		$this->assertPassedThrough( 'unauthorized', $this->sitemap()->decide() );
		$this->assertNotFalse( get_option( 'citecue_auth_failed' ) );
		$this->assertTrue( $this->plugin->cache->is_circuit_open() );
	}

	/**
	 * @return void
	 */
	public function test_lookups_are_capped_by_the_shared_budget() {
		$this->exhaust_lookup_budget();
		$this->assertPassedThrough( 'budget-exhausted', $this->sitemap()->decide() );

		$this->stale_cache();
		$this->assertServed( self::BODY, $this->sitemap()->decide() );
		$this->assertSame( 0, $this->http->count() );
	}

	/**
	 * Through the real filter, so the hook registration is covered too. No
	 * request is queued: robots.txt must never wait on CiteCue.
	 *
	 * @return void
	 */
	public function test_robots_txt_declares_it_to_a_crawler() {
		$this->assertSame(
			"User-agent: *\nDisallow: /private/\n" . self::LINE . "\n",
			$this->sitemap()->add_robots_line( "User-agent: *\nDisallow: /private/", true )
		);
		$this->assertStringContainsString( "\n" . self::LINE . "\n", apply_filters( 'robots_txt', "User-agent: *\n", true ) );
		$this->assertSame( 0, $this->http->count() );
	}

	/**
	 * @return void
	 */
	public function test_robots_txt_declares_it_once() {
		$once = $this->sitemap()->add_robots_line( "User-agent: *\n", true );

		$this->assertSame( $once, $this->sitemap()->add_robots_line( $once, true ) );
	}

	/**
	 * "Discourage search engines from indexing this site" is on.
	 *
	 * @return void
	 */
	public function test_robots_txt_is_untouched_on_a_non_public_site() {
		$this->assertSame( "User-agent: *\n", $this->sitemap()->add_robots_line( "User-agent: *\n", false ) );
	}

	/**
	 * Caches a sitemap that is already past its freshness window.
	 *
	 * @return void
	 */
	private function stale_cache() {
		// Forces the lazily generated key salt into existence.
		$this->plugin->cache->get_sitemap();

		set_transient(
			'citecue_smap_' . get_option( 'citecue_cache_salt' ),
			array(
				'body'      => self::BODY,
				'etag'      => '"v1"',
				'cached_at' => time() - ( Citecue_Sitemap::FRESH_SECONDS + 1 ),
			),
			DAY_IN_SECONDS
		);
	}
}
