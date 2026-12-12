<?php
/**
 * Signed, transactional moves of existing CiteCue pages.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Coordinates page moves and stable response receipts. */
class Citecue_Page_Move {
	/**
	 * Plugin container.
	 *
	 * @var Citecue_Plugin
	 */
	private $plugin;
	/**
	 * Page currently being moved.
	 *
	 * @var int
	 */
	private static $moving = 0;

	/**
	 * Creates the move controller.
	 *
	 * @param Citecue_Plugin $plugin Plugin container.
	 */
	public function __construct( $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Whether this request is moving the page.
	 *
	 * @param int $post_id Page ID.
	 * @return bool
	 */
	public static function is_moving( $post_id ) {
		return self::$moving === (int) $post_id;
	}

	/**
	 * Invalidates a replay after an ordinary address change.
	 *
	 * @param int     $post_id Page ID.
	 * @param WP_Post $after Saved post.
	 * @param WP_Post $before Original post.
	 * @return void
	 */
	public static function invalidate_receipt( $post_id, $after, $before ) {
		if ( ! self::is_moving( $post_id ) && ( $after->post_name !== $before->post_name || $after->post_parent !== $before->post_parent ) ) {
			delete_post_meta( $post_id, '_citecue_move_receipt' );
		}
	}

	/**
	 * Builds a protocol error.
	 *
	 * @param string $code Protocol code.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private function error( $code, $status = 409 ) {
		$messages = array(
			'missing_fields'                 => __( 'Supply only external_id, parent_path, slug and optional expected_parent_path as JSON strings.', 'citecue-ai-auto-fix' ),
			'bad_parent_path'                => __( 'Folder paths must contain bare, unchanged slug segments.', 'citecue-ai-auto-fix' ),
			'slug_taken'                     => __( 'The exact requested slug is not available at this destination.', 'citecue-ai-auto-fix' ),
			'busy'                           => __( 'Another operation is using this page or destination. Retry shortly.', 'citecue-ai-auto-fix' ),
			'transactional_storage_required' => __( 'Page moves require InnoDB storage for posts, metadata and options.', 'citecue-ai-auto-fix' ),
			'transaction_failed'             => __( 'The page move could not be committed. Retry the move to reconcile its result.', 'citecue-ai-auto-fix' ),
			'ingest_disabled'                => __( 'Content push is disabled or its signing credential changed.', 'citecue-ai-auto-fix' ),
			'not_found'                      => __( 'Exactly one existing non-trashed page must match this external ID.', 'citecue-ai-auto-fix' ),
			'moved_elsewhere'                => __( 'The page is no longer in the expected source folder.', 'citecue-ai-auto-fix' ),
			'edited_locally'                 => __( 'The page was edited locally or its managed ownership is no longer valid.', 'citecue-ai-auto-fix' ),
			'folder_conflict'                => __( 'This destination conflicts with existing content or would move child pages.', 'citecue-ai-auto-fix' ),
		);
		return new WP_Error( 'citecue_' . $code, $messages[ $code ], array( 'status' => $status ) );
	}

	/**
	 * Reads hierarchy slugs without interpreting draft URLs.
	 *
	 * @param WP_Post $post Page.
	 * @return string|null
	 */
	public function parent_path( $post ) {
		$parts = array();
		$seen  = array( $post->ID );
		while ( $post->post_parent ) {
			if ( in_array( (int) $post->post_parent, $seen, true ) ) {
				return null;
			}
			$post = get_post( $post->post_parent );
			if ( ! $post || 'page' !== $post->post_type ) {
				return null;
			}
			$seen[] = $post->ID;
			array_unshift( $parts, $post->post_name );
		}
		return implode( '/', $parts );
	}

	/**
	 * Validates the move-only signed body without lossy sanitization.
	 *
	 * @param WP_REST_Request $request Signed request.
	 * @return array|WP_Error
	 */
	private function parameters( $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) || array_diff( array_keys( $params ), array( 'external_id', 'parent_path', 'slug', 'expected_parent_path' ) ) ) {
			return $this->error( 'missing_fields', 400 );
		}
		foreach ( array( 'external_id', 'parent_path', 'slug' ) as $key ) {
			if ( ! isset( $params[ $key ] ) || ! is_string( $params[ $key ] ) ) {
				return $this->error( 'missing_fields', 400 );
			}
		}
		if ( ! preg_match( '/\A[A-Za-z0-9.:_-]{1,128}\z/', $params['external_id'] ) ) {
			return $this->error( 'missing_fields', 400 );
		}
		foreach ( array( 'parent_path', 'expected_parent_path' ) as $key ) {
			if ( array_key_exists( $key, $params ) && ( ! is_string( $params[ $key ] ) || trim( $params[ $key ], '/' ) !== $params[ $key ] || null === Citecue_Page_Folders::segments( $params[ $key ] ) ) ) {
				return $this->error( 'bad_parent_path', 400 );
			}
		}
		if ( '' === $params['slug'] ) {
			return $this->error( 'missing_fields', 400 );
		}
		if ( sanitize_title( $params['slug'] ) !== $params['slug'] ) {
			return $this->error( 'slug_taken' );
		}
		return $params;
	}

	/**
	 * Applies only signed JSON fields while holding both shared locks.
	 *
	 * @param WP_REST_Request $request Signed request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( $request ) {
		global $wpdb;
		$params = $this->parameters( $request );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		$lock = Citecue_Managed_Content::lock_name( $params['external_id'] );
		if ( true !== Citecue_Managed_Content::acquire_lock( $lock, 1 ) ) {
			return $this->error( 'busy', 503 );
		}
		$folder            = false;
		$started           = false;
		$changed           = false;
		$created           = array();
		$id                = 0;
		$cache             = wp_suspend_cache_addition();
		$reconnect_retries = null;
		try {
			$folder = Citecue_Page_Folders::acquire_lock( $params['parent_path'] );
			if ( false === $folder ) {
				return $this->error( 'busy', 503 );
			}
			foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options ) as $table ) {
				if ( 'InnoDB' !== $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ) ) {
					return $this->error( 'transactional_storage_required', 503 );
				}
			}
			// wpdb otherwise retries a disconnected write on a fresh autocommit
			// connection before the later ownership check can detect the loss.
			if ( ! property_exists( $wpdb, 'reconnect_retries' ) || ! is_int( $wpdb->reconnect_retries ) ) {
				return $this->error( 'transactional_storage_required', 503 );
			}
			$reconnect_retries       = $wpdb->reconnect_retries;
			$wpdb->reconnect_retries = 0;
			if ( 0 !== $wpdb->reconnect_retries ) {
				return $this->error( 'transactional_storage_required', 503 );
			}
			$connection = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return $this->error( 'transaction_failed', 503 );
			}
			$started = true;
			wp_suspend_cache_addition( true );
			$settings = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LOCK IN SHARE MODE", Citecue_Settings::OPTION ) ) );
			if ( ! is_array( $settings ) || empty( $settings['ingest_enabled'] ) || empty( $settings['ingest_secret'] ) || ! hash_equals( (string) $this->plugin->settings->get( 'ingest_secret' ), (string) $settings['ingest_secret'] ) ) {
				return $this->error( 'ingest_disabled', 403 );
			}
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = '_citecue_external_id' AND BINARY m.meta_value = BINARY %s AND p.post_status <> 'trash'", $params['external_id'] ) );
			if ( 1 !== count( $ids ) ) {
				return $this->error( 'not_found', 404 );
			}
			$id  = (int) $ids[0];
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id ) );
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
			if ( ! $row || 'page' !== $row->post_type || 'trash' === $row->post_status ) {
				return $this->error( 'not_found', 404 );
			}
			$post    = new WP_Post( $row );
			$parent  = $this->parent_path( $post );
			$receipt = get_post_meta( $id, '_citecue_move_receipt', true );
			if ( $parent === $params['parent_path'] && $post->post_name === $params['slug'] ) {
				$data = is_array( $receipt ) && $receipt['parent_path'] === $parent && $receipt['slug'] === $post->post_name ? $receipt['data'] : array(
					'ok'                 => true,
					'post_id'            => $id,
					'seq'                => $this->plugin->reporter->current_seq( $id ),
					'permalink'          => Citecue_Page_Folders::reported_permalink( $post ),
					'previous_permalink' => null,
				);
				return rest_ensure_response( $data );
			}
			if ( isset( $params['expected_parent_path'] ) && $parent !== $params['expected_parent_path'] ) {
				return $this->error( 'moved_elsewhere' );
			}
			$result = $this->move_locked( $post, $params, $created, $changed, $report );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$receipt = $result;
			$data    = $receipt['data'];
			if ( get_post_meta( $id, '_citecue_move_receipt', true ) !== $receipt || ! Citecue_Page_Folders::owns_lock( $folder ) || $connection !== (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) || $connection !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ) ) {
				return $this->error( 'transaction_failed', 503 );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				return $this->error( 'transaction_failed', 503 );
			}
			$started                 = false;
			$wpdb->reconnect_retries = $reconnect_retries;
			$stored                  = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_citecue_move_receipt'", $id ) ) );
			if ( $stored !== $receipt ) {
				return $this->error( 'transaction_failed', 503 );
			}
			if ( $report ) {
				$this->plugin->reporter->schedule_drain_now();
			}
			return rest_ensure_response( $data );
		} catch ( Throwable $error ) {
			return $this->error( 'transaction_failed', 503 );
		} finally {
			if ( null !== $reconnect_retries ) {
				$wpdb->reconnect_retries = $reconnect_retries;
			}
			if ( $started ) {
				$wpdb->query( 'ROLLBACK' );
			}
			if ( $changed ) {
				foreach ( array_merge( array( $id ), $created ) as $affected ) {
					clean_post_cache( $affected );
					wp_cache_delete( $affected, 'post_meta' );
				}
				wp_cache_delete( Citecue_Status_Reporter::SITE_NOT_BEFORE, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
			self::$moving = 0;
			wp_suspend_cache_addition( $cache );
			if ( $folder ) {
				Citecue_Page_Folders::release_lock( $folder );
			}
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Moves a row the caller has already locked and checked. Both callers hold
	 * the folder and source locks through the enclosing transaction.
	 *
	 * @param WP_Post $post    Locked page.
	 * @param array   $params  Validated destination.
	 * @param array   $created New folder IDs.
	 * @param bool    $changed Whether cache cleanup is necessary.
	 * @param bool    $report  Schedule reporting after commit.
	 * @return array|WP_Error Move receipt.
	 */
	public function move_locked( $post, $params, &$created, &$changed, &$report ) {
		global $wpdb;
		$id     = (int) $post->ID;
		$parent = $this->parent_path( $post );
		try {
			$managed = get_post_meta( $id, '_citecue_managed', true );
			if ( Citecue_Status_Reporter::content_edited( $post ) || ( metadata_exists( 'post', $id, '_citecue_managed' ) && ( ! is_array( $managed ) || ! Citecue_Managed_Content::owns( $post, $managed ) ) ) ) {
				return $this->error( 'edited_locally' );
			}
			if ( null === $parent || $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'page' AND post_status <> 'trash' LIMIT 1", $id ) ) ) {
				return $this->error( 'folder_conflict' );
			}
			$plan = Citecue_Page_Folders::plan( $params['parent_path'], $params['slug'], $id );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			if ( $plan['parent_id'] === $id || in_array( $id, array_map( 'intval', get_post_ancestors( $plan['parent_id'] ) ), true ) ) {
				return $this->error( 'folder_conflict' );
			}
			$path = ltrim( $params['parent_path'] . '/' . $params['slug'], '/' );
			if ( $plan['slug'] !== $params['slug'] || Citecue_Page_Folders::path_used_by_other_content( $path ) ) {
				return $this->error( 'slug_taken' );
			}
			$previous     = Citecue_Page_Folders::reported_permalink( $post );
			$content_hash = get_post_meta( $id, '_citecue_content_hash', true );
			$changed      = true;
			self::$moving = $id;
			$this->plugin->reporter->suspend();
			try {
				$destination = Citecue_Page_Folders::create( $plan, $post->post_author, $created );
				if ( is_wp_error( $destination ) ) {
					return $destination;
				}
				$saved = wp_update_post(
					array(
						'ID'          => $id,
						'post_parent' => $destination,
						'post_name'   => $params['slug'],
					),
					true
				);
			} finally {
				$this->plugin->reporter->resume();
			}
			wp_cache_delete( $id, 'posts' );
			$after = get_post( $id );
			if ( is_wp_error( $saved ) || ! $after || (int) $after->post_parent !== $destination || $after->post_name !== $params['slug'] || $after->post_content !== $post->post_content || $after->post_status !== $post->post_status || $after->post_title !== $post->post_title || $after->post_excerpt !== $post->post_excerpt || $after->post_password !== $post->post_password || $this->parent_path( $after ) !== $params['parent_path'] || get_post_meta( $id, '_citecue_content_hash', true ) !== $content_hash ) {
				return $this->error( 'transaction_failed', 503 );
			}
			if ( is_array( $managed ) ) {
				$managed['fingerprint'] = Citecue_Managed_Content::post_fingerprint( $after );
				update_post_meta( $id, '_citecue_managed', $managed );
				wp_cache_delete( $id, 'post_meta' );
				if ( get_post_meta( $id, '_citecue_managed', true ) !== $managed ) {
					return $this->error( 'transaction_failed', 503 );
				}
			}
			$permalink = Citecue_Page_Folders::reported_permalink( $after );
			$history   = Citecue_Page_Redirects::record( $id, $previous, $permalink );
			if ( true !== $history ) {
				return is_wp_error( $history ) ? $history : $this->error( 'transaction_failed', 503 );
			}
			$seq = $this->plugin->reporter->move_seq( $id );
			if ( ! $seq ) {
				return $this->error( 'transaction_failed', 503 );
			}
			$data    = array(
				'ok'                 => true,
				'post_id'            => $id,
				'seq'                => $seq,
				'permalink'          => $permalink,
				'previous_permalink' => $previous,
			);
			$receipt = array(
				'parent_path' => $params['parent_path'],
				'slug'        => $params['slug'],
				'data'        => $data,
			);
			update_post_meta( $id, '_citecue_move_receipt', $receipt );
			$report = $this->plugin->reporter->is_reporting_enabled() && $this->plugin->reporter->is_tracked_post( $after );
			if ( $report ) {
				$generation = (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true );
				$this->plugin->reporter->mark( $id, false );
				wp_cache_delete( $id, 'post_meta' );
				if ( (int) get_post_meta( $id, Citecue_Status_Reporter::META_GENERATION, true ) <= $generation ) {
					return $this->error( 'transaction_failed', 503 );
				}
				if ( ! get_post_meta( $id, Citecue_Status_Reporter::META_PENDING, true ) ) {
					return $this->error( 'transaction_failed', 503 );
				}
			}
			wp_cache_delete( $id, 'post_meta' );
			if ( get_post_meta( $id, '_citecue_move_receipt', true ) !== $receipt ) {
				return $this->error( 'transaction_failed', 503 );
			}
			return $receipt;
		} finally {
			self::$moving = 0;
		}
	}
}
