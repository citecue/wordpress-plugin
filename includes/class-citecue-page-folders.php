<?php
/**
 * Page folders: the parent pages a pushed answer page lives under, and the
 * slug check CiteCue runs before it mints a URL in a folder.
 *
 * A folder is an ordinary WordPress page hierarchy (`/resources/<slug>/`).
 * Missing levels are created as draft pages, out of menus. The deepest level
 * created holds the folder index block, and the folder index lifecycle
 * publishes it once it has something to list; the levels above it stay
 * drafts. An existing page at a folder path is used as it is and never edited.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Folder resolution, conflict detection and slug uniqueness.
 */
class Citecue_Page_Folders {

	/**
	 * Holder tokens for this request.
	 *
	 * @var array
	 */
	private static $holders = array();

	/**
	 * Splits a folder path into validated segments.
	 *
	 * @param mixed $path Bare segments joined by "/" (`resources/guides`), or empty.
	 * @return string[]|null Segments, or null when one is not a clean slug.
	 */
	public static function segments( $path ) {
		$path = trim( (string) $path, '/' );
		if ( '' === $path ) {
			return array();
		}
		$segments = explode( '/', $path );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || sanitize_title( $segment ) !== $segment ) {
				return null;
			}
		}
		return $segments;
	}

	/**
	 * Resolves a folder path as far as pages exist, without writing anything.
	 *
	 * @param string[] $segments Validated segments.
	 * @return array{parent_id:int, existing:int, missing:string[]} The deepest existing page's id (0 for the top level), how many leading levels exist, and the segments still to create.
	 */
	private static function resolve( array $segments ) {
		$parent_id = 0;
		$existing  = 0;
		$path      = array();
		foreach ( $segments as $segment ) {
			$path[] = $segment;
			$page   = get_page_by_path( implode( '/', $path ), OBJECT, 'page' );
			if ( ! $page ) {
				break;
			}
			$parent_id = (int) $page->ID;
			++$existing;
		}
		return array(
			'parent_id' => $parent_id,
			'existing'  => $existing,
			'missing'   => array_slice( $segments, $existing ),
		);
	}

	/**
	 * The path of a URL on this site, without slashes at either end.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function site_path( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$path = trim( $path, '/' );
		if ( '' !== $home && 0 === strpos( $path . '/', $home . '/' ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		return $path;
	}

	/**
	 * Whether a path that holds no page resolves to other content: a post, a
	 * term archive, a custom post type archive or one of its singles.
	 *
	 * @param string $path Full path from the site root (`resources`).
	 * @return bool
	 */
	public static function path_used_by_other_content( $path ) {
		$path = trim( (string) $path, '/' );
		if ( '' === $path ) {
			return false;
		}

		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( in_array( $name, array( 'page', 'attachment' ), true ) ) {
				continue;
			}
			$types[] = $name;

			$slug = '';
			if ( ! empty( $type->rewrite ) && is_array( $type->rewrite ) && ! empty( $type->rewrite['slug'] ) ) {
				$slug = trim( (string) $type->rewrite['slug'], '/' );
			} elseif ( ! empty( $type->rewrite ) ) {
				$slug = $name;
			}
			if ( '' === $slug || 'post' === $name ) {
				continue;
			}
			// Archive: /<slug>/ (or the string has_archive names).
			if ( $type->has_archive ) {
				$archive = is_string( $type->has_archive ) ? trim( $type->has_archive, '/' ) : $slug;
				if ( $path === $archive ) {
					return true;
				}
			}
			// Single: /<slug>/<post>/.
			if ( 0 === strpos( $path, $slug . '/' ) ) {
				$found = get_page_by_path( substr( $path, strlen( $slug ) + 1 ), OBJECT, $name );
				if ( $found ) {
					return true;
				}
			}
		}

		if ( $types && get_page_by_path( $path, OBJECT, $types ) ) {
			return true;
		}

		// Term archives: a term whose archive URL is this path.
		$last = substr( $path, (int) strrpos( '/' . $path, '/' ) );
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'slug'       => $last,
					'hide_empty' => false,
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) && self::site_path( $link ) === $path ) {
					return true;
				}
			}
		}

		// Whatever else the rewrite rules send there (posts under a custom
		// permalink structure, other plugins' routes).
		$id = url_to_postid( home_url( '/' . $path . '/' ) );
		if ( $id > 0 && 'page' !== get_post_type( $id ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether a trashed page was holding this slug under the parent. WordPress
	 * renames a trashed page's slug, then gives it back on restore, so a
	 * trashed holder would collide with a new page.
	 *
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent page ID.
	 * @return bool
	 */
	private static function trash_holds( $slug, $parent_id ) {
		$found = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'trash',
				'post_parent'    => (int) $parent_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_wp_desired_post_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return ! empty( $found );
	}

	/**
	 * The slug a new page would get under a parent, computed as if it were
	 * published: wp_unique_post_slug() skips the check for a draft, but the
	 * page will not stay one.
	 *
	 * @param string $slug      Requested slug.
	 * @param int    $parent_id Parent page ID (0 for the top level).
	 * @param int    $exclude_id Existing page to exclude.
	 * @return string
	 */
	public static function unique_slug( $slug, $parent_id, $exclude_id = 0 ) {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return $slug;
		}
		$candidate = $slug;
		for ( $n = 2; $n < 200; $n++ ) {
			$unique = wp_unique_post_slug( $candidate, $exclude_id, 'publish', 'page', (int) $parent_id );
			if ( $unique === $candidate && ! self::trash_holds( $candidate, $parent_id ) ) {
				return $candidate;
			}
			$candidate = $slug . '-' . $n;
		}
		return $candidate;
	}

	/**
	 * Whether the first segment of a folder path is a URL prefix that WordPress
	 * already routes to something other than pages: the post permalink front,
	 * the category and tag bases, and any public post type's or taxonomy's
	 * rewrite slug. A page under it can be shadowed by, or shadow, that content.
	 *
	 * @param string $first First segment of the folder path.
	 * @return bool
	 */
	private static function is_reserved_prefix( $first ) {
		global $wp_rewrite;
		$first_of = static function ( $slug ) {
			$slug  = trim( (string) $slug, '/' );
			$parts = explode( '/', $slug );
			return (string) $parts[0];
		};

		$reserved = array();
		if ( $wp_rewrite && $wp_rewrite->using_permalinks() ) {
			$reserved[] = $first_of( $wp_rewrite->front );
		}
		$reserved[] = $first_of( get_option( 'category_base' ) ? get_option( 'category_base' ) : 'category' );
		$reserved[] = $first_of( get_option( 'tag_base' ) ? get_option( 'tag_base' ) : 'tag' );

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( in_array( $name, array( 'page', 'attachment', 'post' ), true ) || empty( $type->rewrite ) ) {
				continue;
			}
			$reserved[] = $first_of( is_array( $type->rewrite ) && ! empty( $type->rewrite['slug'] ) ? $type->rewrite['slug'] : $name );
			if ( is_string( $type->has_archive ) ) {
				$reserved[] = $first_of( $type->has_archive );
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $name => $taxonomy ) {
			if ( empty( $taxonomy->rewrite ) ) {
				continue;
			}
			$reserved[] = $first_of( is_array( $taxonomy->rewrite ) && ! empty( $taxonomy->rewrite['slug'] ) ? $taxonomy->rewrite['slug'] : $name );
		}

		return in_array( $first, array_filter( $reserved, 'strlen' ), true );
	}

	/**
	 * The non-page post the rewrite rules would serve at a path, ignoring the
	 * verbose page rule: with a structure that starts with %postname% or
	 * %category%, WordPress tries the page rule first, so url_to_postid() reports
	 * nothing for a path where a new page would silently take over from a post.
	 *
	 * @param string $path Path from the site root, no slashes at either end.
	 * @return int Post ID, or 0.
	 */
	private static function other_post_at( $path ) {
		$id = (int) url_to_postid( home_url( '/' . $path . '/' ) );
		if ( $id > 0 && 'page' !== get_post_type( $id ) ) {
			return $id;
		}
		// A structure whose verbose page rule comes first has no post rule to
		// match; ask the posts that carry the slug where their permalinks put them.
		$slug  = (string) substr( $path, (int) strrpos( '/' . $path, '/' ) );
		$found = get_posts(
			array(
				'name'           => $slug,
				'post_type'      => array_diff( get_post_types( array( 'public' => true ) ), array( 'page', 'attachment' ) ),
				'post_status'    => array( 'publish', 'private', 'future' ),
				'fields'         => 'ids',
				'posts_per_page' => 20,
				'no_found_rows'  => true,
			)
		);
		foreach ( $found as $candidate ) {
			if ( self::site_path( get_permalink( $candidate ) ) === $path ) {
				return (int) $candidate;
			}
		}
		return 0;
	}

	/**
	 * Takes the folder lock, waiting briefly for another request that holds it.
	 * A lock older than 30 seconds belongs to a request that died, and is taken over.
	 *
	 * @param mixed $path Folder path; the lock is on its first segment, the level every path under it shares.
	 * @return string|false The lock's option name, or false when it stayed held.
	 */
	public static function acquire_lock( $path ) {
		global $wpdb;
		$segments = explode( '/', trim( (string) $path, '/' ) );
		$name     = 'citecue_folder_lock_' . md5( $segments[0] );
		$value    = time() . ':' . wp_generate_uuid4();
		for ( $try = 0; $try < 10; $try++ ) {
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null !== $held && time() - (int) $held > 30 ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );
			}
			if ( 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) ) ) {
				self::$holders[ $name ] = $value;
				wp_cache_delete( $name, 'options' );
				return $name;
			}
			usleep( 200000 );
		}
		return false;
	}

	/**
	 * Checks ownership directly against the database.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public static function owns_lock( $name ) {
		global $wpdb;
		return isset( self::$holders[ $name ] ) && self::$holders[ $name ] === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE", $name ) );
	}

	/**
	 * Releases only our own holder, never a replacement.
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	public static function release_lock( $name ) {
		global $wpdb;
		if ( isset( self::$holders[ $name ] ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, self::$holders[ $name ] ) );
			unset( self::$holders[ $name ] );
			wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * Checks a folder and slug without writing anything.
	 *
	 * @param mixed  $parent_path Folder path (`resources`, `resources/guides`).
	 * @param string $slug        Requested slug.
	 * @param int    $exclude_id  Existing page to exclude.
	 * @return array|WP_Error `{ parent_id, missing, slug }`; WP_Error `citecue_folder_conflict` (409) or `citecue_bad_parent_path` (400).
	 */
	public static function plan( $parent_path, $slug, $exclude_id = 0 ) {
		$segments = self::segments( $parent_path );
		if ( null === $segments ) {
			return new WP_Error( 'citecue_bad_parent_path', __( 'parent_path must be bare slug segments, such as resources or resources/guides.', 'citecue-ai-auto-fix' ), array( 'status' => 400 ) );
		}

		if ( $segments && self::is_reserved_prefix( $segments[0] ) ) {
			return new WP_Error( 'citecue_folder_conflict', __( 'This folder path is already used by other content on the site.', 'citecue-ai-auto-fix' ), array( 'status' => 409 ) );
		}

		$resolved = self::resolve( $segments );
		$path     = array_slice( $segments, 0, $resolved['existing'] );
		foreach ( $resolved['missing'] as $segment ) {
			$path[] = $segment;
			if ( self::path_used_by_other_content( implode( '/', $path ) ) ) {
				return new WP_Error( 'citecue_folder_conflict', __( 'This folder path is already used by other content on the site.', 'citecue-ai-auto-fix' ), array( 'status' => 409 ) );
			}
		}

		$slug = sanitize_title( (string) $slug );
		if ( $resolved['missing'] ) {
			// A missing parent has no children. Moves must still obey the
			// publish-time feed, embed and pagination rules, including drafts.
			// An impossible parent avoids unrelated root-level collisions.
			$unique = $exclude_id ? self::unique_slug( $slug, -1, $exclude_id ) : $slug;
		} else {
			$unique = self::unique_slug( $slug, $resolved['parent_id'], $exclude_id );
		}
		if ( $segments && '' !== $unique ) {
			// A post served at the child URL would be shadowed by the new page.
			$folder = implode( '/', $segments );
			for ( $n = 2; $n < 200 && self::other_post_at( $folder . '/' . $unique ) > 0; $n++ ) {
				$unique = $slug . '-' . $n;
			}
		}

		return array(
			'parent_id' => $resolved['parent_id'],
			'missing'   => $resolved['missing'],
			'slug'      => $unique,
		);
	}

	/**
	 * Creates the missing folder levels as draft pages. The deepest level it
	 * creates holds the folder index block; earlier levels stay empty.
	 *
	 * @param array $plan   Result of plan().
	 * @param int   $author Author for the folder pages.
	 * @param int[] $created Filled with the IDs of the levels this call created.
	 * @return int|WP_Error The deepest folder's page ID (0 for the top level). On an error the levels already created are removed.
	 */
	public static function create( array $plan, $author, &$created = array() ) {
		$created   = array();
		$parent_id = (int) $plan['parent_id'];
		$last      = count( $plan['missing'] ) - 1;
		foreach ( array_values( $plan['missing'] ) as $index => $segment ) {
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => ucwords( str_replace( '-', ' ', $segment ) ),
					'post_name'    => $segment,
					'post_parent'  => $parent_id,
					'post_author'  => (int) $author,
					'post_content' => $index === $last ? Citecue_Folder_Index::MARKUP : '',
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				self::remove( $created );
				$created = array();
				$id->add_data( array( 'status' => 500 ) );
				return $id;
			}
			$created[] = (int) $id;
			update_post_meta( $id, '_citecue_folder', 1 );
			$parent_id = (int) $id;
		}
		return $parent_id;
	}

	/**
	 * Deletes folder levels a request created, deepest first.
	 *
	 * @param int[] $ids Page IDs in creation order.
	 * @return void
	 */
	public static function remove( array $ids ) {
		foreach ( array_reverse( $ids ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}

	/**
	 * The permalink to report for a post. A draft or pending page has no
	 * pretty permalink yet (`?page_id=N`), so report the one it will have.
	 *
	 * @param int|WP_Post $post Post.
	 * @return string
	 */
	public static function reported_permalink( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		if ( 'page' === $post->post_type && in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			// An admin-only helper: REST pushes run without wp-admin loaded.
			if ( ! function_exists( 'get_sample_permalink' ) ) {
				require_once ABSPATH . 'wp-admin/includes/post.php';
			}
			list( $template, $name ) = get_sample_permalink( $post );
			if ( false !== strpos( $template, '%pagename%' ) && '' !== (string) $name ) {
				return str_replace( '%pagename%', $name, $template );
			}
		}
		return (string) get_permalink( $post );
	}
}
