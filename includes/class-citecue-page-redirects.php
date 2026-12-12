<?php
/**
 * Durable historical addresses shared by local and delivery redirects.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Resolves historical paths against the current published page. */
class Citecue_Page_Redirects {
	/**
	 * Records history within the caller's move transaction.
	 *
	 * @param int    $post_id Page ID.
	 * @param string $previous_permalink Former address.
	 * @param string $permalink New address.
	 * @return true|WP_Error
	 */
	public static function record( $post_id, $previous_permalink, $permalink ) {
		$old = self::history_path( $previous_permalink );
		$new = self::history_path( $permalink );
		if ( '' !== $new ) {
			$key = self::key( $new );
			if ( metadata_exists( 'post', $post_id, $key ) && ! delete_post_meta( $post_id, $key ) ) {
				return new WP_Error( 'citecue_move_storage', __( 'Could not save page redirect history.', 'citecue-ai-auto-fix' ) );
			}
		}
		if ( '' !== $old && $old !== $new ) {
			$key = self::key( $old );
			if ( get_post_meta( $post_id, $key, true ) !== $old && ! update_post_meta( $post_id, $key, $old ) ) {
				return new WP_Error( 'citecue_move_storage', __( 'Could not save page redirect history.', 'citecue-ai-auto-fix' ) );
			}
		}
		return true;
	}

	/**
	 * Lock the old address before moving. Even a trashed Page can still hold
	 * redirect history. A read failure cannot prove a placement conflict.
	 *
	 * @param int         $post_id   Page being moved.
	 * @param string|null $permalink Old Page address.
	 * @return bool|null True for another owner, null on storage failure.
	 */
	public static function has_other_owner( $post_id, $permalink ) {
		global $wpdb;
		$path = self::history_path( $permalink );
		if ( '' === $path ) {
			return false;
		}
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id <> %d LIMIT 1 FOR UPDATE", self::key( $path ), $post_id ) );
		return $wpdb->last_error ? null : null !== $owner;
	}

	/**
	 * Check the persisted paths before the move receipt can commit. A metadata
	 * filter can report success without writing, or another owner can conflict.
	 *
	 * @param array $before Original Page snapshot.
	 * @param array $after  Moved Page snapshot.
	 * @return bool
	 */
	public static function complete( $before, $after ) {
		$old      = self::history_path( $before['permalink'] );
		$target   = self::history_path( $after['permalink'] );
		$expected = array_diff( array_merge( $before['redirect_paths'], array( $old ) ), array( '', $target ) );
		return ! in_array( $target, $after['redirect_paths'], true ) && ! array_diff( $expected, $after['redirect_paths'] );
	}

	/**
	 * Restore only unclaimed metadata from the immutable receipt of this move.
	 * The caller holds the Page lock and verifies the entire snapshot again.
	 *
	 * @param int      $post_id Destination Page.
	 * @param string[] $paths Missing paths.
	 * @return bool Whether a repair was attempted.
	 */
	public static function restore_missing( $post_id, $paths ) {
		global $wpdb;
		if ( ! $paths ) {
			return false;
		}
		foreach ( $paths as $path ) {
			$owner = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1 FOR UPDATE", self::key( $path ) ) );
			if ( null !== $owner || $wpdb->last_error ) {
				return false;
			}
		}
		foreach ( $paths as $path ) {
			add_post_meta( $post_id, self::key( $path ), $path, true );
		}
		return true;
	}

	/**
	 * Returns only paths that the redirect lookup can uniquely associate
	 * with this page. A duplicate owner cannot prove a working redirect.
	 *
	 * @param int $post_id Destination page.
	 * @return string[] Historical paths.
	 */
	public static function paths( $post_id ) {
		global $wpdb;
		$paths = array();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
				WHERE m.post_id = %d AND m.meta_key LIKE %s
				AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} other
				WHERE other.meta_key = m.meta_key AND other.meta_id <> m.meta_id)",
				$post_id,
				$wpdb->esc_like( '_citecue_move_path_' ) . '%'
			)
		);
		foreach ( $rows as $row ) {
			if ( self::key( $row->meta_value ) === $row->meta_key ) {
				$paths[] = $row->meta_value;
			}
		}
		sort( $paths, SORT_STRING );
		return $paths;
	}

	/**
	 * A bounded, indexed metadata key for one historical path.
	 *
	 * @param string $path Site path.
	 * @return string
	 */
	private static function key( $path ) {
		return '_citecue_move_path_' . hash( 'sha256', $path );
	}

	/**
	 * Validates absolute home-origin URLs without trusting the Host header.
	 *
	 * @param string $url Candidate URL.
	 * @return array|false
	 */
	private static function parts( $url ) {
		if ( ! is_string( $url ) || preg_match( '/%(?![0-9a-f]{2})/i', $url ) || preg_match( '/[\x00-\x20\x7f\\\\]|%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || empty( $home['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
			return false;
		}
		$port      = isset( $parts['port'] ) ? $parts['port'] : ( 'https' === strtolower( $parts['scheme'] ) ? 443 : 80 );
		$home_port = isset( $home['port'] ) ? $home['port'] : ( 'https' === strtolower( $home['scheme'] ) ? 443 : 80 );
		if ( $port !== $home_port ) {
			return false;
		}
		return $parts;
	}

	/**
	 * Returns a non-root historical path, including any install prefix.
	 *
	 * @param string $url Absolute address.
	 * @return string
	 */
	private static function history_path( $url ) {
		$parts = self::parts( $url );
		if ( false === $parts ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';
		$root = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		return '' === $path || $path === $root ? '' : $path;
	}

	/**
	 * Whether a redirect may replace WordPress's missing-page response.
	 *
	 * @return bool
	 */
	public static function eligible() {
		return is_404() && ! is_admin() && ! is_feed() && ! is_preview()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& isset( $_SERVER['REQUEST_METHOD'] ) && in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true );
	}

	/**
	 * Reads the exact request URI, retaining duplicate and encoded query values.
	 *
	 * @return string
	 */
	private static function request_uri() {
		// Validate instead of text sanitization, which destroys percent encoding.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return preg_match( '/[\x00-\x20\x7f\\\\]|%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i', $uri ) || '/' !== substr( $uri, 0, 1 ) || '//' === substr( $uri, 0, 2 ) ? '' : $uri;
	}

	/**
	 * Validates a redirect and appends the original query verbatim.
	 *
	 * @param string $url Destination.
	 * @return string Safe target, or empty string.
	 */
	public static function target( $url ) {
		$parts = self::parts( $url );
		$uri   = self::request_uri();
		if ( false === $parts || '' === $uri || 'https' !== strtolower( $parts['scheme'] ) || 'https' !== wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) {
			return '';
		}
		$request = explode( '?', $uri, 2 );
		$path    = isset( $parts['path'] ) ? $parts['path'] : '/';
		if ( untrailingslashit( $path ) === untrailingslashit( $request[0] ) ) {
			return '';
		}
		if ( isset( $request[1] ) && '' !== $request[1] ) {
			$url .= ( isset( $parts['query'] ) ? '&' : '?' ) . $request[1];
		}
		return $url;
	}

	/**
	 * One indexed lookup, verifying the original path before trusting a hash.
	 *
	 * @return array{known:bool,target:string}
	 */
	public static function lookup() {
		$result = array(
			'known'  => false,
			'target' => '',
		);
		if ( ! self::eligible() ) {
			return $result;
		}
		$uri  = self::request_uri();
		$path = untrailingslashit( explode( '?', $uri, 2 )[0] );
		if ( '' === $path ) {
			return $result;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- request-specific authoritative history, indexed by metadata key.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::key( $path ) ) );
		if ( ! is_array( $rows ) ) {
			return array(
				'known'  => true,
				'target' => '',
			);
		}
		$ids = array();
		foreach ( $rows as $row ) {
			if ( $path === $row->meta_value ) {
				$ids[ (int) $row->post_id ] = true;
			}
		}
		$result['known'] = ! empty( $ids );
		if ( 1 === count( $ids ) ) {
			$post = get_post( key( $ids ) );
			if ( $post && 'page' === $post->post_type && 'publish' === $post->post_status ) {
				$result['target'] = self::target( get_permalink( $post ) );
			}
		}
		return $result;
	}
}
