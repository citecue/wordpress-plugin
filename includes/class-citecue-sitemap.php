<?php
/**
 * Serves /citecue-sitemap.xml, the list of the answer pages and articles that
 * exist only at CiteCue, and declares it in robots.txt — to AI crawlers only.
 *
 * Only to them because only they can open those pages: {@see Citecue_Proxy}
 * answers a matched AI crawler, and anyone else asking for the same URL gets
 * WordPress's 404. A search engine handed this list would collect nothing but
 * errors. Pages published in WordPress itself need none of this; they are in
 * the site's own sitemap already.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answer-page sitemap endpoint and its robots.txt line.
 */
class Citecue_Sitemap {

	/** Where the sitemap lives, under the WordPress root. The same path CiteCue's Cloudflare Worker uses. */
	const PATH = '/citecue-sitemap.xml';

	/** How long a fetched sitemap stays fresh before we revalidate. */
	const FRESH_SECONDS = 5 * MINUTE_IN_SECONDS;

	/**
	 * The X-Citecue value on a served sitemap.
	 *
	 * Deliberately NOT the Worker's `sitemap`. CiteCue's install check asks as
	 * GPTBot, and reads that exact value as "safe to submit to Search Console"
	 * — true of the Worker, which serves these pages to everyone, and false
	 * here, where Googlebot would get a 404 for the sitemap and every page in it.
	 */
	const MARKER = 'crawler-sitemap';

	/**
	 * Plugin container.
	 *
	 * @var Citecue_Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Citecue_Plugin $plugin Plugin container.
	 */
	public function __construct( Citecue_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks the endpoint and the robots.txt line. The line goes in last:
	 * several SEO plugins replace the whole robots.txt body from a late filter.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 0 );
		add_filter( 'robots_txt', array( $this, 'add_robots_line' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Serves the sitemap when this request targets it and CiteCue has one.
	 *
	 * @return void
	 */
	public function maybe_serve() {
		$decision = $this->decide();

		if ( $decision['serve'] ) {
			$this->serve( $decision['body'] );
		}
	}

	/**
	 * Appends the `Sitemap:` line for an AI crawler. Makes no network call:
	 * robots.txt decides whether a site is crawled at all, so it must never
	 * wait on CiteCue. The price is that the line can point at a 404 while
	 * there is nothing to list, which crawlers ignore.
	 *
	 * @param string $output    The robots.txt body so far.
	 * @param bool   $is_public Whether the site allows search engines.
	 * @return string
	 */
	public function add_robots_line( $output, $is_public ) {
		$output = (string) $output;
		if ( ! $is_public || '' !== $this->refusal() ) {
			return $output;
		}

		$line = 'Sitemap: ' . home_url( self::PATH );
		if ( false !== strpos( $output, $line ) ) {
			return $output;
		}

		// Without the newline, a body that does not end in one would have its
		// last rule and this line joined into a single meaningless value.
		$separator = ( '' === $output || "\n" === substr( $output, -1 ) ) ? '' : "\n";

		return $output . $separator . $line . "\n";
	}

	/**
	 * Decides what this request should get, without emitting anything — the
	 * testable counterpart of {@see self::serve()}, which ends the request.
	 *
	 * @return array{serve:bool,body:string,reason:string}
	 */
	public function decide() {
		if ( ! $this->is_sitemap_request() ) {
			return self::pass( 'not-sitemap' );
		}

		$refusal = $this->refusal();
		if ( '' !== $refusal ) {
			return self::pass( $refusal );
		}

		$cache  = $this->plugin->cache;
		$cached = $cache->get_sitemap();

		if ( $cached && $cache->is_fresh( $cached, self::FRESH_SECONDS ) ) {
			return self::body( $cached['body'], 'cached' );
		}
		if ( $cache->is_circuit_open() ) {
			return self::cached_or_pass( $cached, 'circuit-open' );
		}
		if ( $cache->is_recent_sitemap_miss() ) {
			return self::pass( 'recent-miss' );
		}
		// Shared with every other path that calls CiteCue, so a spoofed crawler
		// User-Agent cannot buy extra outbound calls here.
		if ( ! $cache->consume_lookup_budget() ) {
			return self::cached_or_pass( $cached, 'budget-exhausted' );
		}

		$response = $this->plugin->api->get_sitemap( $cached ? $cached['etag'] : '' );

		if ( is_wp_error( $response ) ) {
			$cache->trip_circuit();
			return self::cached_or_pass( $cached, 'transport-error' );
		}

		switch ( $response['status'] ) {
			case 200:
				$cache->set_sitemap( $response['body'], $response['etag'] );
				return self::body( $response['body'], 'fresh' );

			case 304:
				if ( ! $cached ) {
					return self::pass( 'revalidated-without-cache' );
				}
				$cache->set_sitemap( $cached['body'], $cached['etag'] );
				return self::body( $cached['body'], 'revalidated' );

			case 401:
				update_option( 'citecue_auth_failed', time(), false );
				$cache->trip_circuit( Citecue_Cache::AUTH_CIRCUIT_TTL );
				return self::pass( 'unauthorized' );

			case 404:
				// Nothing to list, or answer-page discovery is off at CiteCue.
				// Evict the copy so it cannot resurface on a later failure.
				$cache->delete_sitemap();
				$cache->set_sitemap_miss();
				return self::pass( 'nothing-upstream' );

			default:
				$cache->trip_circuit();
				return self::cached_or_pass( $cached, 'server-error' );
		}
	}

	/**
	 * Why the current visitor may not be told about the sitemap, or ''. The
	 * same conditions under which {@see Citecue_Proxy} would serve them the
	 * pages it lists.
	 *
	 * @return string
	 */
	private function refusal() {
		$settings = $this->plugin->settings;
		if ( ! $settings->get( 'serve_enabled' ) || ! $settings->is_delivery_configured() ) {
			return 'not-configured';
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$crawler    = $this->plugin->crawlers->match( $user_agent );
		if ( null === $crawler ) {
			return 'not-a-crawler';
		}

		/** This filter is documented in includes/class-citecue-proxy.php */
		if ( ! apply_filters( 'citecue_should_serve', true, $crawler, home_url( self::PATH ) ) ) {
			return 'vetoed';
		}

		return '';
	}

	/**
	 * Whether the current request targets the sitemap.
	 *
	 * @return bool
	 */
	private function is_sitemap_request() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return false;
		}

		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );

		return (string) wp_parse_url( home_url( self::PATH ), PHP_URL_PATH ) === $path;
	}

	/**
	 * A "leave this request to WordPress" decision.
	 *
	 * @param string $reason Why nothing is served (diagnostic only).
	 * @return array{serve:bool,body:string,reason:string}
	 */
	private static function pass( $reason ) {
		return array(
			'serve'  => false,
			'body'   => '',
			'reason' => $reason,
		);
	}

	/**
	 * A "serve this sitemap" decision.
	 *
	 * @param string $body   Sitemap XML.
	 * @param string $reason Where the body came from (diagnostic only).
	 * @return array{serve:bool,body:string,reason:string}
	 */
	private static function body( $body, $reason ) {
		return array(
			'serve'  => true,
			'body'   => $body,
			'reason' => $reason,
		);
	}

	/**
	 * Degrades to the copy we hold, or to WordPress when there is none.
	 *
	 * @param array|null $cached Cache entry.
	 * @param string     $reason Why CiteCue was not asked, or did not answer.
	 * @return array{serve:bool,body:string,reason:string}
	 */
	private static function cached_or_pass( $cached, $reason ) {
		return $cached ? self::body( $cached['body'], $reason ) : self::pass( $reason );
	}

	/**
	 * Emits the sitemap and ends the request. Never stored by a page cache,
	 * which would hand this crawler-only answer to everyone.
	 *
	 * @param string $body Sitemap XML.
	 * @return void
	 */
	private function serve( $body ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the cross-plugin constant page caches look for; prefixing it would mean no cache ever sees it.
			define( 'DONOTCACHEPAGE', true );
		}

		status_header( 200 );
		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'Cache-Control: private, no-store' );
		header( 'X-Citecue: ' . self::MARKER );

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML document generated by CiteCue, served verbatim.
		exit;
	}
}
