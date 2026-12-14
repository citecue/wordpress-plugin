<?php
/**
 * Folder index lifecycle: the publish-once sweep, the upgrade and parking on
 * deactivation.
 *
 * CiteCue publishes a folder page it created once, when it has something to
 * list, and never touches its status again: a page the customer drafted,
 * trashed, published or edited is theirs.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lifecycle of the folder index.
 */
class Citecue_Folder_Index_Lifecycle {

	/**
	 * Option: set once the upgrade ran a sweep that skipped no folder.
	 */
	const UPGRADED_OPTION = 'citecue_folder_index_upgraded';

	/**
	 * Transient: a sweep found a folder lock busy; the upgrade waits a minute.
	 */
	const UPGRADE_RETRY_TRANSIENT = 'citecue_folder_index_upgrade_retry';

	/**
	 * Lock name for the read-modify-write of the index options, which the
	 * per-folder locks do not cover.
	 */
	const OPTION_LOCK = '__citecue_index_option';

	/**
	 * Whether this request asked for a sweep.
	 *
	 * @var bool
	 */
	private static $requested = false;

	/**
	 * Whether a sweep is running, so its own publishes start no other one.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_post_status' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'on_shutdown' ) );
	}

	/**
	 * `transition_post_status`: a post or page reached `publish` (a CiteCue
	 * push, a move, or the customer publishing in wp-admin), so a folder page
	 * may have something to list now.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ) {
		// What a list holds changed: forget the memoised lists.
		Citecue_Folder_Index::reset();
		if ( 'publish' !== $new_status || ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		self::request_sweep();
	}

	/**
	 * Asks for a sweep at the end of this request.
	 *
	 * Not inside the write: the folder lock is not re-entrant, ingest writes
	 * `_citecue_calendar` after inserting the post, and managed writes run in a
	 * transaction.
	 *
	 * @return void
	 */
	public static function request_sweep() {
		if ( ! self::$running ) {
			self::$requested = true;
		}
	}

	/**
	 * `shutdown`: runs the sweep this request asked for.
	 *
	 * @return void
	 */
	public static function on_shutdown() {
		if ( ! self::$requested ) {
			return;
		}
		self::$requested = false;
		if ( wp_installing() ) {
			return;
		}
		self::sweep();
	}

	/**
	 * Publishes, once, each deepest-level CiteCue folder page that is still a
	 * draft holding exactly the index block, has something to list, and has
	 * never been an index (`citecue_index_pages`).
	 *
	 * Fail-closed: the page ID goes into the option first, then the page is
	 * published. A failed publish leaves a draft that is never retried. Each
	 * candidate is checked again under its folder lock, so two concurrent
	 * sweeps publish it once; a candidate whose lock is busy is left for the
	 * next sweep.
	 *
	 * @return bool Whether a candidate was skipped because its lock was busy.
	 */
	public static function sweep() {
		if ( self::$running ) {
			return false;
		}
		self::$running = true;
		$busy          = false;

		try {
			Citecue_Folder_Index::reset();
			foreach ( Citecue_Folder_Index::deepest_folder_pages() as $id ) {
				if ( ! self::is_candidate( $id ) ) {
					continue;
				}

				$lock = Citecue_Page_Folders::acquire_lock( get_page_uri( $id ) );
				if ( false === $lock ) {
					$busy = true;
					continue;
				}
				try {
					// Another request may have published it a moment ago.
					clean_post_cache( $id );
					if ( Citecue_Folder_Index::is_deepest_folder( $id ) && self::is_candidate( $id ) ) {
						self::publish_once( $id );
					}
				} finally {
					Citecue_Page_Folders::release_lock( $lock );
				}
			}
		} finally {
			self::$running = false;
		}

		return $busy;
	}

	/**
	 * Whether a folder page may be published as an index now.
	 *
	 * @param int $id Page ID.
	 * @return bool
	 */
	private static function is_candidate( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'page' !== $post->post_type || 'draft' !== $post->post_status ) {
			return false;
		}
		// A draft the customer edited in any way, or ever published, is theirs.
		if ( Citecue_Folder_Index::MARKUP !== $post->post_content || '' !== (string) $post->post_password || ! self::never_published( $post ) ) {
			return false;
		}
		if ( in_array( (int) $id, Citecue_Folder_Index::index_pages(), true ) ) {
			return false;
		}
		$listed = Citecue_Folder_Index::listed_items( $id, 0, 1 );
		return ! empty( $listed['items'] );
	}

	/**
	 * Whether a draft has never been published. WordPress keeps a draft's GMT
	 * date at zero until its first publish and keeps it after the page is
	 * switched back to Draft, so a page the customer published and then
	 * drafted is not mistaken for the plugin's untouched folder draft.
	 *
	 * @param WP_Post $post Page.
	 * @return bool
	 */
	private static function never_published( $post ) {
		return '0000-00-00 00:00:00' === (string) $post->post_date_gmt;
	}

	/**
	 * Records a page as an index, then publishes it. Runs under its folder lock.
	 *
	 * @param int $id Page ID.
	 * @return void
	 */
	private static function publish_once( $id ) {
		$recorded = false;
		$lock     = Citecue_Page_Folders::acquire_lock( self::OPTION_LOCK );
		if ( false !== $lock ) {
			try {
				// Read again under the option lock: another folder may have written meanwhile.
				$pages   = Citecue_Folder_Index::index_pages();
				$pages[] = (int) $id;
				wp_cache_delete( Citecue_Folder_Index::OPTION_PAGES, 'options' );
				update_option( Citecue_Folder_Index::OPTION_PAGES, array_values( array_unique( $pages ) ) );
				$recorded = in_array( (int) $id, Citecue_Folder_Index::index_pages(), true );
			} finally {
				Citecue_Page_Folders::release_lock( $lock );
			}
		}

		// Never publish a page the option does not hold: it could be published again.
		if ( ! $recorded ) {
			self::log( sprintf( 'CiteCue: could not record folder index page %d; it stays a draft.', $id ) );
			return;
		}

		$result = wp_update_post(
			array(
				'ID'          => (int) $id,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			self::log( sprintf( 'CiteCue: could not publish folder index page %d (%s); it stays a draft and will not be retried.', $id, $result->get_error_message() ) );
		}
	}

	/**
	 * Runs the one-time upgrade work until it completes once.
	 *
	 * Backfills `_citecue_calendar`, gives each empty deepest-level folder
	 * draft (as the plugin created it) the index block, and sweeps. Done only
	 * after a sweep that skipped no folder, so a busy lock retries on a later
	 * request. A draft the customer wrote into, a folder page already
	 * published (by the customer) and a draft that was ever published are
	 * left alone.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::UPGRADED_OPTION ) || wp_installing() || get_transient( self::UPGRADE_RETRY_TRANSIENT ) ) {
			return;
		}

		self::backfill_calendar();

		foreach ( Citecue_Folder_Index::deepest_folder_pages() as $id ) {
			$post = get_post( $id );
			if ( ! $post || 'page' !== $post->post_type || 'draft' !== $post->post_status || '' !== trim( $post->post_content ) || ! self::never_published( $post ) ) {
				continue;
			}
			wp_update_post(
				array(
					'ID'           => (int) $id,
					'post_content' => Citecue_Folder_Index::MARKUP,
				)
			);
		}

		if ( self::sweep() ) {
			// A folder lock was busy: do not pay its spin on every request.
			set_transient( self::UPGRADE_RETRY_TRANSIENT, 1, MINUTE_IN_SECONDS );
			return;
		}
		update_option( self::UPGRADED_OPTION, 1 );
	}

	/**
	 * Marks the Calendar posts and pages ingested before the plugin set
	 * `_citecue_calendar`.
	 *
	 * @return void
	 */
	private static function backfill_calendar() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time upgrade; IDs only.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT s.post_id
				FROM {$wpdb->postmeta} s
				INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id AND p.post_type IN ( 'post', 'page' )
				LEFT JOIN {$wpdb->postmeta} c ON c.post_id = s.post_id AND c.meta_key = '_citecue_calendar'
				WHERE s.meta_key = '_citecue_source' AND s.meta_value LIKE %s AND c.meta_id IS NULL",
				$wpdb->esc_like( 'citecue_calendar:' ) . '%'
			)
		);
		foreach ( $ids as $id ) {
			update_post_meta( (int) $id, '_citecue_calendar', 1 );
		}
	}

	/**
	 * Drafts the published index pages on deactivation, and lists them in
	 * `citecue_index_parked`. Without the plugin the block renders nothing.
	 *
	 * Only pages that still hold the block: a customer who removed it has
	 * taken the page over, and it does not go empty.
	 *
	 * @return void
	 */
	public static function park() {
		$lock = Citecue_Page_Folders::acquire_lock( self::OPTION_LOCK );
		try {
			$parked = get_option( Citecue_Folder_Index::OPTION_PARKED, array() );
			$parked = is_array( $parked ) ? array_map( 'intval', $parked ) : array();

			foreach ( Citecue_Folder_Index::index_pages() as $id ) {
				$post = get_post( $id );
				if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || ! has_block( Citecue_Folder_Index::BLOCK, $post ) ) {
					continue;
				}
				$result = wp_update_post(
					array(
						'ID'          => (int) $id,
						'post_status' => 'draft',
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					self::log( sprintf( 'CiteCue: could not draft folder index page %d on deactivation (%s).', $id, $result->get_error_message() ) );
					continue;
				}
				$parked[] = (int) $id;
			}

			$parked = array_values( array_unique( $parked ) );
			if ( $parked ) {
				wp_cache_delete( Citecue_Folder_Index::OPTION_PARKED, 'options' );
				update_option( Citecue_Folder_Index::OPTION_PARKED, $parked, false );
			}
		} finally {
			if ( false !== $lock ) {
				Citecue_Page_Folders::release_lock( $lock );
			}
		}
	}

	/**
	 * Republishes the parked index pages that are still untouched drafts on
	 * activation, and forgets the list.
	 *
	 * A page the customer changed while the plugin was off (the block removed,
	 * a password set, published or trashed) is theirs: it is left as it is.
	 *
	 * @return void
	 */
	public static function unpark() {
		$lock = Citecue_Page_Folders::acquire_lock( self::OPTION_LOCK );
		try {
			wp_cache_delete( Citecue_Folder_Index::OPTION_PARKED, 'options' );
			$parked = get_option( Citecue_Folder_Index::OPTION_PARKED, array() );
			foreach ( is_array( $parked ) ? $parked : array() as $id ) {
				$post = get_post( (int) $id );
				if ( ! $post || 'page' !== $post->post_type || 'draft' !== $post->post_status
					|| '' !== (string) $post->post_password || ! has_block( Citecue_Folder_Index::BLOCK, $post ) ) {
					continue;
				}
				$result = wp_update_post(
					array(
						'ID'          => (int) $id,
						'post_status' => 'publish',
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					self::log( sprintf( 'CiteCue: could not republish folder index page %d on activation (%s).', $id, $result->get_error_message() ) );
				}
			}
			delete_option( Citecue_Folder_Index::OPTION_PARKED );
		} finally {
			if ( false !== $lock ) {
				Citecue_Page_Folders::release_lock( $lock );
			}
		}
	}

	/**
	 * Writes a line to the PHP error log.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private static function log( $message ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the spec's failure record; nothing to retry.
		error_log( $message );
	}
}
