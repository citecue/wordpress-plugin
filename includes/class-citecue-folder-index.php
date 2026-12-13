<?php
/**
 * Folder index data layer: what the index of a CiteCue folder page lists.
 *
 * One function, listed_items(), decides it. The block, the empty-404 rule and
 * the publish-once sweep all call it, so they never disagree about the list.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listed items, the current folder and the index-page option.
 */
class Citecue_Folder_Index {

	/**
	 * Block name.
	 */
	const BLOCK = 'citecue/folder-index';

	/**
	 * Content of a folder page that holds the index and nothing else.
	 */
	const MARKUP = '<!-- wp:citecue/folder-index /-->';

	/**
	 * Option: IDs of the pages CiteCue has made an index (published once).
	 *
	 * An option, not post meta: duplication plugins copy post meta.
	 */
	const OPTION_PAGES = 'citecue_index_pages';

	/**
	 * Option: IDs of the index pages deactivation drafted.
	 */
	const OPTION_PARKED = 'citecue_index_parked';

	/**
	 * Items per index page.
	 */
	const PER_PAGE = 20;

	/**
	 * The current folder for this request, once worked out.
	 *
	 * @var int|null
	 */
	private static $current = null;

	/**
	 * Forgets what this request has worked out.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$current = null;
	}

	/**
	 * The items an index lists, newest first.
	 *
	 * Every public direct child page of the folder page, plus, on the current
	 * folder only, every public CiteCue Calendar post wherever its address is.
	 * Calendar pages are children already, so they are listed once.
	 *
	 * @param int $page_id Folder page ID.
	 * @param int $offset  Items to skip.
	 * @param int $limit   Items wanted.
	 * @return array{items:WP_Post[],has_more:bool}
	 */
	public static function listed_items( $page_id, $offset = 0, $limit = self::PER_PAGE ) {
		$page_id = (int) $page_id;
		$offset  = max( 0, (int) $offset );
		$limit   = max( 1, (int) $limit );
		$fetch   = $offset + $limit + 1;

		$base = array(
			'post_status'            => 'publish',
			'has_password'           => false,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'posts_per_page'         => $fetch,
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => false,
		);

		$children = ( new WP_Query(
			array_merge(
				$base,
				array(
					'post_type'   => 'page',
					'post_parent' => $page_id,
				)
			)
		) )->posts;

		$calendar = array();
		if ( $page_id > 0 && self::current_folder() === $page_id ) {
			$calendar = ( new WP_Query(
				array_merge(
					$base,
					array(
						'post_type'  => 'post',
						'meta_key'   => '_citecue_calendar', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the index must find Calendar posts; two limited queries per render.
						'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					)
				)
			) )->posts;
		}

		$merged = array_merge( $children, $calendar );
		usort(
			$merged,
			static function ( $a, $b ) {
				$by_date = strcmp( $b->post_date, $a->post_date );
				return 0 !== $by_date ? $by_date : (int) $b->ID - (int) $a->ID;
			}
		);

		return array(
			'items'    => array_slice( $merged, $offset, $limit ),
			'has_more' => count( $merged ) > $offset + $limit,
		);
	}

	/**
	 * The site's current folder: the parent of the newest published CiteCue
	 * page that sits directly under a deepest-level folder page. Ties go to the
	 * lowest folder ID. 0 when there is none.
	 *
	 * Memoised for the request; see reset().
	 *
	 * @return int
	 */
	public static function current_folder() {
		if ( null !== self::$current ) {
			return self::$current;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed query; no user input.
		$id = $wpdb->get_var(
			"SELECT c.post_parent
			FROM {$wpdb->posts} c
			INNER JOIN {$wpdb->posts} f ON f.ID = c.post_parent AND f.post_type = 'page'
			INNER JOIN {$wpdb->postmeta} fm ON fm.post_id = f.ID AND fm.meta_key = '_citecue_folder'
			INNER JOIN {$wpdb->postmeta} em ON em.post_id = c.ID AND em.meta_key = '_citecue_external_id'
			WHERE c.post_type = 'page' AND c.post_status = 'publish'
			AND f.post_status NOT IN ( 'trash', 'auto-draft' )
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->posts} k
				INNER JOIN {$wpdb->postmeta} km ON km.post_id = k.ID AND km.meta_key = '_citecue_folder'
				WHERE k.post_parent = f.ID AND k.post_type = 'page' AND k.post_status NOT IN ( 'trash', 'auto-draft' )
			)
			ORDER BY c.post_date DESC, c.post_parent ASC, c.ID ASC
			LIMIT 1"
		);
		// phpcs:enable

		self::$current = (int) $id;
		return self::$current;
	}

	/**
	 * Whether a page is a CiteCue folder page with no CiteCue folder page below it.
	 *
	 * @param int $id Page ID.
	 * @return bool
	 */
	public static function is_deepest_folder( $id ) {
		return in_array( (int) $id, self::deepest_folder_pages(), true );
	}

	/**
	 * Every deepest-level CiteCue folder page, whatever its status but trash.
	 *
	 * @return int[] Page IDs, ascending.
	 */
	public static function deepest_folder_pages() {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed query; no user input.
		$ids = $wpdb->get_col(
			"SELECT f.ID
			FROM {$wpdb->posts} f
			INNER JOIN {$wpdb->postmeta} fm ON fm.post_id = f.ID AND fm.meta_key = '_citecue_folder'
			WHERE f.post_type = 'page' AND f.post_status NOT IN ( 'trash', 'auto-draft' )
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->posts} k
				INNER JOIN {$wpdb->postmeta} km ON km.post_id = k.ID AND km.meta_key = '_citecue_folder'
				WHERE k.post_parent = f.ID AND k.post_type = 'page' AND k.post_status NOT IN ( 'trash', 'auto-draft' )
			)
			GROUP BY f.ID
			ORDER BY f.ID ASC"
		);
		// phpcs:enable

		return array_map( 'intval', $ids );
	}

	/**
	 * The IDs in `citecue_index_pages`, read straight from the row.
	 *
	 * Bypasses the options cache so a sweep holding the folder lock sees what
	 * a concurrent request wrote a moment ago.
	 *
	 * @return int[]
	 */
	public static function index_pages() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uncached on purpose, see above.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION_PAGES ) );
		if ( null === $raw ) {
			return array();
		}
		$value = maybe_unserialize( $raw );
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'intval', $value ) ) );
	}
}
