<?php
/**
 * Status reporter: tells CiteCue when a CiteCue post changes in WordPress.
 *
 * Publishing, unpublishing, trashing, restoring or permanently deleting a post
 * CiteCue pushed — or changing its address, or editing its text while it is
 * live — is reported to `POST /api/delivery/v2/content-status`. The report is
 * never sent in the editor's request:
 *
 *   - A hook MARKS the post as pending (per-post meta, so concurrent requests
 *     can't overwrite each other and nothing needs a lock) and nudges WP-Cron.
 *   - A permanent delete builds its whole report at hook time, because the post
 *     and its meta are gone afterwards, and stores it in its own option.
 *   - The `citecue_report_drain` cron event sends up to 20 entries per run, one
 *     request at a time, each pending post built from the post as it is at
 *     send time.
 *
 * Every mark bumps a per-post generation. A run captures the generation with
 * the entry and only clears or backs off the entry if it is unchanged, so a
 * change made while a report was in flight is never wiped.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pending-report queue and WP-Cron drain.
 */
class Citecue_Status_Reporter {

	const DRAIN_HOOK = 'citecue_report_drain';

	const META_PENDING            = '_citecue_report_pending';
	const META_GENERATION         = '_citecue_report_gen';
	const META_ATTEMPTS           = '_citecue_report_attempts';
	const META_NOT_BEFORE         = '_citecue_report_not_before';
	const META_CAUGHT_UP          = '_citecue_report_caught_up';
	const META_SEQ                = '_citecue_report_seq';
	const META_REPORTED_EDITED    = '_citecue_reported_edited';
	const META_REPORTED_PERMALINK = '_citecue_reported_permalink';

	const DELETED_OPTION_PREFIX = 'citecue_deleted_report_';
	const GIVEN_UP_OPTION       = 'citecue_report_given_up';
	const SITE_NOT_BEFORE       = 'citecue_report_not_before';
	const GIVEN_UP_TTL          = 30 * DAY_IN_SECONDS;

	const MAX_PER_RUN    = 20;
	const RUN_BUDGET     = 30;
	const MIN_RESCHEDULE = 60;
	const RETRY_CAP      = HOUR_IN_SECONDS;
	const OPTION_WINDOW  = 100;
	const CAS_TRIES      = 5;

	/**
	 * The results CiteCue's content-status endpoint answers with.
	 *
	 * @var string[]
	 */
	const KNOWN_RESULTS = array( 'none', 'mirrored', 'unpublished', 'published', 'ignored' );

	/**
	 * Seconds to wait after the first, second, third and fourth failure. A fifth
	 * failure gives the report up.
	 *
	 * @var int[]
	 */
	const RETRY_DELAYS = array( 60, 300, 900, 1800 );

	/**
	 * Plugin container.
	 *
	 * @var Citecue_Plugin
	 */
	private $plugin;

	/**
	 * Request-scoped suspension depth: above zero, the hooks do nothing.
	 *
	 * @var int
	 */
	private $suspended = 0;

	/**
	 * Injectable clock (tests), returning unix seconds.
	 *
	 * @var callable|null
	 */
	private $clock = null;

	/**
	 * Injectable cron spawner (tests).
	 *
	 * @var callable|null
	 */
	private $spawner = null;

	/**
	 * Constructor.
	 *
	 * @param Citecue_Plugin $plugin Plugin container.
	 */
	public function __construct( Citecue_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks the triggers and the drain.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_before_delete_post' ), 10, 2 );
		add_action( 'post_updated', array( $this, 'on_post_updated' ), 10, 2 );
		add_action( 'wp_after_insert_post', array( $this, 'on_after_insert_post' ), 10, 3 );
		add_action( self::DRAIN_HOOK, array( $this, 'drain' ) );
		add_action( 'update_option_' . Citecue_Settings::OPTION, array( $this, 'on_settings_updated' ), 10, 2 );
	}

	/**
	 * Settings saved: when content pushes just went from off to on, marks that
	 * waited out the pause get their drain back.
	 *
	 * @param mixed $old_value Old settings.
	 * @param mixed $value     New settings.
	 * @return void
	 */
	public function on_settings_updated( $old_value, $value ) {
		$was = is_array( $old_value ) && ! empty( $old_value['ingest_enabled'] );
		$now = is_array( $value ) && ! empty( $value['ingest_enabled'] );
		// Not ensure_drain_scheduled(): a drain that ran during the pause left
		// its retry a day out, and that event must be pulled forward.
		if ( $now && ! $was && $this->has_pending() ) {
			$this->schedule_drain_now();
		}
	}

	/**
	 * Allocates a durable move sequence, even without a reporting source.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public function move_seq( $post_id ) {
		return $this->increment_meta( $post_id, self::META_SEQ );
	}

	/**
	 * Whether anything waits to be reported: a pending mark or a stored delete
	 * report.
	 *
	 * @return bool
	 */
	private function has_pending() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an existence check over the queue.
		$mark = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", self::META_PENDING ) );
		if ( null !== $mark ) {
			return true;
		}
		$option = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( self::DELETED_OPTION_PREFIX ) . '%' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $option;
	}

	/**
	 * Idempotent: schedules the drain when it has no event and something is
	 * waiting. Called from activation, the daily sync and the settings save, so
	 * a drain that died mid-run, a cron cleaner, or a deactivate/reactivate
	 * can't leave marks stranded until some other post changes.
	 *
	 * @return void
	 */
	public function ensure_drain_scheduled() {
		if ( false !== wp_next_scheduled( self::DRAIN_HOOK ) || ! $this->has_pending() ) {
			return;
		}
		wp_schedule_single_event( $this->now(), self::DRAIN_HOOK );
	}

	/**
	 * Replaces the clock. Pass null to go back to time().
	 *
	 * @param callable|null $clock Returns unix seconds.
	 * @return void
	 */
	public function set_clock( $clock ) {
		$this->clock = $clock;
	}

	/**
	 * Replaces the cron spawner. Pass null to go back to spawn_cron().
	 *
	 * @param callable|null $spawner Called after a mark.
	 * @return void
	 */
	public function set_spawner( $spawner ) {
		$this->spawner = $spawner;
	}

	/**
	 * The current time.
	 *
	 * @return int
	 */
	private function now() {
		return $this->clock ? (int) call_user_func( $this->clock ) : time();
	}

	/**
	 * Stops the hooks from marking anything until resume(). Used around the
	 * plugin's own insert/update of a pushed post.
	 *
	 * @return void
	 */
	public function suspend() {
		++$this->suspended;
	}

	/**
	 * Undoes one suspend().
	 *
	 * @return void
	 */
	public function resume() {
		$this->suspended = max( 0, $this->suspended - 1 );
	}

	/**
	 * Whether reports are marked and sent at all: the site holds an API key,
	 * accepts content pushes (so it can hold CiteCue posts), and reports an
	 * https address. A plain-http address would only earn a 400 from CiteCue,
	 * and the plugin already refuses pushes there.
	 *
	 * @return bool
	 */
	public function is_reporting_enabled() {
		$settings = $this->plugin->settings;
		if ( '' === (string) $settings->get( 'api_key' ) || ! $settings->get( 'ingest_enabled' ) ) {
			return false;
		}
		return 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
	}

	/**
	 * Whether the post is one this reporter tracks: a post or page carrying both
	 * CiteCue metas.
	 *
	 * @param WP_Post|int|null $post Post.
	 * @return bool
	 */
	public function is_tracked_post( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return false;
		}
		return '' !== (string) get_post_meta( $post->ID, '_citecue_external_id', true )
			&& '' !== (string) get_post_meta( $post->ID, '_citecue_source', true );
	}

	/**
	 * Whether a hook should act on this post right now.
	 *
	 * @param WP_Post|int|null $post Post.
	 * @return bool
	 */
	private function should_track( $post ) {
		return 0 === $this->suspended && $this->is_reporting_enabled() && $this->is_tracked_post( $post );
	}

	/**
	 * Page text protected independently of status, parent and slug changes.
	 *
	 * @param WP_Post $post Stored Page.
	 * @return string
	 */
	public static function page_text_hash( $post ) {
		return hash( 'sha256', wp_json_encode( array( $post->post_title, $post->post_excerpt, $post->post_content ) ) );
	}

	/**
	 * Whether the post's text differs from what the last push stored: the same
	 * hash test the content endpoint uses to refuse a push over an edit.
	 *
	 * @param WP_Post|null $post Post.
	 * @return bool
	 */
	public static function content_edited( $post ) {
		if ( ! $post ) {
			return false;
		}
		// Older pushes stored only the body hash. Never derive a missing
		// baseline from an observation or a move of a possibly edited Page.
		if ( 'page' === $post->post_type && metadata_exists( 'post', $post->ID, '_citecue_page_text_hash' )
			&& self::page_text_hash( $post ) !== get_post_meta( $post->ID, '_citecue_page_text_hash', true ) ) {
			return true;
		}
		$last_hash = (string) get_post_meta( $post->ID, '_citecue_content_hash', true );
		if ( '' === $last_hash ) {
			return false;
		}
		return md5( $post->post_content ) !== $last_hash;
	}

	/**
	 * `transition_post_status`: any real status change.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public function on_transition_post_status( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || in_array( $new_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		if ( $this->should_track( $post ) ) {
			$this->mark( $post->ID );
		}
	}

	/**
	 * `post_updated`: the text and the slug are stored by now, even when a
	 * later step of a REST save fails and `wp_after_insert_post` never fires.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post after the update.
	 * @return void
	 */
	public function on_post_updated( $post_id, $post ) {
		$this->check_live_post( $post_id, $post );
	}

	/**
	 * `wp_after_insert_post`: looks again once the REST controller (the block
	 * editor) has saved the categories, which it does only after
	 * `post_updated`; with `%category%` in the permalinks a new category alone
	 * is a new address.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post after the save.
	 * @param bool    $update  Whether this was an update.
	 * @return void
	 */
	public function on_after_insert_post( $post_id, $post, $update = true ) {
		if ( $update ) {
			$this->check_live_post( $post_id, $post );
		}
	}

	/**
	 * Marks a live post whose text or address changed since the last values
	 * reported, so an edit or a new address is reported once, not on every
	 * save.
	 *
	 * Every save bumps the generation first, so a report in flight when the
	 * post changed is never taken as the last word, even when the change
	 * undoes it and so matches the values last acknowledged. A post's earlier
	 * address can't be rebuilt to compare against (it is built from the terms
	 * as they are now), so this is the only safe test. Bumping before reading
	 * what was reported closes the race with a reply being recorded.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post after the save.
	 * @return void
	 */
	private function check_live_post( $post_id, $post ) {
		if ( ! $post || ! is_post_status_viewable( $post->post_status ) || ! $this->should_track( $post ) ) {
			return;
		}

		$this->bump_generation( $post_id );
		wp_cache_delete( $post_id, 'post_meta' );

		$edited             = self::content_edited( $post );
		$reported_edited    = '1' === (string) get_post_meta( $post_id, self::META_REPORTED_EDITED, true );
		$permalink          = (string) get_permalink( $post );
		$reported_permalink = (string) get_post_meta( $post_id, self::META_REPORTED_PERMALINK, true );

		if ( $edited !== $reported_edited || $permalink !== $reported_permalink ) {
			$this->mark( $post_id );
		}
	}

	/**
	 * `before_delete_post`: the post and its meta still exist, so the whole
	 * report is built now and kept in an option of its own.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post (WordPress 5.5+).
	 * @return void
	 */
	public function on_before_delete_post( $post_id, $post = null ) {
		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( ! $post || ! $this->should_track( $post ) ) {
			return;
		}

		$report = $this->build( $post, 'deleted', true );
		if ( ! is_array( $report ) ) {
			return;
		}

		$entry = array(
			'report'     => $report,
			'pending'    => $this->now(),
			'attempts'   => 0,
			'not_before' => 0,
			'caught_up'  => false,
		);
		$name  = self::DELETED_OPTION_PREFIX . (int) $post->ID;
		if ( ! add_option( $name, $entry, '', 'no' ) ) {
			update_option( $name, $entry, false );
		}

		$this->schedule_drain_now();
	}

	/**
	 * Marks a post as having something to report.
	 *
	 * Keeps an existing mark's time so the post holds its place in the queue,
	 * bumps the generation, and clears the attempt count, the not-before time
	 * the catch-up flag and any site-wide hold, so a new change goes out at the
	 * next run even if an older one was backing off.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $schedule Whether to schedule after marking.
	 * @return void
	 */
	public function mark( $post_id, $schedule = true ) {
		$post_id = (int) $post_id;

		// The generation first: a drain finishing between the two steps then
		// either sees the new generation and marks again, or has already
		// cleared the mark this one sets.
		$this->bump_generation( $post_id );
		if ( '' === (string) get_post_meta( $post_id, self::META_PENDING, true ) ) {
			update_post_meta( $post_id, self::META_PENDING, $this->now() );
		}
		delete_post_meta( $post_id, self::META_ATTEMPTS );
		delete_post_meta( $post_id, self::META_NOT_BEFORE );
		delete_post_meta( $post_id, self::META_CAUGHT_UP );
		// A fresh change is worth one try even during an outage hold.
		delete_option( self::SITE_NOT_BEFORE );

		if ( $schedule ) {
			$this->schedule_drain_now();
		}
	}

	/**
	 * Makes sure the drain runs now: schedules it if it is not scheduled, pulls
	 * a later one forward (WordPress ignores a second single event for the same
	 * hook within ten minutes of an existing one), and nudges WP-Cron.
	 *
	 * @return void
	 */
	public function schedule_drain_now() {
		$now  = $this->now();
		$next = wp_next_scheduled( self::DRAIN_HOOK );

		if ( false === $next ) {
			wp_schedule_single_event( $now, self::DRAIN_HOOK );
		} elseif ( $next > $now ) {
			wp_unschedule_event( $next, self::DRAIN_HOOK );
			wp_schedule_single_event( $now, self::DRAIN_HOOK );
		}

		if ( $this->spawner ) {
			call_user_func( $this->spawner );
		} elseif ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Adds one to a numeric post meta and returns the new value, or 0 when it
	 * could not be done.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return int The new value (always at least 1), or 0 after repeated races.
	 */
	private function increment_meta( $post_id, $key ) {
		return $this->cas_meta(
			$post_id,
			$key,
			static function ( $current ) {
				return $current + 1;
			}
		);
	}

	/**
	 * Raises a numeric post meta to at least a value, never lowering it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param int    $value   Minimum value.
	 * @return int The value now stored, or 0 after repeated races.
	 */
	private function raise_meta( $post_id, $key, $value ) {
		return $this->cas_meta(
			$post_id,
			$key,
			static function ( $current ) use ( $value ) {
				return $current < $value ? $value : null;
			}
		);
	}

	/**
	 * A compare-and-swap on a numeric post meta, in plain SQL: read the value,
	 * then UPDATE that one row (by meta_id, so a duplicate row can't make two
	 * matches) only where it still holds what was read, and accept the
	 * result only when exactly one row changed. Two concurrent requests can
	 * never both win the same number, and nothing depends on MySQL-only
	 * functions or on one connection serving both statements (SQLite,
	 * read/write-splitting drop-ins).
	 *
	 * @param int      $post_id Post ID.
	 * @param string   $key     Meta key.
	 * @param callable $compute Takes the current value, returns the new one, or
	 *                          null to leave it as it is.
	 * @return int The value now stored, or 0 after repeated races.
	 */
	private function cas_meta( $post_id, $key, $compute ) {
		global $wpdb;

		// Creates the row when missing; a no-op when it exists.
		add_post_meta( $post_id, $key, 0, true );

		for ( $try = 0; $try < self::CAS_TRIES; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must bypass the meta cache to see a concurrent write.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $post_id, $key ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				add_post_meta( $post_id, $key, 0, true );
				continue;
			}
			$current = (string) $row['meta_value'];
			$next    = call_user_func( $compute, (int) $current );
			if ( null === $next ) {
				wp_cache_delete( $post_id, 'post_meta' );
				return (int) $current;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic compare-and-swap has no WordPress API.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND meta_value = %s", (string) $next, (int) $row['meta_id'], $current ) );
			if ( 1 === (int) $wpdb->rows_affected ) {
				wp_cache_delete( $post_id, 'post_meta' );
				return (int) $next;
			}
		}

		wp_cache_delete( $post_id, 'post_meta' );
		return 0;
	}

	/**
	 * Moves a post's generation to a value it has not had. Only has to change,
	 * so when the compare-and-swap keeps losing it falls back to a plain write.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function bump_generation( $post_id ) {
		if ( 0 !== $this->increment_meta( $post_id, self::META_GENERATION ) ) {
			return;
		}
		wp_cache_delete( $post_id, 'post_meta' );
		update_post_meta( $post_id, self::META_GENERATION, (int) get_post_meta( $post_id, self::META_GENERATION, true ) + wp_rand( 1000, 9999 ) );
	}

	/**
	 * The post's current report counter (0 for a post pushed before 1.5.0).
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public function current_seq( $post_id ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
		return (int) get_post_meta( $post_id, self::META_SEQ, true );
	}

	/**
	 * Normalizes a WordPress status to what CiteCue accepts: publish for any
	 * publicly viewable status, trash, deleted, and draft for everything else
	 * (draft, pending, private, scheduled and custom statuses).
	 *
	 * @param string $status WordPress post status.
	 * @return string
	 */
	public static function normalize_status( $status ) {
		if ( 'trash' === $status ) {
			return 'trash';
		}
		return is_post_status_viewable( $status ) ? 'publish' : 'draft';
	}

	/**
	 * Builds a report for a post as it is now, taking the next sequence number.
	 *
	 * The number comes first and the post is read after it, from the database.
	 * A push returns the counter as CiteCue's baseline, so a push that lands
	 * before the read is in the report, and one that lands after it has a
	 * baseline the report doesn't beat. The other way round, an old copy could
	 * go out with a number above the push's.
	 *
	 * @param WP_Post|int $post            Post.
	 * @param string|null $status_override Force a status ('deleted' for a delete report).
	 * @param bool        $allow_fallback  When no sequence can be allocated, use the counter plus one
	 *                                     instead of failing (a delete report has no second chance).
	 * @return array|null|false The request body; null when the post can't be
	 *                          reported; false when no sequence number could be
	 *                          allocated (try again later).
	 */
	public function build( $post, $status_override = null, $allow_fallback = false ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return null;
		}

		$external_id = (string) get_post_meta( $post->ID, '_citecue_external_id', true );
		$source      = (string) get_post_meta( $post->ID, '_citecue_source', true );
		if ( '' === $external_id || '' === $source ) {
			return null;
		}

		$seq = $this->increment_meta( $post->ID, self::META_SEQ );
		if ( 0 === $seq ) {
			if ( ! $allow_fallback ) {
				return false;
			}
			$seq = $this->current_seq( $post->ID ) + 1;
		}

		if ( null === $status_override ) {
			$post = $this->read_again( $post );
			if ( ! $post ) {
				return null;
			}
		}

		$status = null !== $status_override ? $status_override : self::normalize_status( $post->post_status );

		$report = array(
			'external_id' => $external_id,
			'source'      => $source,
			'site_url'    => home_url( '/' ),
			'post_id'     => (int) $post->ID,
			'status'      => $status,
		);
		if ( 'publish' === $status ) {
			$report['permalink'] = (string) get_permalink( $post );
		} elseif ( 'deleted' !== $status && 'page' === $post->post_type && ( $post->post_parent > 0 || get_post_meta( $post->ID, '_citecue_move_receipt', true ) ) ) {
			// A draft page in a folder: the pretty address it will have.
			$report['permalink'] = Citecue_Page_Folders::reported_permalink( $post );
		}
		if ( 'deleted' !== $status ) {
			$report['edited'] = self::content_edited( $post );
		}
		$managed = get_post_meta( $post->ID, '_citecue_managed', true );
		if ( is_array( $managed ) ) {
			$report['operation_id']     = $managed['operation_id'];
			$report['command_id']       = $managed['command_id'];
			$report['managed_revision'] = $managed['managed_revision'];
			$report['ownership_valid']  = Citecue_Managed_Content::owns( $post, $managed );
		}
		$report['seq']         = $seq;
		$report['observed_at'] = $this->now();

		return $report;
	}

	/**
	 * Reads a post from the database again, with the meta and terms its report
	 * is built from. A run loads its posts up front, so by the time one is sent
	 * the cached copy can be half a minute old.
	 *
	 * Not clean_post_cache(): page caches purge on the hook it fires, and
	 * nothing has changed here.
	 *
	 * @param WP_Post $post Post.
	 * @return WP_Post|null Null when it is gone.
	 */
	private function read_again( $post ) {
		wp_cache_delete( $post->ID, 'posts' );
		wp_cache_delete( $post->ID, 'post_meta' );
		clean_object_term_cache( $post->ID, $post->post_type );
		// Older WordPress leaves cached term queries alone there.
		wp_cache_delete( 'last_changed', 'terms' );
		return get_post( $post->ID );
	}

	/**
	 * After a successful CiteCue push: the push replaced the text and the
	 * status, so nothing is pending any more and what was last reported is the
	 * pushed state.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function after_push( $post_id ) {
		$post_id = (int) $post_id;

		delete_post_meta( $post_id, self::META_PENDING );
		delete_post_meta( $post_id, self::META_ATTEMPTS );
		delete_post_meta( $post_id, self::META_NOT_BEFORE );
		delete_post_meta( $post_id, self::META_CAUGHT_UP );
		// A report in flight must not back off an entry that no longer exists.
		$this->bump_generation( $post_id );

		update_post_meta( $post_id, self::META_REPORTED_EDITED, '0' );
		update_post_meta( $post_id, self::META_REPORTED_PERMALINK, (string) get_permalink( $post_id ) );
	}

	/**
	 * Forgets every pending mark and stored delete report (a disconnect: a
	 * reconnect may pair a different project) and the cron event and the
	 * given-up record with them.
	 *
	 * @return void
	 */
	public function clear_pending() {
		global $wpdb;

		$keys = array( self::META_PENDING, self::META_ATTEMPTS, self::META_NOT_BEFORE, self::META_CAUGHT_UP );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finding the posts that hold a mark.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_PENDING ) );
		foreach ( (array) $ids as $id ) {
			foreach ( $keys as $key ) {
				delete_post_meta( (int) $id, $key );
			}
		}

		foreach ( $this->delete_option_rows( 0 ) as $row ) {
			delete_option( $row['name'] );
		}

		delete_option( self::GIVEN_UP_OPTION );
		delete_option( self::SITE_NOT_BEFORE );
		wp_clear_scheduled_hook( self::DRAIN_HOOK );
	}

	/**
	 * The given-up record, empty once its last entry is 30 days old.
	 *
	 * @return array{count:int,last:int}
	 */
	public static function given_up() {
		$record = get_option( self::GIVEN_UP_OPTION, array() );
		$record = is_array( $record ) ? $record : array();
		$last   = isset( $record['last'] ) ? (int) $record['last'] : 0;

		// One old failure must not stay on the settings screen for good.
		if ( $last > 0 && time() - $last > self::GIVEN_UP_TTL ) {
			return array(
				'count' => 0,
				'last'  => 0,
			);
		}
		return array(
			'count' => isset( $record['count'] ) ? (int) $record['count'] : 0,
			'last'  => $last,
		);
	}

	/**
	 * Counts a report that ran out of retries.
	 *
	 * @return void
	 */
	private function record_given_up() {
		$record = self::given_up(); // Already empty when the old record has expired.
		update_option(
			self::GIVEN_UP_OPTION,
			array(
				'count' => $record['count'] + 1,
				'last'  => $this->now(),
			),
			false
		);
	}

	/**
	 * The cron callback: sends due entries, then schedules the next run.
	 *
	 * @return void
	 */
	public function drain() {
		if ( ! $this->is_reporting_enabled() ) {
			// Reporting is paused (disconnected, pushes off, http site). Keep
			// the marks, and look again in a day.
			if ( false === wp_next_scheduled( self::DRAIN_HOOK ) && $this->has_pending() ) {
				wp_schedule_single_event( $this->now() + DAY_IN_SECONDS, self::DRAIN_HOOK );
			}
			return;
		}

		$started = $this->now();

		foreach ( $this->due_entries( $started, self::MAX_PER_RUN ) as $entry ) {
			// Leave room for one more request to end inside the budget.
			if ( $this->now() - $started >= self::RUN_BUDGET - Citecue_Api_Client::STATUS_TIMEOUT ) {
				break;
			}
			if ( $this->send_entry( $entry ) ) {
				break;
			}
		}

		$this->reschedule();
	}

	/**
	 * Due entries, oldest first: pending posts of any status (a default query
	 * leaves trashed posts out) and stored delete reports.
	 *
	 * @param int $now   Current time.
	 * @param int $limit Maximum entries.
	 * @return array[]
	 */
	private function due_entries( $now, $limit ) {
		$entries = array();

		// A site-wide hold from an outage reply: nothing is due until it passes.
		$hold = (int) get_option( self::SITE_NOT_BEFORE, 0 );
		if ( $hold > $now ) {
			$this->purge_unprocessable();
			return array();
		}
		if ( $hold > 0 ) {
			delete_option( self::SITE_NOT_BEFORE );
		}

		$query = new WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => array_values( get_post_stati() ),
				'fields'                 => 'ids',
				'posts_per_page'         => $limit,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- a translation or visibility plugin's query filter would hide queued posts, and their reports would never go out.
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the queue is post meta by design.
					'relation'        => 'AND',
					'citecue_pending' => array(
						'key'     => self::META_PENDING,
						'compare' => 'EXISTS',
						'type'    => 'NUMERIC',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => self::META_NOT_BEFORE,
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => self::META_NOT_BEFORE,
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
				),
				'orderby'                => array(
					'citecue_pending' => 'ASC',
					'ID'              => 'ASC',
				),
			)
		);
		foreach ( $query->posts as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! $this->is_tracked_post( $post_id ) ) {
				$this->clear_post_entry( $post_id );
				continue;
			}
			$entries[] = array(
				'kind'      => 'post',
				'id'        => $post_id,
				'pending'   => (int) get_post_meta( $post_id, self::META_PENDING, true ),
				'gen'       => (int) get_post_meta( $post_id, self::META_GENERATION, true ),
				'attempts'  => (int) get_post_meta( $post_id, self::META_ATTEMPTS, true ),
				'caught_up' => '' !== (string) get_post_meta( $post_id, self::META_CAUGHT_UP, true ),
			);
		}

		foreach ( $this->delete_option_rows( self::OPTION_WINDOW ) as $row ) {
			$stored = $row['value'];
			if ( ! is_array( $stored ) || empty( $stored['report'] ) || ! is_array( $stored['report'] ) ) {
				delete_option( $row['name'] );
				continue;
			}
			if ( isset( $stored['not_before'] ) && (int) $stored['not_before'] > $now ) {
				continue;
			}
			$entries[] = array(
				'kind'      => 'delete',
				'id'        => $row['id'],
				'name'      => $row['name'],
				'pending'   => isset( $stored['pending'] ) ? (int) $stored['pending'] : 0,
				'attempts'  => isset( $stored['attempts'] ) ? (int) $stored['attempts'] : 0,
				'caught_up' => ! empty( $stored['caught_up'] ),
				'report'    => $stored['report'],
			);
		}

		usort(
			$entries,
			static function ( $a, $b ) {
				return array( $a['pending'], $a['id'] ) <=> array( $b['pending'], $b['id'] );
			}
		);

		return array_slice( $entries, 0, $limit );
	}

	/**
	 * Stored delete reports, oldest first.
	 *
	 * @param int $limit Maximum rows; 0 for all.
	 * @return array<int,array{name:string,id:int,value:mixed}>
	 */
	private function delete_option_rows( $limit ) {
		global $wpdb;

		$like = $wpdb->esc_like( self::DELETED_OPTION_PREFIX ) . '%';
		if ( $limit > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no API lists options by prefix.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $like, $limit ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no API lists options by prefix.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC", $like ), ARRAY_A );
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'name'  => (string) $row['option_name'],
				'id'    => (int) substr( (string) $row['option_name'], strlen( self::DELETED_OPTION_PREFIX ) ),
				'value' => maybe_unserialize( $row['option_value'] ),
			);
		}
		return $out;
	}

	/**
	 * Sends one entry and applies the outcome.
	 *
	 * @param array $entry Entry from due_entries().
	 * @return bool Whether the run should stop.
	 */
	private function send_entry( array $entry ) {
		if ( 'delete' === $entry['kind'] ) {
			$body = $entry['report'];
		} else {
			if ( ! $this->is_tracked_post( $entry['id'] ) ) {
				// Gone, or no longer a CiteCue post: nothing to report.
				$this->clear_post_entry( $entry['id'] );
				return false;
			}
			$body = $this->build( $entry['id'] );
			if ( false === $body ) {
				// No sequence number to send: back this entry off so it is not
				// first in line forever, and let the run go on.
				$this->back_off( $entry, 0 );
				return false;
			}
			if ( null === $body ) {
				$this->clear_post_entry( $entry['id'] );
				return false;
			}
		}

		$response = $this->plugin->api->post_content_status( $body );
		return $this->handle_response( $entry, $body, $response );
	}

	/**
	 * Applies a reply (or a transport failure) to an entry.
	 *
	 * @param array          $entry    Entry.
	 * @param array          $body     The report that was sent.
	 * @param array|WP_Error $response Client result.
	 * @return bool Whether the run should stop.
	 */
	private function handle_response( array $entry, array $body, $response ) {
		if ( is_wp_error( $response ) ) {
			$this->hold_site( $this->back_off( $entry, 0 ) );
			return true;
		}

		$status = (int) $response['status'];
		$data   = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();

		if ( $status >= 200 && $status < 300 ) {
			// Only CiteCue's own reply counts as applied: a 200 from a WAF or a
			// cache in front of it carries some page, not `{ok: true, result}`.
			$result = isset( $data['result'] ) && is_string( $data['result'] ) ? $data['result'] : '';
			if ( true !== ( isset( $data['ok'] ) ? $data['ok'] : null ) || ! in_array( $result, self::KNOWN_RESULTS, true ) ) {
				$this->hold_site( $this->back_off( $entry, 0 ) );
				return true;
			}

			if ( 'ignored' === $result ) {
				$reason = isset( $data['reason'] ) ? (string) $data['reason'] : '';
				if (
					'out_of_order' === $reason
					&& isset( $data['recorded_seq'] ) && is_numeric( $data['recorded_seq'] )
					&& ! $entry['caught_up']
					&& (int) $data['recorded_seq'] > $this->own_counter( $entry, $body )
				) {
					$this->catch_up( $entry, (int) $data['recorded_seq'] );
					return false;
				}
			} else {
				$this->remember_reported( $entry, $body );
			}

			$this->finish_entry( $entry );
			return false;
		}

		if ( 400 === $status || 404 === $status ) {
			$this->finish_entry( $entry );
			return false;
		}

		$busy       = 503 === $status && isset( $data['error'] ) && 'busy' === $data['error'];
		$not_before = $this->back_off( $entry, $this->parse_retry_after( isset( $response['retry_after'] ) ? (string) $response['retry_after'] : '' ) );

		if ( $busy ) {
			return false;
		}
		if ( in_array( $status, array( 401, 403, 408, 429 ), true ) || $status >= 500 ) {
			$this->hold_site( $not_before );
			return true;
		}
		return false;
	}

	/**
	 * Remembers that CiteCue is not taking reports until a time, so the next run
	 * does not walk into the same outage one entry at a time.
	 *
	 * @param int $not_before Unix time, or 0 to fall back to the first retry delay.
	 * @return void
	 */
	private function hold_site( $not_before ) {
		$not_before = $not_before > 0 ? $not_before : $this->now() + self::RETRY_DELAYS[0];
		if ( $not_before > (int) get_option( self::SITE_NOT_BEFORE, 0 ) ) {
			update_option( self::SITE_NOT_BEFORE, $not_before, false );
		}
	}

	/**
	 * The post's own counter, for deciding whether CiteCue's is ahead of it.
	 *
	 * @param array $entry Entry.
	 * @param array $body  Report sent.
	 * @return int
	 */
	private function own_counter( array $entry, array $body ) {
		return 'delete' === $entry['kind'] ? (int) $body['seq'] : $this->current_seq( $entry['id'] );
	}

	/**
	 * CiteCue's recorded sequence is ahead of this post's counter (a restore, a
	 * reinstall that dropped meta). Raises the counter and keeps the entry so
	 * the current state goes out again with a sequence CiteCue accepts. Once per
	 * entry.
	 *
	 * @param array $entry        Entry.
	 * @param int   $recorded_seq CiteCue's recorded sequence.
	 * @return void
	 */
	private function catch_up( array $entry, $recorded_seq ) {
		if ( 'delete' === $entry['kind'] ) {
			$stored = get_option( $entry['name'] );
			if ( is_array( $stored ) && isset( $stored['report'] ) ) {
				$stored['report']['seq'] = $recorded_seq + 1;
				$stored['caught_up']     = true;
				update_option( $entry['name'], $stored, false );
			}
			return;
		}

		// Never lowers: a concurrent request may have moved the counter past it.
		if ( 0 === $this->raise_meta( $entry['id'], self::META_SEQ, $recorded_seq ) ) {
			return;
		}
		if ( $this->entry_is_current( $entry ) ) {
			update_post_meta( $entry['id'], self::META_CAUGHT_UP, 1 );
		}
	}

	/**
	 * Stores what was reported, so check_live_post() can tell a new change from the
	 * one already sent.
	 *
	 * @param array $entry Entry.
	 * @param array $body  Report sent.
	 * @return void
	 */
	private function remember_reported( array $entry, array $body ) {
		if ( 'post' !== $entry['kind'] || 'deleted' === $body['status'] || ! $this->entry_is_current( $entry ) ) {
			return;
		}
		update_post_meta( $entry['id'], self::META_REPORTED_EDITED, ! empty( $body['edited'] ) ? '1' : '0' );
		if ( isset( $body['permalink'] ) ) {
			update_post_meta( $entry['id'], self::META_REPORTED_PERMALINK, (string) $body['permalink'] );
		}
	}

	/**
	 * Whether a post entry still carries the generation it was captured with.
	 * A delete report has no generation: nothing can change a deleted post.
	 *
	 * @param array $entry Entry.
	 * @return bool
	 */
	private function entry_is_current( array $entry ) {
		if ( 'delete' === $entry['kind'] ) {
			return true;
		}
		wp_cache_delete( $entry['id'], 'post_meta' );
		return (int) get_post_meta( $entry['id'], self::META_GENERATION, true ) === (int) $entry['gen'];
	}

	/**
	 * Clears a sent entry, unless the post changed while the report was in
	 * flight.
	 *
	 * @param array $entry Entry.
	 * @return bool Whether it was cleared.
	 */
	private function finish_entry( array $entry ) {
		if ( ! $this->entry_is_current( $entry ) ) {
			return false;
		}
		if ( 'delete' === $entry['kind'] ) {
			delete_option( $entry['name'] );
		} else {
			$this->clear_post_entry( $entry['id'] );
			// A change can land between the check and the delete above: look
			// again, and mark it once more if the generation moved.
			if ( ! $this->entry_is_current( $entry ) ) {
				$this->mark( $entry['id'] );
				return false;
			}
		}
		return true;
	}

	/**
	 * Removes a post's pending mark and its retry state.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function clear_post_entry( $post_id ) {
		delete_post_meta( $post_id, self::META_PENDING );
		delete_post_meta( $post_id, self::META_ATTEMPTS );
		delete_post_meta( $post_id, self::META_NOT_BEFORE );
		delete_post_meta( $post_id, self::META_CAUGHT_UP );
	}

	/**
	 * Adds an attempt and sets the not-before time, or gives the entry up after
	 * the fourth retry. A changed post keeps its fresh state either way.
	 *
	 * @param array $entry       Entry.
	 * @param int   $retry_after Seconds the server asked for, or 0.
	 * @return int The not-before time set, or 0 when none was.
	 */
	private function back_off( array $entry, $retry_after ) {
		if ( ! $this->entry_is_current( $entry ) ) {
			return 0;
		}

		$attempts = (int) $entry['attempts'] + 1;
		if ( $attempts > count( self::RETRY_DELAYS ) ) {
			if ( $this->finish_entry( $entry ) ) {
				$this->record_given_up();
			}
			return 0;
		}

		$delay      = self::RETRY_DELAYS[ $attempts - 1 ];
		$delay      = (int) round( $delay * ( 1 + wp_rand( 0, 30 ) / 100 ) );
		$not_before = $this->now() + min( max( $delay, (int) $retry_after ), self::RETRY_CAP );

		if ( 'delete' === $entry['kind'] ) {
			$stored = get_option( $entry['name'] );
			if ( is_array( $stored ) ) {
				$stored['attempts']   = $attempts;
				$stored['not_before'] = $not_before;
				update_option( $entry['name'], $stored, false );
			}
			return $not_before;
		}

		update_post_meta( $entry['id'], self::META_ATTEMPTS, $attempts );
		update_post_meta( $entry['id'], self::META_NOT_BEFORE, $not_before );
		return $not_before;
	}

	/**
	 * Seconds from a Retry-After header: a number of seconds or an HTTP date.
	 *
	 * @param string $header Header value.
	 * @return int
	 */
	private function parse_retry_after( $header ) {
		$header = trim( $header );
		if ( '' === $header ) {
			return 0;
		}
		if ( preg_match( '/^\d+$/', $header ) ) {
			return (int) $header;
		}
		$at = strtotime( $header );
		return false === $at ? 0 : max( 0, $at - $this->now() );
	}

	/**
	 * Removes what due_entries() can never process: marks on posts that are gone
	 * or no longer tracked, and delete options that hold no report. Without
	 * this a stuck entry would reschedule the drain every minute for ever.
	 *
	 * @return array{remaining:int,earliest:int|null} What is left that can be processed.
	 */
	private function purge_unprocessable() {
		global $wpdb;

		$remaining = 0;
		$earliest  = null;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one scan over the front of the queue.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT p.post_id AS post_id, nb.meta_value AS nb FROM {$wpdb->postmeta} p LEFT JOIN {$wpdb->postmeta} nb ON nb.post_id = p.post_id AND nb.meta_key = %s WHERE p.meta_key = %s ORDER BY CAST( COALESCE( nb.meta_value, '0' ) AS UNSIGNED ) ASC LIMIT %d", self::META_NOT_BEFORE, self::META_PENDING, self::OPTION_WINDOW ), ARRAY_A );
		$stati = get_post_stati();
		foreach ( (array) $rows as $row ) {
			$post_id = (int) $row['post_id'];
			if ( ! $this->is_tracked_post( $post_id ) ) {
				$this->clear_post_entry( $post_id );
				continue;
			}
			if ( ! in_array( get_post_status( $post_id ), $stati, true ) ) {
				continue; // The queue query can't see it either.
			}
			++$remaining;
			$not_before = (int) $row['nb'];
			$earliest   = null === $earliest ? $not_before : min( $earliest, $not_before );
		}

		foreach ( $this->delete_option_rows( self::OPTION_WINDOW ) as $option ) {
			if ( ! is_array( $option['value'] ) || empty( $option['value']['report'] ) || ! is_array( $option['value']['report'] ) ) {
				delete_option( $option['name'] );
				continue;
			}
			++$remaining;
			$not_before = isset( $option['value']['not_before'] ) ? (int) $option['value']['not_before'] : 0;
			$earliest   = null === $earliest ? $not_before : min( $earliest, $not_before );
		}

		return array(
			'remaining' => $remaining,
			'earliest'  => $earliest,
		);
	}

	/**
	 * Schedules the next run for the earliest not-before time among what can
	 * still be processed, held back by an outage's site-wide not-before, and no
	 * sooner than a minute from now.
	 *
	 * @return void
	 */
	private function reschedule() {
		$state = $this->purge_unprocessable();
		if ( 0 === $state['remaining'] || null === $state['earliest'] ) {
			return;
		}

		$at = max( $this->now() + self::MIN_RESCHEDULE, $state['earliest'], (int) get_option( self::SITE_NOT_BEFORE, 0 ) );

		wp_clear_scheduled_hook( self::DRAIN_HOOK );
		wp_schedule_single_event( $at, self::DRAIN_HOOK );
	}
}
