<?php
/**
 * Conditional native publication on the existing authenticated ingest route.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns revision fencing and command receipts for generated WordPress pages.
 */
class Citecue_Managed_Content {
	/**
	 * Plugin container.
	 *
	 * @var Citecue_Plugin
	 */
	private $plugin;
	/**
	 * Legacy writer.
	 *
	 * @var Citecue_Ingest
	 */
	private $ingest;
	/**
	 * Whether this request is performing a conditional write.
	 *
	 * @var bool
	 */
	private static $writing = false;
	/**
	 * Existing page that conditional write updates; 0 while it creates one.
	 *
	 * @var int
	 */
	private static $target = 0;
	/**
	 * Locks held by ordinary WordPress saves.
	 *
	 * @var array
	 */
	private static $owner_locks = array();

	/**
	 * External-ID lock held by a legacy push.
	 *
	 * @var string|null
	 */
	private static $legacy_lock = null;

	/**
	 * Constructs the conditional writer.
	 *
	 * @param Citecue_Plugin $plugin Container.
	 * @param Citecue_Ingest $ingest Legacy writer.
	 */
	public function __construct( $plugin, $ingest ) {
		$this->plugin = $plugin;
		$this->ingest = $ingest;
	}

	/**
	 * Registers the authenticated handshake and owner-write fencing.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'pre_post_update', array( $this, 'owner_write' ), 0 );
		add_action( 'before_delete_post', array( $this, 'owner_write' ), 0 );
		add_action( 'wp_after_insert_post', array( $this, 'owner_done' ), PHP_INT_MAX );
		add_action( 'deleted_post', array( $this, 'owner_done' ), PHP_INT_MAX );
		add_filter( 'the_content', array( $this, 'render_marker' ), PHP_INT_MAX );
	}

	/**
	 * Registers a signed, non-public capability read.
	 *
	 * @return void
	 */
	public function routes() {
		register_rest_route(
			Citecue_Ingest::REST_NAMESPACE,
			'/page-delivery',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'deliver' ),
				'permission_callback' => array( $this->ingest, 'verify_request' ),
			)
		);
		register_rest_route(
			Citecue_Ingest::REST_NAMESPACE,
			'/capabilities',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'capabilities' ),
				'permission_callback' => array( $this->ingest, 'verify_request' ),
			)
		);
	}

	/**
	 * Returns current consent through the bound ingest credential.
	 *
	 * @return WP_REST_Response
	 */
	public function capabilities() {
		return rest_ensure_response(
			array_merge(
				$this->plugin->settings->declared_capabilities(),
				array(
					'maximum_status' => $this->plugin->settings->get( 'ingest_post_status' ),
					'site_url'       => home_url( '/' ),
				)
			)
		);
	}

	/**
	 * Produces a bounded database lock shared by creates, promotions and editors.
	 *
	 * @param string $external_id External ID.
	 * @return string
	 */
	public static function lock_name( $external_id ) {
		global $wpdb;
		return 'cc_' . md5( $wpdb->prefix . ':' . strtolower( $external_id ) );
	}

	/**
	 * Names the lock that queues every write of one operation, whatever external
	 * ID it names. Operation IDs are case-sensitive, unlike external IDs.
	 *
	 * @param string $operation_id Operation ID.
	 * @return string
	 */
	public static function operation_lock_name( $operation_id ) {
		global $wpdb;
		return 'cc_op_' . md5( $wpdb->prefix . ':' . $operation_id );
	}

	/**
	 * Asks the database for a publication lock.
	 *
	 * "Someone else holds it" and "this database does not offer it" are different
	 * answers. A strict Galera cluster, for one, refuses GET_LOCK on every call,
	 * so a writer that read a refusal as busy would be locked out for good. Only
	 * a conditional write may treat both as a reason to stop.
	 *
	 * @param string $lock    Lock name.
	 * @param int    $timeout Seconds to wait for a holder to finish.
	 * @return bool|null True when held, false when someone else holds it, null when the database does not offer the lock.
	 */
	public static function acquire_lock( $lock, $timeout ) {
		global $wpdb;
		// With WP_DEBUG_DISPLAY on, a refusal would be printed into the JSON reply.
		$suppressed = $wpdb->suppress_errors( true );
		$answer     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $timeout ) );
		$wpdb->suppress_errors( $suppressed );
		return null === $answer ? null : '1' === (string) $answer;
	}

	/**
	 * Whether the current request already owns the conditional write lock.
	 *
	 * @return bool
	 */
	public static function is_writing() {
		return self::$writing;
	}

	/**
	 * Records the lock the legacy writer already asked for, so its save hooks
	 * do not ask again.
	 *
	 * @param string|null $lock Lock name, or null after release.
	 * @return void
	 */
	public static function set_legacy_lock( $lock ) {
		self::$legacy_lock = $lock;
	}

	/**
	 * Fences even identical-byte owner saves before WordPress writes the row.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function owner_write( $post_id ) {
		// The command's own page. A page it is creating has no ownership record
		// yet, so the check below lets that one through.
		if ( Citecue_Page_Move::is_moving( $post_id ) || ( self::$writing && self::$target === (int) $post_id ) || isset( self::$owner_locks[ $post_id ] ) ) {
			return;
		}
		$managed = get_post_meta( $post_id, '_citecue_managed', true );
		if ( ! is_array( $managed ) ) {
			return;
		}
		$lock = self::lock_name( get_post_meta( $post_id, '_citecue_external_id', true ) );
		// A save hook of the command's page is saving another page. Waiting for
		// that page's lock while holding this one could deadlock two commands,
		// and the open transaction already holds the row it writes.
		if ( ! self::$writing && self::$legacy_lock !== $lock ) {
			$held = self::acquire_lock( $lock, 10 );
			if ( false === $held ) {
				wp_die( esc_html__( 'This page is being published. Please retry the save.', 'citecue-ai-auto-fix' ) );
			}
			if ( $held ) {
				self::$owner_locks[ $post_id ] = $lock;
			}
		}
		// Reread after acquiring the lock: an in-flight publish may have finished.
		wp_cache_delete( $post_id, 'post_meta' );
		$managed                    = get_post_meta( $post_id, '_citecue_managed', true );
		$managed['ownership_valid'] = false;
		update_post_meta( $post_id, '_citecue_managed', $managed );
		$this->plugin->reporter->mark( $post_id );
	}

	/**
	 * Releases the ordinary save's lock once all post data is persisted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function owner_done( $post_id ) {
		global $wpdb;
		if ( isset( self::$owner_locks[ $post_id ] ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::$owner_locks[ $post_id ] ) );
			unset( self::$owner_locks[ $post_id ] );
		}
	}

	/**
	 * Validates protocol identities without lossy sanitization.
	 *
	 * @param mixed $value Candidate token.
	 * @return bool
	 */
	private function token( $value ) {
		return is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9:_.-]{1,128}\z/', $value ) && false === strpos( $value, '--' );
	}

	/**
	 * Builds a protocol error.
	 *
	 * @param string $code Code.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private function error( $code, $status = 409 ) {
		return new WP_Error( 'citecue_' . $code, $code, array( 'status' => $status ) );
	}

	/**
	 * Serializes a command, committing its receipt with its post and metadata.
	 *
	 * @throws Throwable When a WordPress write hook fails.
	 *
	 * @param array $params Signed JSON fields.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( array $params ) {
		foreach ( array( 'external_id', 'operation_id', 'command_id' ) as $key ) {
			if ( ! isset( $params[ $key ] ) || ! $this->token( $params[ $key ] ) ) {
				return $this->error( 'invalid_operation', 400 );
			}
		}
		$action = array_key_exists( 'action', $params ) ? $params['action'] : 'upsert';
		if ( ! in_array( $action, array( 'upsert', 'undo', 'observe' ), true ) || array_key_exists( 'force', $params ) ) {
			return $this->error( 'invalid_operation', 400 );
		}
		if ( 'observe' !== $action && ( ! isset( $params['managed_revision'] ) || ! $this->token( $params['managed_revision'] ) || ! array_key_exists( 'expected_revision', $params ) || ( null !== $params['expected_revision'] && ! $this->token( $params['expected_revision'] ) ) ) ) {
			return $this->error( 'invalid_revision', 400 );
		}
		return $this->execute( $params, $action, false );
	}

	/**
	 * Signed Page commands have their own route so older sites cannot ignore
	 * their status, site, post and parent preconditions.
	 *
	 * @param WP_REST_Request $request Signed request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function deliver( $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) || ! isset( $params['site_url'], $params['action'] )
			|| ! is_string( $params['site_url'] ) || untrailingslashit( home_url( '/' ) ) !== untrailingslashit( $params['site_url'] )
			|| ! $this->token( $params['external_id'] ?? null ) || ! $this->token( $params['command_id'] ?? null )
			|| ! array_key_exists( 'operation_id', $params ) || ( null !== $params['operation_id'] && ! $this->token( $params['operation_id'] ) )
			|| array_key_exists( 'force', $params ) ) {
			return $this->error( 'invalid_operation', 400 );
		}
		$action = $params['action'];
		if ( ! in_array( $action, array( 'observe', 'resolve', 'upsert', 'move_private' ), true ) ) {
			return $this->error( 'invalid_operation', 400 );
		}
		if ( in_array( $action, array( 'upsert', 'move_private' ), true ) && ! $this->valid_page_write( $params ) ) {
			return $this->error( 'invalid_page_write', 400 );
		}
		return $this->execute( $params, $action, true );
	}

	/**
	 * Requires explicit absence for creation. Existing Pages cannot be
	 * retargeted by a content update.
	 *
	 * @param array $params Signed fields.
	 * @return bool
	 */
	private function valid_page_write( $params ) {
		$keys = array( 'expected_post_id', 'expected_status', 'expected_revision', 'expected_parent_path' );
		if ( array_diff( $keys, array_keys( $params ) ) ) {
			return false;
		}
		$create = null === $params['expected_post_id'];
		if ( $create ) {
			foreach ( $keys as $key ) {
				if ( null !== $params[ $key ] ) {
					return false;
				}
			}
		} elseif ( ! is_int( $params['expected_post_id'] ) || $params['expected_post_id'] < 1 || ! is_string( $params['expected_parent_path'] ) || ! $this->token( $params['expected_revision'] ) || ! is_string( $params['expected_status'] ) ) {
			return false;
		}
		if ( array_key_exists( 'parent_path', $params ) ) {
			$path = $params['parent_path'];
			if ( ! is_string( $path ) || trim( $path, '/' ) !== $path || null === Citecue_Page_Folders::segments( $path ) || count( explode( '/', $path ) ) > 2 ) {
				return false;
			}
		}
		if ( array_key_exists( 'slug', $params ) && ( ! is_string( $params['slug'] ) || '' === $params['slug'] || sanitize_title( $params['slug'] ) !== $params['slug'] ) ) {
			return false;
		}
		if ( 'move_private' === $params['action'] ) {
			return ! $create && isset( $params['parent_path'], $params['slug'] );
		}
		return ( $create || ( ! isset( $params['slug'] ) && ! isset( $params['parent_path'] ) ) )
			&& 'page' === ( $params['type'] ?? null ) && in_array( $params['status'] ?? null, array( 'draft', 'publish' ), true )
			&& is_string( $params['title'] ?? null ) && is_string( $params['content'] ?? null )
			&& ( null === $params['operation_id'] || $this->token( $params['managed_revision'] ?? null ) );
	}

	/**
	 * Reads one exact association and all facts guarded by the row lock.
	 *
	 * @param string $external_id CiteCue page.
	 * @return array|null|WP_Error Snapshot, absence or ambiguous identity.
	 */
	private function page_snapshot( $external_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_citecue_external_id' AND meta_value = %s", $external_id ) );
		if ( $wpdb->last_error ) {
			return $this->error( 'transaction_failed', 503 );
		}
		if ( ! $ids ) {
			return null;
		}
		$id   = (int) $ids[0];
		$post = $this->fresh_post( $id, true );
		if ( 1 !== count( $ids ) || ! $post || 'page' !== $post->post_type || array( $external_id ) !== get_post_meta( $id, '_citecue_external_id', false ) ) {
			return $this->error( 'external_id_conflict' );
		}
		$managed = get_post_meta( $id, '_citecue_managed', true );
		$valid   = '' !== (string) get_post_meta( $id, '_citecue_content_hash', true ) && ! Citecue_Status_Reporter::content_edited( $post );
		if ( metadata_exists( 'post', $id, '_citecue_managed' ) ) {
			$valid = $valid && is_array( $managed ) && isset( $managed['fingerprint'], $managed['operation_id'], $managed['managed_revision'] ) && self::owns( $post, $managed );
			if ( $valid ) {
				$binding = $this->record( 'citecue_operation_' . hash( 'sha256', $managed['operation_id'] ) );
				$valid   = ( $binding['external_id'] ?? null ) === $external_id && ( $binding['post_id'] ?? null ) === $id;
			}
		}
		$permalink = Citecue_Page_Folders::reported_permalink( $post );
		return array(
			'post_id'          => $id,
			'operation_id'     => $managed['operation_id'] ?? null,
			'managed_revision' => $managed['managed_revision'] ?? self::post_fingerprint( $post ),
			'status'           => $post->post_status,
			'ownership_valid'  => $valid,
			'parent_path'      => ( new Citecue_Page_Move( $this->plugin ) )->parent_path( $post ),
			'slug'             => $post->post_name,
			'permalink'        => '' === $permalink ? null : $permalink,
			'edit_link'        => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			'seq'              => $this->plugin->reporter->current_seq( $id ),
			'redirect_paths'   => Citecue_Page_Redirects::paths( $id ),
		);
	}

	/**
	 * Identifies commands independently of the managed operation. Resolving
	 * an unanswered creation fences a delayed arrival even before a post exists.
	 *
	 * @param array $params Signed fields.
	 * @return string
	 */
	private function delivery_key( $params ) {
		return 'citecue_page_command_' . hash( 'sha256', wp_json_encode( array( $params['external_id'], $params['command_id'] ) ) );
	}

	/**
	 * Separates durable command evidence from mutable current state.
	 *
	 * @param array  $params Signed fields.
	 * @param string $connection Transaction session.
	 * @param bool   $report Whether to schedule after commit.
	 * @return WP_REST_Response|WP_Error
	 */
	private function deliver_locked( $params, $connection, &$report ) {
		global $wpdb;
		$key     = $this->delivery_key( $params );
		$stored  = $this->record( $key );
		$current = $this->page_snapshot( $params['external_id'] );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		ksort( $params );
		$write       = in_array( $params['action'], array( 'upsert', 'move_private' ), true );
		$fingerprint = $write ? hash( 'sha256', wp_json_encode( $params ) ) : null;
		if ( is_array( $stored ) ) {
			// A resolve can restore lost metadata only for the exact private
			// snapshot this command moved. Never reparent or overwrite an owner.
			if ( 'resolve' === $params['action'] && ! empty( $stored['private_move'] ) && $current && $current['ownership_valid']
				&& $params['operation_id'] === $current['operation_id'] && in_array( $current['status'], array( 'draft', 'pending', 'private' ), true ) ) {
				$receipt = $stored['receipt'];
				$missing = array_diff( $receipt['redirect_paths'], $current['redirect_paths'] );
				if ( array_replace( $current, array( 'redirect_paths' => $receipt['redirect_paths'] ) ) === $receipt
					&& ! array_diff( $current['redirect_paths'], $receipt['redirect_paths'] )
					&& Citecue_Page_Redirects::restore_missing( $current['post_id'], $missing ) ) {
					$current = $this->page_snapshot( $params['external_id'] );
					if ( $current !== $receipt ) {
						return $this->error( 'transaction_failed', 503 );
					}
				}
			}
			if ( $write && null !== $stored['fingerprint'] && $stored['fingerprint'] !== $fingerprint ) {
				return $this->error( 'command_conflict' );
			}
		} else {
			$stored = array(
				'fingerprint' => $fingerprint,
				'outcome'     => 'resolve' === $params['action'] ? 'cancelled' : 'unknown',
				'reason'      => null,
				'receipt'     => null,
			);
			if ( $write ) {
				$reason = $this->page_conflict( $params, $current );
				if ( $reason ) {
					$stored['outcome'] = 'denied';
					$stored['reason']  = $reason;
				} else {
					// Even a refusal raised after a hook changed metadata must
					// roll back every effect before we may certify no write.
					if ( false === $wpdb->query( 'SAVEPOINT citecue_page_write' ) ) {
						return $this->error( 'transaction_failed', 503 );
					}
					$result = $this->write_page( $params, $current, $connection, $report );
					if ( is_wp_error( $result ) ) {
						$code = $result->get_error_code();
						if ( ! in_array( $code, array( 'citecue_folder_conflict', 'citecue_slug_taken' ), true ) ) {
							return $result;
						}
						if ( false === $wpdb->query( 'ROLLBACK TO SAVEPOINT citecue_page_write' ) ) {
							return $this->error( 'transaction_failed', 503 );
						}
						$this->discard_rolled_back_cache();
						self::$writing     = false;
						$stored['outcome'] = 'refused';
						$stored['reason']  = substr( $code, strlen( 'citecue_' ) );
					} else {
						$current           = $result;
						$stored['receipt'] = $current;
						$stored['outcome'] = 'applied';
						if ( 'move_private' === $params['action'] ) {
							$stored['private_move'] = true;
						}
					}
				}
			}
			if ( 'observe' !== $params['action'] && ( $this->connection_id() !== $connection || ! $this->claim( $key, $stored ) ) ) {
				return $this->error( 'transaction_failed', 503 );
			}
		}
		unset( $stored['fingerprint'], $stored['private_move'] );
		$stored['current']     = $current;
		$stored['site_url']    = home_url( '/' );
		$stored['external_id'] = $params['external_id'];
		$stored['command_id']  = $params['command_id'];
		return new WP_REST_Response( $stored, in_array( $stored['outcome'], array( 'denied', 'refused' ), true ) ? 409 : 200 );
	}

	/**
	 * Checks identity and visibility immediately before the mutation.
	 *
	 * @param array      $params Signed fields.
	 * @param array|null $current Current snapshot.
	 * @return string|null Definitive denial.
	 */
	private function page_conflict( $params, $current ) {
		if ( ( $current['post_id'] ?? null ) !== $params['expected_post_id'] ) {
			return 'post_conflict';
		}
		if ( ! $current ) {
			return null;
		}
		if ( ! $current['ownership_valid'] || $params['operation_id'] !== $current['operation_id'] || $params['expected_revision'] !== $current['managed_revision'] ) {
			return 'revision_conflict';
		}
		$allowed = 'move_private' === $params['action'] ? array( 'draft', 'pending', 'private' ) : array( 'draft', 'pending', 'private', 'publish' );
		if ( $params['expected_status'] !== $current['status'] || ! in_array( $current['status'], $allowed, true ) || $params['expected_parent_path'] !== $current['parent_path'] ) {
			return 'destination_conflict';
		}
		return null;
	}

	/**
	 * Writes only the checked copy. A move shares the explicit move writer
	 * and never goes through content ingest.
	 *
	 * @param array      $params Signed fields.
	 * @param array|null $current Snapshot before mutation.
	 * @param string     $connection Transaction session.
	 * @param bool       $report Schedule the move report after commit.
	 * @return array|WP_Error
	 */
	private function write_page( $params, $current, $connection, &$report ) {
		$id = $current['post_id'] ?? 0;
		// Preserve the locked status decision across every subsequent hook.
		$expected_status = 'move_private' === $params['action'] ? $current['status'] : $this->ingest->resolve_status( $params['status'], $id );
		self::$writing   = true;
		self::$target    = $id;
		if ( 'move_private' === $params['action'] ) {
			$occupied = Citecue_Page_Redirects::has_other_owner( $id, $current['permalink'] );
			if ( null === $occupied ) {
				return $this->error( 'transaction_failed', 503 );
			}
			if ( $occupied ) {
				return $this->error( 'slug_taken' );
			}
			$move   = new Citecue_Page_Move( $this->plugin );
			$result = $move->move_locked( $this->fresh_post( $id, true ), $params, $created, $changed, $report );
		} elseif ( null !== $params['operation_id'] ) {
			$result = $this->apply( $params, 'upsert', $connection, true );
		} else {
			$result = $this->ingest->write_legacy_content( $params, $id );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'upsert' === $params['action'] ) {
			$written = $result->get_data()['post_id'];
			if ( ( $id && $id !== $written ) || ! $this->plugin->reporter->move_seq( $written ) ) {
				return $this->error( 'transaction_failed', 503 );
			}
			$id = $written;
		}
		$after = $this->page_snapshot( $params['external_id'] );
		if ( is_wp_error( $after ) || ! $after || $after['status'] !== $expected_status || $after['post_id'] !== $id || ! $after['ownership_valid'] || $after['operation_id'] !== $params['operation_id'] ) {
			return $this->error( 'transaction_failed', 503 );
		}
		if ( 'move_private' === $params['action'] && ( $after['parent_path'] !== $params['parent_path'] || $after['slug'] !== $params['slug'] || ! Citecue_Page_Redirects::complete( $current, $after ) ) ) {
			return $this->error( 'transaction_failed', 503 );
		}
		if ( 'upsert' === $params['action'] && ! metadata_exists( 'post', $id, '_citecue_page_text_hash' ) ) {
			return $this->error( 'transaction_failed', 503 );
		}
		if ( 'upsert' === $params['action'] && $current && ( $current['parent_path'] !== $after['parent_path'] || ( 'publish' === $current['status'] && $current['slug'] !== $after['slug'] ) ) ) {
			return $this->error( 'transaction_failed', 503 );
		}
		return $after;
	}

	/**
	 * Serializes versioned writes and Page delivery receipts.
	 *
	 * @throws Throwable When a WordPress write hook fails.
	 *
	 * @param array  $params Signed fields.
	 * @param string $action Action.
	 * @param bool   $delivery Whether this is the Page delivery route.
	 * @return WP_REST_Response|WP_Error
	 */
	private function execute( $params, $action, $delivery ) {
		global $wpdb;
		// The operation first, then the page: always in this order, so two
		// commands cannot each hold the lock the other wants. It also leaves the
		// page locked on MySQL before 5.7, where a second lock replaces the first.
		$locks = array( self::lock_name( $params['external_id'] ) );
		if ( 'observe' !== $action && null !== $params['operation_id'] ) {
			array_unshift( $locks, self::operation_lock_name( $params['operation_id'] ) );
		}
		foreach ( $locks as $index => $lock ) {
			if ( true !== self::acquire_lock( $lock, 5 ) ) {
				$this->release_locks( array_slice( $locks, 0, $index ) );
				return $this->error( 'publication_busy', 503 );
			}
		}
		if ( ! $delivery && 'observe' === $action ) {
			// An observation writes nothing, so it needs neither a transaction
			// nor the row locks a write takes, and nothing about it can be
			// rolled back. It still reads consent from the row rather than the
			// cache, so a revoked push cannot be observed through a stale one.
			try {
				$current = $this->settings_row( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Citecue_Settings::OPTION ) ) );
				if ( ! $this->consented( $current ) ) {
					return $this->error( 'ingest_disabled', 403 );
				}
				$this->plugin->settings->use_locked_values( $current );
				return $this->apply( $params, $action );
			} finally {
				$this->release_locks( $locks );
			}
		}
		// Fail closed if tables cannot roll back a post and its command receipt.
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( 'InnoDB' !== $engine ) {
				$this->release_locks( $locks );
				return $this->error( 'transactional_storage_required', 503 );
			}
		}
		$folder  = null;
		$retries = null;
		try {
			if ( $delivery ) {
				if ( ! property_exists( $wpdb, 'reconnect_retries' ) || ! is_int( $wpdb->reconnect_retries ) ) {
					return $this->error( 'transactional_storage_required', 503 );
				}
				$retries                 = $wpdb->reconnect_retries;
				$wpdb->reconnect_retries = 0;
				if ( 0 !== $wpdb->reconnect_retries ) {
					return $this->error( 'transactional_storage_required', 503 );
				}
				if ( in_array( $action, array( 'upsert', 'move_private' ), true ) ) {
					$folder = Citecue_Page_Folders::acquire_lock( $params['parent_path'] ?? '' );
					if ( ! $folder ) {
						return $this->error( 'publication_busy', 503 );
					}
				}
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return $this->error( 'transaction_failed', 503 );
			}
			return $this->transact( $params, $action, $delivery, $locks, $folder );
		} finally {
			if ( null !== $retries ) {
				$wpdb->reconnect_retries = $retries;
			}
			if ( $folder ) {
				Citecue_Page_Folders::release_lock( $folder );
			}
			$this->release_locks( $locks );
		}
	}

	/**
	 * Commits the receipt and Page on one session under locked consent.
	 *
	 * @throws Throwable When a WordPress write hook fails.
	 *
	 * @param array  $params Signed fields.
	 * @param string $action Action.
	 * @param bool   $delivery Page delivery route.
	 * @param array  $locks Held publication locks.
	 * @param string $folder Folder lock.
	 * @return WP_REST_Response|WP_Error
	 */
	private function transact( $params, $action, $delivery, $locks, $folder ) {
		global $wpdb;
		$report = false;
		// Other requests read a persistent object cache while this transaction is
		// open, so what it reads back must not be added there before the commit.
		$was_suspended = wp_suspend_cache_addition();
		wp_suspend_cache_addition( true );
		try {
			// Lock the settings row in shared mode. Admin updates require the
			// exclusive row lock; independent publications can proceed together.
			$current = $this->settings_row( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LOCK IN SHARE MODE", Citecue_Settings::OPTION ) ) );
			if ( ! $this->consented( $current ) ) {
				$wpdb->query( 'ROLLBACK' );
				return $this->error( 'ingest_disabled', 403 );
			}
			$this->plugin->settings->use_locked_values( $current );
			$connection = $this->connection_id();
			$result     = $delivery ? $this->deliver_locked( $params, $connection, $report ) : $this->apply( $params, $action, $connection );
			if ( $delivery && ! is_wp_error( $result ) ) {
				foreach ( $locks as $lock ) {
					if ( $connection !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ) ) {
						$result = $this->error( 'transaction_failed', 503 );
					}
				}
				if ( $folder && ! Citecue_Page_Folders::owns_lock( $folder ) ) {
					$result = $this->error( 'transaction_failed', 503 );
				}
			}
			if ( is_wp_error( $result ) ) {
				$wpdb->query( 'ROLLBACK' );
				$this->discard_rolled_back_cache();
			} else {
				if ( self::$writing ) {
					// WordPress 7.2 sets the written page in the object cache even
					// while additions are suspended; drop it so a persistent cache
					// never serves state this transaction has not committed.
					$written = $delivery ? $result->get_data()['current']['post_id'] : (int) $result->get_data()['post_id'];
					wp_cache_delete( $written, 'posts' );
					wp_cache_delete( $written, 'post_meta' );
				}
				// If the connection was lost, wpdb sent COMMIT again on a new one,
				// where it succeeds without committing anything. Only a stored
				// receipt says this command was applied.
				$check = self::$writing || ( $delivery && 'observe' !== $action );
				$key   = $delivery ? $this->delivery_key( $params ) : $this->receipt_key( $params );
				if ( false === $wpdb->query( 'COMMIT' ) || ( $check && ! is_array( $this->record( $key ) ) ) ) {
					$wpdb->query( 'ROLLBACK' );
					$this->discard_rolled_back_cache();
					return $this->error( 'transaction_failed', 503 );
				}
				if ( self::$writing ) {
					// Another request may have cached the old page, or a page
					// cache rendered it, since the write purged them.
					clean_post_cache( $written );
					if ( $report ) {
						$this->plugin->reporter->schedule_drain_now();
					}
				}
			}
			return $result;
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			$this->discard_rolled_back_cache();
			throw $error;
		} finally {
			self::$writing = false;
			self::$target  = 0;
			wp_suspend_cache_addition( $was_suspended );
		}
	}

	/**
	 * Releases advisory locks this request holds.
	 *
	 * @param string[] $locks Lock names.
	 * @return void
	 */
	private function release_locks( array $locks ) {
		global $wpdb;
		foreach ( $locks as $lock ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Identifies the database session, which a reconnect replaces.
	 *
	 * @return string
	 */
	private function connection_id() {
		global $wpdb;
		return (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	}

	/**
	 * Names the option that holds a command's receipt.
	 *
	 * @param array $params Signed fields.
	 * @return string
	 */
	private function receipt_key( array $params ) {
		return 'citecue_command_' . hash( 'sha256', wp_json_encode( array( $params['operation_id'], $params['command_id'] ) ) );
	}

	/**
	 * Reads a receipt or binding from its row. The options cache can be older
	 * than the lock this command waited for.
	 *
	 * @param string $key Option name.
	 * @return mixed Null when there is none.
	 */
	private function record( $key ) {
		global $wpdb;
		return maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ) );
	}

	/**
	 * Stores a record that must not exist yet. Not add_option(): it trusts the
	 * options cache, then overwrites a row it did not expect.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Value.
	 * @return bool False when the record already exists or could not be stored.
	 */
	private function claim( $key, $value ) {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, maybe_serialize( $value ) ) );
	}

	/**
	 * Reads a post from its row and forgets the cached copy and its meta. Not
	 * clean_post_cache(): page caches purge on the hook it fires.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $lock    Whether to lock the row for the open transaction.
	 * @return WP_Post|null Null when it is gone.
	 */
	private function fresh_post( $post_id, $lock = false ) {
		global $wpdb;
		$row = $lock
			? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $post_id ) )
			: $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
		return $row ? new WP_Post( sanitize_post( $row, 'raw' ) ) : null;
	}

	/**
	 * Reads the stored settings row the way the plugin would, defaults merged.
	 *
	 * @param string|null $stored Raw option_value, straight from the row.
	 * @return array
	 */
	private function settings_row( $stored ) {
		$current = maybe_unserialize( $stored );
		return wp_parse_args( is_array( $current ) ? $current : array(), Citecue_Settings::defaults() );
	}

	/**
	 * Whether the credential this request authenticated with still carries
	 * content-push consent in the stored row. Read before the locked values
	 * replace the plugin's own, so the comparison is against what signed.
	 *
	 * @param array $current Settings read from the row.
	 * @return bool
	 */
	private function consented( array $current ) {
		$authenticated_secret = (string) $this->plugin->settings->get( 'ingest_secret' );
		return ! empty( $current['ingest_enabled'] ) && '' !== $authenticated_secret && hash_equals( $authenticated_secret, (string) $current['ingest_secret'] );
	}

	/**
	 * Drops caches a rolled-back command may have filled with rows that no
	 * longer exist. Only a command that began writing can have done so: an
	 * ordinary conflict is a pure read, and flushing a persistent object cache
	 * for one would charge the whole site for every retry.
	 *
	 * @return void
	 */
	private function discard_rolled_back_cache() {
		if ( self::$writing ) {
			wp_cache_flush();
		}
	}

	/**
	 * Applies a command while holding its external-ID lock, and the
	 * transaction a write adds. An observation holds only the lock.
	 *
	 * @param array  $params     Signed fields.
	 * @param string $action     Command action.
	 * @param string $connection Database session the transaction began on; unused by an observation.
	 * @param bool   $delivery   Outer Page delivery command owns the folder lock and its receipt.
	 * @return WP_REST_Response|WP_Error
	 */
	private function apply( array $params, $action, $connection = '', $delivery = false ) {
		global $wpdb;
		$receipt_key = $this->receipt_key( $params );
		ksort( $params );
		$fingerprint = hash( 'sha256', wp_json_encode( $params ) );
		$receipt     = 'observe' === $action ? null : $this->record( $receipt_key );
		if ( $delivery && is_array( $receipt ) ) {
			return $this->error( 'command_conflict' );
		}
		if ( is_array( $receipt ) ) {
			return $receipt['fingerprint'] === $fingerprint ? new WP_REST_Response( $receipt['data'], $receipt['status'] ) : $this->error( 'command_conflict' );
		}
		$binding_key = 'citecue_operation_' . hash( 'sha256', $params['operation_id'] );
		$binding     = $this->record( $binding_key );
		if ( is_array( $binding ) && $binding['external_id'] !== $params['external_id'] ) {
			return $this->error( 'operation_conflict' );
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_citecue_external_id' AND meta_value = %s", $params['external_id'] ) );
		if ( count( array_unique( $ids ) ) > 1 ) {
			return $this->error( 'external_id_conflict' );
		}
		$post_id = $ids ? (int) $ids[0] : 0;
		$managed = null;
		if ( is_array( $binding ) && ( ! $post_id || $post_id !== $binding['post_id'] ) ) {
			return $this->error( 'publication_deleted', 410 );
		}
		if ( $post_id ) {
			$post    = $this->fresh_post( $post_id, 'observe' !== $action );
			$managed = get_post_meta( $post_id, '_citecue_managed', true );
			if ( ! $post || ! is_array( $managed ) || $managed['operation_id'] !== $params['operation_id'] || 'page' !== $post->post_type ) {
				return $this->error( 'operation_conflict' );
			}
		}
		if ( 'observe' === $action ) {
			return $post_id ? rest_ensure_response( $this->observation( $post, $params, $managed ) ) : $this->error( 'publication_absent', 404 );
		}
		if ( $post_id && 'trash' === $post->post_status ) {
			return $this->error( 'trashed', 410 );
		}
		if ( $post_id && ( $managed['managed_revision'] !== $params['expected_revision'] || ! self::owns( $post, $managed ) ) ) {
			return $this->error( 'revision_conflict' );
		}
		if ( ! $post_id && ( null !== $params['expected_revision'] || 'undo' === $action ) ) {
			return $this->error( 'publication_absent', 404 );
		}
		if ( $post_id && $params['managed_revision'] === $params['expected_revision'] ) {
			return $this->error( 'revision_conflict' );
		}
		$revision_key = 'citecue_revision_' . hash( 'sha256', wp_json_encode( array( $params['operation_id'], $params['managed_revision'] ) ) );
		if ( ! $this->claim( $revision_key, $params['command_id'] ) ) {
			return $this->error( 'revision_conflict' );
		}
		self::$writing = true;
		self::$target  = $post_id;
		$created       = ! $post_id;
		if ( 'undo' === $action ) {
			$this->plugin->reporter->suspend();
			try {
				$result = wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'draft',
					),
					true
				);
			} finally {
				$this->plugin->reporter->resume();
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} else {
			if ( ! isset( $params['type'] ) || 'page' !== $params['type'] ) {
				return $this->error( 'page_required', 400 );
			}
			$body = $params;
			foreach ( array( 'operation_id', 'command_id', 'expected_revision', 'managed_revision', 'action' ) as $key ) {
				unset( $body[ $key ] );
			}
			$request = new WP_REST_Request( 'POST' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
			$result = $delivery ? $this->ingest->write_legacy_content( $body, $post_id ) : $this->ingest->handle_content( $request );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$post_id = $result->get_data()['post_id'];
		}
		$post = $this->fresh_post( $post_id );
		if ( ! $post ) {
			return $this->error( 'transaction_failed', 503 );
		}
		$managed = array(
			'operation_id'     => $params['operation_id'],
			'command_id'       => $params['command_id'],
			'managed_revision' => $params['managed_revision'],
			'ownership_valid'  => true,
			'fingerprint'      => self::post_fingerprint( $post ),
		);
		if ( ! $binding && ! $this->claim(
			$binding_key,
			array(
				'external_id' => $params['external_id'],
				'post_id'     => $post_id,
			)
		) ) {
			return $this->error( 'operation_conflict' );
		}
		update_post_meta( $post_id, '_citecue_managed', $managed );
		// A filter or a failed query can refuse the record. Without it the page
		// could never be observed or undone, so nothing may be committed.
		wp_cache_delete( $post_id, 'post_meta' );
		if ( get_post_meta( $post_id, '_citecue_managed', true ) !== $managed ) {
			return $this->error( 'transaction_failed', 503 );
		}
		$this->plugin->reporter->after_push( $post_id );
		$data   = array_merge(
			$this->observation( $post, $params, $managed ),
			array(
				'created' => $created,
				'updated' => ! $created,
			)
		);
		$status = $created ? 201 : 200;
		// On a replaced connection the earlier steps are gone, and a receipt
		// would be stored at once and answer every retry with a success.
		if ( $this->connection_id() !== $connection ) {
			return $this->error( 'transaction_failed', 503 );
		}
		if ( ! $delivery && ! $this->claim(
			$receipt_key,
			array(
				'fingerprint' => $fingerprint,
				'data'        => $data,
				'status'      => $status,
			)
		) ) {
			return $this->error( 'command_conflict' );
		}
		return new WP_REST_Response( $data, $status );
	}

	/**
	 * Hashes the stored identity and rendered source, including visibility.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function post_fingerprint( $post ) {
		return hash( 'sha256', wp_json_encode( array( $post->post_content, $post->post_title, $post->post_excerpt, $post->post_status, $post->post_name, $post->post_password ) ) );
	}

	/**
	 * Whether CiteCue still owns the page: no owner save revoked it, and the page
	 * is what the last command stored. Observations, status reports and the public
	 * marker all ask here, so they cannot disagree.
	 *
	 * @param WP_Post $post    Post.
	 * @param array   $managed Ownership fields.
	 * @return bool
	 */
	public static function owns( $post, array $managed ) {
		return ! empty( $managed['ownership_valid'] ) && self::post_fingerprint( $post ) === $managed['fingerprint'];
	}

	/**
	 * Describes current destination state, never public-delivery evidence.
	 *
	 * @param WP_Post $post    Post, as stored.
	 * @param array   $params  Command fields.
	 * @param array   $managed Ownership fields.
	 * @return array
	 */
	private function observation( $post, $params, $managed ) {
		return array(
			'external_id'      => $params['external_id'],
			'operation_id'     => $managed['operation_id'],
			'command_id'       => $params['command_id'],
			'managed_revision' => $managed['managed_revision'],
			'ownership_valid'  => self::owns( $post, $managed ),
			'post_id'          => $post->ID,
			'status'           => get_post_status( $post ),
			'permalink'        => Citecue_Page_Folders::reported_permalink( $post ),
			'edit_link'        => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
			'seq'              => $this->plugin->reporter->current_seq( $post->ID ),
		);
	}

	/**
	 * Emits proof only when the owned source is actually rendered publicly.
	 *
	 * @param string $content Rendered post body.
	 * @return string
	 */
	public function render_marker( $content ) {
		$post_id = get_the_ID();
		$managed = get_post_meta( $post_id, '_citecue_managed', true );
		if ( ! is_singular() || ! in_the_loop() || is_preview() || is_user_logged_in() || post_password_required( $post_id ) || 'publish' !== get_post_status( $post_id ) || ! is_array( $managed ) || ! self::owns( get_post( $post_id ), $managed ) ) {
			return $content;
		}
		return $content . "\n" . '<!-- citecue-publication:' . $managed['operation_id'] . ':' . $managed['managed_revision'] . ':' . $post_id . ' -->';
	}
}
