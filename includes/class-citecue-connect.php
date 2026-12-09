<?php
/**
 * One-click connect: the pairing handshake that replaces copy-pasting an API
 * key into WordPress and a shared secret back into CiteCue.
 *
 * The exchange is deliberately split in two, because only one half may travel
 * through the customer's browser:
 *
 *   1. `start()` mints a single-use state token and sends the admin to
 *      `{app}/connect/wordpress?site=…&state=…&return=…`. CiteCue already
 *      knows who they are, so it can show "connect example.com to project X"
 *      and, on confirm, bounce back to `return` with a one-time code.
 *   2. `claim()` spends that code server-to-server. The code is bearer-grade —
 *      whoever presents it receives an API key — so it is single-use, short
 *      lived, and CiteCue binds it to the site URL presented here. The ingest
 *      secret rides in this request body and never appears in a redirect.
 *
 * `claim()` and `verify_install()` return their result rather than emitting
 * anything, mirroring the decide()/serve() split in Citecue_Proxy: the
 * handlers in Citecue_Admin do the redirecting, these do the work the tests
 * can drive.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pairing handshake with the CiteCue app.
 */
class Citecue_Connect {

	/**
	 * Transient holding the in-flight handshake's state token.
	 */
	const STATE_TRANSIENT = 'citecue_connect_state';

	/**
	 * How long an unfinished handshake stays claimable.
	 */
	const STATE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Option caching the last loopback verification result.
	 */
	const VERIFY_OPTION = 'citecue_install_verified';

	/**
	 * A crawler UA the plugin's own registry matches, used to make the
	 * loopback request look like the traffic being verified.
	 */
	const VERIFY_USER_AGENT = 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)';

	/**
	 * The exact X-Citecue value Citecue_Llms_Txt::serve() emits. Nothing else
	 * counts: when llms.txt falls through — switched off here, or 404 from
	 * CiteCue — the crawler proxy is next on `template_redirect` and may
	 * answer the same URL with `X-Citecue: served`. Accepting any marker
	 * would read that as proof llms.txt works.
	 */
	const VERIFY_MARKER = 'llms-txt';

	/**
	 * Single cron event that re-sends the declared capabilities.
	 */
	const REFRESH_HOOK = 'citecue_refresh_capabilities';

	/**
	 * Option holding the failed-attempt count (drives the backoff).
	 */
	const REFRESH_ATTEMPTS_OPTION = 'citecue_capabilities_refresh_attempts';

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
	 * Mints the handshake state and returns the CiteCue URL to send the admin
	 * to. The state is bound to the current user so a code redirected into a
	 * different admin's browser cannot be claimed.
	 *
	 * @param string $return_url Admin URL CiteCue should redirect back to.
	 * @return string
	 */
	public function start( $return_url ) {
		$state = bin2hex( random_bytes( 16 ) );

		set_transient(
			self::STATE_TRANSIENT,
			array(
				'state'   => $state,
				'user_id' => get_current_user_id(),
			),
			self::STATE_TTL
		);

		return add_query_arg(
			array(
				'site'   => rawurlencode( home_url( '/' ) ),
				'state'  => rawurlencode( $state ),
				'return' => rawurlencode( $return_url ),
				'v'      => rawurlencode( CITECUE_VERSION ),
			),
			$this->plugin->settings->api_base() . '/connect/wordpress'
		);
	}

	/**
	 * Checks the state token echoed back by CiteCue and consumes it.
	 *
	 * Consumed on failure too: a state that has been guessed at once is burnt,
	 * so a wrong guess cannot be retried against the same handshake.
	 *
	 * @param string $state State echoed back in the redirect.
	 * @return bool
	 */
	public function verify_state( $state ) {
		$stored = get_transient( self::STATE_TRANSIENT );
		delete_transient( self::STATE_TRANSIENT );

		if ( ! is_array( $stored ) || empty( $stored['state'] ) ) {
			return false;
		}
		if ( get_current_user_id() !== (int) $stored['user_id'] ) {
			return false;
		}

		return hash_equals( (string) $stored['state'], (string) $state );
	}

	/**
	 * Spends a one-time connect code: sends CiteCue everything it needs to
	 * push content back (site URL, REST base, ingest secret) and stores the
	 * credentials it returns.
	 *
	 * @param string $code One-time code from the redirect.
	 * @return array|WP_Error {publicKey, domain, ingest} on success.
	 */
	public function claim( $code ) {
		$settings = $this->plugin->settings;

		// The capability, not the ambition: CiteCue uses these to decide whether
		// `seoAudience: 'all'` is a promise this channel can keep, and a site
		// that has injection switched off keeps it no better than a plugin that
		// cannot inject at all. Reporting the live setting is what stops the
		// app badging a fix "Live" over a head nothing writes to.
		//
		// The set is built by Citecue_Settings::declared_capabilities(), which
		// the reconnect prompt reads too — see needs_seo_head_reconnect(). Every
		// name in it gates something CiteCue would otherwise not send, and
		// absence always reads as "cannot", so an old plugin is never handed
		// markup it would not place.
		$seo_head     = (bool) $settings->get( 'seo_head_enabled' );
		$capabilities = $settings->declared_capabilities();

		$result = $this->plugin->api->claim_connect_code(
			$code,
			array_merge(
				array(
					'site_url'       => home_url( '/' ),
					'rest_url'       => rest_url( 'citecue/v1/' ),
					'ingest_secret'  => $settings->ensure_ingest_secret(),
					'plugin_version' => CITECUE_VERSION,
				),
				$capabilities
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$update = array(
			'api_key'                   => $result['apiKey'],
			'public_key'                => $result['publicKey'],
			'project_domain'            => $result['domain'],
			// Only after the exchange succeeded: a failed claim wrote nothing
			// on CiteCue's side, so recording it here would silence the
			// reconnect prompt for a capability the app never learned about.
			'seo_head_reported'         => $seo_head,
			// Same rule, for the set as a whole. Recorded from the map that was
			// actually sent, so the two can never drift apart here.
			'capabilities_reported'     => $settings->active_delivery_capabilities(),
			// The claim carried the full map, so a self-refresh has nothing
			// left to send until the version or the map changes. Unless
			// CiteCue asks for it again: left unsent, the next load schedules
			// the refresh.
			'capabilities_sent_version' => empty( $result['refreshCapabilities'] ) ? CITECUE_VERSION : '',
			'capabilities_sent_hash'    => self::capabilities_hash( $capabilities ),
		);

		// CiteCue's connect screen is where the customer is told that content
		// can be pushed into their site, so it is the only place that may turn
		// ingest on. Silence still never grants write access — an absent flag
		// cannot make this true.
		//
		// But absence HERE also revokes, which it does nowhere else. This is
		// the plugin's own claim: it sent an ingest secret and asked, and the
		// wire contract omits the flag entirely rather than sending false, so
		// on this one response absence is a definite "the customer did not tick
		// the box" rather than "not mentioned". Leaving the switch as it was
		// would keep a site reading "Accepted" after a reconnect that withdrew
		// consent and cleared the secret CiteCue signs with.
		$had_ingest               = (bool) $settings->get( 'ingest_enabled' );
		$has_ingest               = ! empty( $result['ingest'] );
		$update['ingest_enabled'] = $has_ingest;

		// Written here rather than left to sanitize(), which only runs where
		// register_setting() has — not on every path that reaches this.
		if ( $has_ingest ) {
			$update['content_push_revoked_at'] = 0;
		} elseif ( $had_ingest ) {
			// Only on a real withdrawal. A first connection that never had
			// pushes on has nothing to explain, and stamping one would put a
			// message about a change on a screen where nothing changed.
			$update['content_push_revoked_at'] = time();
		}

		$settings->update( $update );

		// A fresh key retires any earlier rejection and the back-off it opened.
		delete_option( 'citecue_auth_failed' );
		delete_transient( 'citecue_circuit' );
		update_option( 'citecue_last_config_at', time(), false );

		return $result;
	}

	/**
	 * Stable hash of a declared capability map (key order cannot change it).
	 *
	 * @param array $capabilities Declared map.
	 * @return string
	 */
	public static function capabilities_hash( array $capabilities ) {
		ksort( $capabilities );
		return md5( (string) wp_json_encode( $capabilities ) );
	}

	/**
	 * Schedules ONE single cron event to re-send the capabilities when the
	 * plugin version or the declared map differs from what was last sent.
	 * Never does the HTTP call itself: this runs on every load, front end
	 * included. Only for a connected site.
	 *
	 * @return void
	 */
	public function maybe_schedule_capability_refresh() {
		$settings = $this->plugin->settings;
		if ( ! $settings->is_connected() || '' === (string) $settings->get( 'api_key' ) ) {
			return;
		}
		if ( wp_next_scheduled( self::REFRESH_HOOK ) ) {
			return;
		}
		if ( $this->capabilities_current() ) {
			return;
		}
		wp_schedule_single_event( time(), self::REFRESH_HOOK );
	}

	/**
	 * Whether CiteCue already has this version and map.
	 *
	 * @return bool
	 */
	private function capabilities_current() {
		$settings = $this->plugin->settings;
		return (string) $settings->get( 'capabilities_sent_version' ) === CITECUE_VERSION
			&& (string) $settings->get( 'capabilities_sent_hash' ) === self::capabilities_hash( $settings->declared_capabilities() );
	}

	/**
	 * Cron handler: POSTs the declared map. 2xx stores version + hash and
	 * resets the attempt count; anything else reschedules with a 1h, 6h,
	 * then 24h backoff.
	 *
	 * @return void
	 */
	public function refresh_capabilities() {
		$settings = $this->plugin->settings;
		if ( ! $settings->is_connected() || '' === (string) $settings->get( 'api_key' ) ) {
			return;
		}
		if ( $this->capabilities_current() ) {
			delete_option( self::REFRESH_ATTEMPTS_OPTION );
			return;
		}

		$capabilities = $settings->declared_capabilities();
		$result       = $this->plugin->api->post_capabilities( $capabilities );

		if ( ! is_wp_error( $result ) && $result['status'] >= 200 && $result['status'] < 300 ) {
			$settings->update(
				array(
					'capabilities_sent_version' => CITECUE_VERSION,
					'capabilities_sent_hash'    => self::capabilities_hash( $capabilities ),
				)
			);
			delete_option( self::REFRESH_ATTEMPTS_OPTION );
			return;
		}

		$attempts = (int) get_option( self::REFRESH_ATTEMPTS_OPTION, 0 ) + 1;
		update_option( self::REFRESH_ATTEMPTS_OPTION, $attempts, false );
		$delays = array( HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS );
		$delay  = $delays[ min( $attempts, count( $delays ) ) - 1 ];
		wp_schedule_single_event( time() + $delay, self::REFRESH_HOOK );
	}

	/**
	 * Undoes a connection locally: forgets the credentials so the settings
	 * screen returns to its "not connected" state.
	 *
	 * The ingest secret is deliberately kept — regenerating it is a separate,
	 * explicit action, and keeping it means reconnecting the same site does
	 * not invalidate a secret CiteCue may still hold.
	 *
	 * @return void
	 */
	public function disconnect() {
		$this->plugin->settings->update(
			array(
				// Both spellings on purpose. An empty api_key means "keep the
				// stored one" to sanitize(), so erasing it needs the explicit
				// flag — but sanitize() only runs once register_setting() has,
				// and the empty value is what a write that bypasses the filter
				// has to see. Either path must end up with no key.
				'api_key'                   => '',
				'api_key_clear'             => 1,
				'public_key'                => '',
				'project_domain'            => '',
				'ingest_enabled'            => false,
				// Back to "never reported": the next connection mints a new key
				// with its own capabilities, and what the old one recorded says
				// nothing about it.
				'seo_head_reported'         => null,
				'capabilities_reported'     => null,
				'capabilities_sent_version' => '',
				'capabilities_sent_hash'    => '',
				// No connection, nothing to explain about its push channel.
				'content_push_revoked_at'   => 0,
			)
		);

		delete_option( 'citecue_projects_cache' );
		delete_option( 'citecue_auth_failed' );
		delete_option( self::VERIFY_OPTION );
		$this->plugin->cache->flush();
		// A reconnect may pair a different project, so reports meant for this
		// one must not follow it there.
		$this->plugin->reporter->clear_pending();
	}

	/**
	 * Fetches the delivery config and reconciles content-push consent from it.
	 *
	 * Runs on the daily sync. Consent can be withdrawn at CiteCue — by
	 * reconnecting with the box unticked, which clears the stored signing
	 * secret — and nothing tells this site when it happens, so without a
	 * periodic read the switch here would keep reading "Accepted" over a
	 * channel that can no longer deliver anything.
	 *
	 * Costs a request only on a site that actually has pushes switched on. A
	 * site with the default (off) has nothing to reconcile and spends nothing,
	 * which is most of them.
	 *
	 * @return bool Whether the switch was turned off.
	 */
	public function refresh_content_push() {
		if ( ! $this->plugin->settings->get( 'ingest_enabled' ) ) {
			return false;
		}

		$projects = $this->plugin->api->get_config();
		if ( is_wp_error( $projects ) ) {
			return false;
		}

		return $this->reconcile_content_push( $projects );
	}

	/**
	 * Turns the local "accept pushed content" switch off when CiteCue no longer
	 * holds a secret it could sign a push with.
	 *
	 * **Revoke only.** A `contentPush` of true never turns the switch ON, and
	 * the tempting argument for letting it is worth answering here, because
	 * CiteCue only gained a real consent gate at the same time as this field:
	 * since a secret is now stored only where the customer ticked the box,
	 * `true` really does imply they consented once. It is still not a grant. It
	 * reports that CiteCue holds a signable secret at this instant — a fact
	 * about CiteCue's storage — whereas this switch is the administrator's
	 * standing decision about their own site, and they may have closed it here
	 * on purpose afterwards. Re-opening it from a remote read would hand write
	 * access back to a site whose owner had refused it. A remote grant belongs
	 * on the connect screen, where the customer is actually told what they are
	 * agreeing to. This only ever closes.
	 *
	 * **Absent is not false.** The key is read with array_key_exists() rather
	 * than a truthiness test. This guard will look redundant against the
	 * current API, and it is not: `contentPush` is a required boolean on every
	 * project entry, so any CiteCue that has the field always sends it, and a
	 * reader checking the schema will conclude the branch is dead. What it
	 * defends is the deployment that does NOT have the field — a rollback, a
	 * staging origin on an older build, a self-hosted app behind on releases.
	 * Against one of those a truthiness test reads every project as an explicit
	 * withdrawal and switches content pushes off on every site at once, which
	 * is the only way this reconcile could do real damage. Only a `contentPush`
	 * that is present and false revokes; anything else leaves the switch alone.
	 *
	 * Anything ambiguous is also left alone — a transport failure (handled by
	 * the caller), a project list this site's own key is not in. Each is a
	 * reason to know nothing, and acting on nothing would revoke a working
	 * connection over a bad afternoon on the network.
	 *
	 * @param array $projects Project list as returned by GET /config.
	 * @return bool Whether the switch was turned off.
	 */
	public function reconcile_content_push( $projects ) {
		$settings = $this->plugin->settings;

		if ( ! $settings->get( 'ingest_enabled' ) || ! is_array( $projects ) ) {
			return false;
		}

		$public_key = (string) $settings->get( 'public_key' );
		if ( '' === $public_key ) {
			return false;
		}

		foreach ( $projects as $project ) {
			if ( ! is_array( $project ) || ! isset( $project['publicKey'] ) ) {
				continue;
			}
			if ( $public_key !== (string) $project['publicKey'] ) {
				continue;
			}
			if ( ! array_key_exists( 'contentPush', $project ) || ! empty( $project['contentPush'] ) ) {
				return false;
			}

			// Both in one write: the timestamp exists to explain the switch
			// beside it, and sanitize() clears it whenever pushes are on, so a
			// stale explanation can never outlive the state it explains.
			$settings->update(
				array(
					'ingest_enabled'          => false,
					'content_push_revoked_at' => time(),
				)
			);

			return true;
		}

		return false;
	}

	/**
	 * Runs the check the README used to ask customers to run by hand: request
	 * this site's own llms.txt as an AI crawler and look for the marker header
	 * the plugin sets.
	 *
	 * A failure here is nearly always a full-page cache or CDN answering ahead
	 * of PHP, which is exactly the misconfiguration worth surfacing in the
	 * admin rather than in a terminal.
	 *
	 * @return array {ok:bool, skipped:bool, status:int, marker:string, message:string, checked_at:int}
	 */
	public function verify_install() {
		$result               = $this->run_verification();
		$result['checked_at'] = time();
		update_option( self::VERIFY_OPTION, $result, false );

		return $result;
	}

	/**
	 * The check itself, without the bookkeeping.
	 *
	 * @return array {ok:bool, skipped:bool, status:int, marker:string, message:string}
	 */
	private function run_verification() {
		// The only thing this check can prove is that llms.txt is served, so
		// with llms.txt switched off it proves nothing. Say that rather than
		// reporting a failure the site did not have.
		if ( ! $this->plugin->settings->get( 'llms_txt_enabled' ) ) {
			return self::verdict(
				false,
				0,
				'',
				__( 'This check asks for the site’s llms.txt, which is switched off below. Turn on “Serve llms.txt” to run it.', 'citecue-ai-auto-fix' ),
				true
			);
		}

		$response = wp_remote_get(
			home_url( '/llms.txt' ),
			array(
				'timeout'     => 10,
				'redirection' => 2,
				'user-agent'  => self::VERIFY_USER_AGENT,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
				// Loopback requests hit whatever certificate the site presents
				// to itself, which on staging is routinely self-signed. Core's
				// own loopback checks (WP_Site_Health) make the same trade:
				// nothing secret is sent and nothing but a header is read.
				'sslverify'   => false,
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::verdict( false, 0, '', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$marker = (string) wp_remote_retrieve_header( $response, 'x-citecue' );

		if ( 200 === $status && self::VERIFY_MARKER === $marker ) {
			return self::verdict( true, $status, $marker, '' );
		}

		if ( 200 !== $status ) {
			/* translators: %d: HTTP status code. */
			return self::verdict( false, $status, $marker, sprintf( __( 'The site answered with HTTP %d.', 'citecue-ai-auto-fix' ), $status ) );
		}

		if ( '' === $marker ) {
			return self::verdict(
				false,
				$status,
				$marker,
				__( 'The response did not carry the “x-citecue” header. A full-page cache or CDN in front of PHP is the usual cause — exclude AI-crawler user agents from it, or use CiteCue’s Cloudflare Worker instead.', 'citecue-ai-auto-fix' )
			);
		}

		return self::verdict(
			false,
			$status,
			$marker,
			sprintf(
				/* translators: 1: header value received, 2: header value expected. */
				__( 'Something other than the llms.txt handler answered — the response carried “x-citecue: %1$s” rather than “%2$s”. CiteCue most likely has no llms.txt for this project yet.', 'citecue-ai-auto-fix' ),
				$marker,
				self::VERIFY_MARKER
			)
		);
	}

	/**
	 * One verification result.
	 *
	 * @param bool   $ok      Whether the site answered as it should.
	 * @param int    $status  HTTP status, 0 when no response was obtained.
	 * @param string $marker  X-Citecue header value received.
	 * @param string $message Explanation, '' when ok.
	 * @param bool   $skipped Whether the check could not run at all.
	 * @return array
	 */
	private static function verdict( $ok, $status, $marker, $message, $skipped = false ) {
		return array(
			'ok'      => $ok,
			'skipped' => $skipped,
			'status'  => $status,
			'marker'  => $marker,
			'message' => $message,
		);
	}

	/**
	 * The last verification result, or null if the check has never run.
	 *
	 * @return array|null
	 */
	public function last_verification() {
		$stored = get_option( self::VERIFY_OPTION );
		return is_array( $stored ) ? $stored : null;
	}
}
