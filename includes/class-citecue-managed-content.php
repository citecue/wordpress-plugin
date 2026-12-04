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
		if ( self::$writing || isset( self::$owner_locks[ $post_id ] ) ) {
			return;
		}
		$managed = get_post_meta( $post_id, '_citecue_managed', true );
		if ( ! is_array( $managed ) ) {
			return;
		}
		$lock = self::lock_name( get_post_meta( $post_id, '_citecue_external_id', true ) );
		if ( self::$legacy_lock !== $lock ) {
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
		global $wpdb;
		foreach ( array( 'external_id', 'operation_id', 'command_id' ) as $key ) {
			if ( ! isset( $params[ $key ] ) || ! $this->token( $params[ $key ] ) ) {
				return $this->error( 'invalid_operation', 400 );
			}
		}
		$action = isset( $params['action'] ) ? $params['action'] : 'upsert';
		if ( ! in_array( $action, array( 'upsert', 'undo', 'observe' ), true ) || ! empty( $params['force'] ) ) {
			return $this->error( 'invalid_operation', 400 );
		}
		if ( 'observe' !== $action && ( ! isset( $params['managed_revision'] ) || ! $this->token( $params['managed_revision'] ) || ! array_key_exists( 'expected_revision', $params ) || ( null !== $params['expected_revision'] && ! $this->token( $params['expected_revision'] ) ) ) ) {
			return $this->error( 'invalid_revision', 400 );
		}
		$lock = self::lock_name( $params['external_id'] );
		if ( true !== self::acquire_lock( $lock, 5 ) ) {
			return $this->error( 'publication_busy', 503 );
		}
		if ( 'observe' === $action ) {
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
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		// Fail closed if tables cannot roll back a post and its command receipt.
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( 'InnoDB' !== $engine ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				return $this->error( 'transactional_storage_required', 503 );
			}
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			return $this->error( 'transaction_failed', 503 );
		}
		try {
			// Lock the settings row in shared mode. Admin updates require the
			// exclusive row lock; independent publications can proceed together.
			$current = $this->settings_row( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LOCK IN SHARE MODE", Citecue_Settings::OPTION ) ) );
			if ( ! $this->consented( $current ) ) {
				$wpdb->query( 'ROLLBACK' );
				return $this->error( 'ingest_disabled', 403 );
			}
			$this->plugin->settings->use_locked_values( $current );
			$result = $this->apply( $params, $action );
			if ( is_wp_error( $result ) ) {
				$wpdb->query( 'ROLLBACK' );
				$this->discard_rolled_back_cache();
			} else {
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					$wpdb->query( 'ROLLBACK' );
					$this->discard_rolled_back_cache();
					return $this->error( 'transaction_failed', 503 );
				}
			}
			return $result;
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			$this->discard_rolled_back_cache();
			throw $error;
		} finally {
			self::$writing = false;
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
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
	 * @param array  $params Signed fields.
	 * @param string $action Command action.
	 * @return WP_REST_Response|WP_Error
	 */
	private function apply( array $params, $action ) {
		global $wpdb;
		$receipt_key = 'citecue_command_' . hash( 'sha256', wp_json_encode( array( $params['operation_id'], $params['command_id'] ) ) );
		ksort( $params );
		$fingerprint = hash( 'sha256', wp_json_encode( $params ) );
		$receipt     = get_option( $receipt_key );
		if ( 'observe' !== $action && is_array( $receipt ) ) {
			return $receipt['fingerprint'] === $fingerprint ? new WP_REST_Response( $receipt['data'], $receipt['status'] ) : $this->error( 'command_conflict' );
		}
		$binding_key = 'citecue_operation_' . hash( 'sha256', $params['operation_id'] );
		$binding     = get_option( $binding_key );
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
			if ( 'observe' !== $action ) {
				$wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $post_id ) );
			}
			clean_post_cache( $post_id );
			$managed = get_post_meta( $post_id, '_citecue_managed', true );
			if ( ! is_array( $managed ) || $managed['operation_id'] !== $params['operation_id'] || 'page' !== get_post_type( $post_id ) ) {
				return $this->error( 'operation_conflict' );
			}
		}
		if ( 'observe' === $action ) {
			return $post_id ? rest_ensure_response( $this->observation( $post_id, $params, $managed ) ) : $this->error( 'publication_absent', 404 );
		}
		if ( $post_id && 'trash' === get_post_status( $post_id ) ) {
			return $this->error( 'trashed', 410 );
		}
		if ( $post_id && ( empty( $managed['ownership_valid'] ) || $managed['managed_revision'] !== $params['expected_revision'] || $managed['fingerprint'] !== $this->post_fingerprint( $post_id ) ) ) {
			return $this->error( 'revision_conflict' );
		}
		if ( ! $post_id && ( null !== $params['expected_revision'] || 'undo' === $action ) ) {
			return $this->error( 'publication_absent', 404 );
		}
		if ( $post_id && $params['managed_revision'] === $params['expected_revision'] ) {
			return $this->error( 'revision_conflict' );
		}
		$revision_key = 'citecue_revision_' . hash( 'sha256', wp_json_encode( array( $params['operation_id'], $params['managed_revision'] ) ) );
		if ( ! add_option( $revision_key, $params['command_id'], '', false ) ) {
			return $this->error( 'revision_conflict' );
		}
		self::$writing = true;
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
			$result = $this->ingest->handle_content( $request );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$post_id = $result->get_data()['post_id'];
		}
		$managed = array(
			'operation_id'     => $params['operation_id'],
			'command_id'       => $params['command_id'],
			'managed_revision' => $params['managed_revision'],
			'ownership_valid'  => true,
			'fingerprint'      => $this->post_fingerprint( $post_id ),
		);
		if ( ! $binding && ! add_option(
			$binding_key,
			array(
				'external_id' => $params['external_id'],
				'post_id'     => $post_id,
			),
			'',
			false
		) ) {
			return $this->error( 'operation_conflict' );
		}
		update_post_meta( $post_id, '_citecue_managed', $managed );
		$this->plugin->reporter->after_push( $post_id );
		$data   = array_merge(
			$this->observation( $post_id, $params, $managed ),
			array(
				'created' => $created,
				'updated' => ! $created,
			)
		);
		$status = $created ? 201 : 200;
		if ( ! add_option(
			$receipt_key,
			array(
				'fingerprint' => $fingerprint,
				'data'        => $data,
				'status'      => $status,
			),
			'',
			false
		) ) {
			return $this->error( 'command_conflict' );
		}
		return new WP_REST_Response( $data, $status );
	}

	/**
	 * Hashes the stored identity and rendered source, including visibility.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function post_fingerprint( $post_id ) {
		$post = get_post( $post_id );
		return hash( 'sha256', wp_json_encode( array( $post->post_content, $post->post_title, $post->post_excerpt, $post->post_status, $post->post_name, $post->post_password ) ) );
	}

	/**
	 * Describes current destination state, never public-delivery evidence.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $params Command fields.
	 * @param array $managed Ownership fields.
	 * @return array
	 */
	private function observation( $post_id, $params, $managed ) {
		return array(
			'external_id'      => $params['external_id'],
			'operation_id'     => $managed['operation_id'],
			'command_id'       => $params['command_id'],
			'managed_revision' => $managed['managed_revision'],
			'ownership_valid'  => ! empty( $managed['ownership_valid'] ) && $managed['fingerprint'] === $this->post_fingerprint( $post_id ),
			'post_id'          => $post_id,
			'status'           => get_post_status( $post_id ),
			'permalink'        => get_permalink( $post_id ),
			'edit_link'        => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
			'seq'              => $this->plugin->reporter->current_seq( $post_id ),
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
		if ( ! is_singular() || ! in_the_loop() || is_preview() || is_user_logged_in() || post_password_required( $post_id ) || 'publish' !== get_post_status( $post_id ) || ! is_array( $managed ) || empty( $managed['ownership_valid'] ) || $managed['fingerprint'] !== $this->post_fingerprint( $post_id ) ) {
			return $content;
		}
		return $content . "\n" . '<!-- citecue-publication:' . $managed['operation_id'] . ':' . $managed['managed_revision'] . ':' . $post_id . ' -->';
	}
}
