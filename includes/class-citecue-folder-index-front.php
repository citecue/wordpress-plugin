<?php
/**
 * Folder index, front end: the block, the 404 rules, paging and the back link.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front end of the folder index.
 *
 * The block lists `Citecue_Folder_Index::listed_items()`; an index that lists
 * nothing answers 404 (from `template_redirect`, never by changing the page's
 * status), and the index's children link back to it.
 */
class Citecue_Folder_Index_Front {

	/**
	 * Editor script handle.
	 */
	const SCRIPT = 'citecue-folder-index-block';

	/**
	 * Query variable carrying the index page number.
	 */
	const QUERY_VAR = 'citecue_page';

	/**
	 * Words in an item's summary when it has no excerpt.
	 */
	const SUMMARY_WORDS = 30;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_block' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		// Priority 1: after the crawler proxy (0), before redirect_canonical (10).
		add_action( 'template_redirect', array( $this, 'maybe_404' ), 1 );
		add_filter( 'get_canonical_url', array( $this, 'filter_core_canonical' ), 10, 2 );
		add_filter( 'wpseo_canonical', array( $this, 'filter_canonical' ) );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'filter_canonical' ) );
		add_filter( 'the_content', array( $this, 'append_back_link' ), 20 );
	}

	/**
	 * Registers the server-rendered block and its editor script.
	 *
	 * @return void
	 */
	public function register_block() {
		wp_register_script(
			self::SCRIPT,
			plugins_url( 'assets/js/folder-index-block.js', CITECUE_PLUGIN_FILE ),
			array( 'wp-blocks', 'wp-element' ),
			CITECUE_VERSION,
			true
		);
		register_block_type(
			Citecue_Folder_Index::BLOCK,
			array(
				'api_version'     => 2,
				'editor_script'   => self::SCRIPT,
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * Lets `?citecue_page=N` reach the main query.
	 *
	 * @param string[] $vars Public query variables.
	 * @return string[]
	 */
	public function add_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * The requested index page number: 1 for anything that is not a positive integer.
	 *
	 * @return int
	 */
	private function page_number() {
		$raw = get_query_var( self::QUERY_VAR, 1 );
		$n   = is_scalar( $raw ) ? (int) $raw : 1;
		return $n > 0 ? $n : 1;
	}

	/**
	 * Whether a page is a CiteCue index page whose content still holds the block.
	 *
	 * @param int $page_id Page ID.
	 * @return bool
	 */
	private function is_live_index( $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 || ! in_array( $page_id, Citecue_Folder_Index::index_pages(), true ) ) {
			return false;
		}
		$post = get_post( $page_id );
		return $post instanceof WP_Post
			&& 'page' === $post->post_type
			&& has_block( Citecue_Folder_Index::BLOCK, $post->post_content );
	}

	/**
	 * The index page this request is for, or 0.
	 *
	 * @return int
	 */
	private function requested_index() {
		if ( ! is_page() ) {
			return 0;
		}
		$id = (int) get_queried_object_id();
		return $this->is_live_index( $id ) ? $id : 0;
	}

	/**
	 * Answers 404 for an index that lists nothing on the requested page.
	 *
	 * Only a published page that CiteCue made an index and that still holds the
	 * block. The page's status is never touched: it serves again the moment an
	 * item is published.
	 *
	 * @return void
	 */
	public function maybe_404() {
		$id = $this->requested_index();
		if ( 0 === $id ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return;
		}

		if ( $this->page_number() > Citecue_Folder_Index::MAX_PAGE ) {
			$this->set_not_found();
			return;
		}

		$offset = ( $this->page_number() - 1 ) * Citecue_Folder_Index::PER_PAGE;
		$list   = Citecue_Folder_Index::listed_items( $id, $offset, Citecue_Folder_Index::PER_PAGE );
		if ( ! empty( $list['items'] ) ) {
			return;
		}

		$this->set_not_found();
	}

	/**
	 * Marks the request as a 404.
	 *
	 * @return void
	 */
	private function set_not_found() {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * The block's server-side render.
	 *
	 * @param array         $attributes Block attributes.
	 * @param string        $content    Inner content.
	 * @param WP_Block|null $block      Block instance.
	 * @return string
	 */
	public function render( $attributes = array(), $content = '', $block = null ) {
		unset( $attributes, $content );

		$page_id = 0;
		if ( $block instanceof WP_Block && ! empty( $block->context['postId'] ) ) {
			$page_id = (int) $block->context['postId'];
		}
		if ( 0 === $page_id ) {
			$page_id = (int) get_the_ID();
		}
		if ( 0 === $page_id ) {
			$page_id = (int) get_queried_object_id();
		}
		if ( ! in_array( $page_id, Citecue_Folder_Index::index_pages(), true ) ) {
			return '';
		}

		$per    = Citecue_Folder_Index::PER_PAGE;
		$number = $this->page_number();
		if ( $number > Citecue_Folder_Index::MAX_PAGE ) {
			return '';
		}
		$list = Citecue_Folder_Index::listed_items( $page_id, ( $number - 1 ) * $per, $per );
		if ( empty( $list['items'] ) ) {
			return '';
		}

		$html = '<ul class="citecue-folder-index">';
		foreach ( $list['items'] as $item ) {
			$summary = $this->summary( $item );
			$html   .= '<li class="citecue-folder-index__item">';
			$html   .= '<a class="citecue-folder-index__link" href="' . esc_url( get_permalink( $item ) ) . '">' . esc_html( get_the_title( $item ) ) . '</a> ';
			$html   .= '<time class="citecue-folder-index__date" datetime="' . esc_attr( get_the_date( 'c', $item ) ) . '">' . esc_html( get_the_date( '', $item ) ) . '</time>';
			if ( '' !== $summary ) {
				$html .= '<p class="citecue-folder-index__summary">' . esc_html( $summary ) . '</p>';
			}
			$html .= '</li>';
		}
		$html .= '</ul>';

		$html .= $this->nav( $page_id, $number, (bool) $list['has_more'] );
		return $html;
	}

	/**
	 * Newer / older links.
	 *
	 * @param int  $page_id  Index page ID.
	 * @param int  $number   Current page number.
	 * @param bool $has_more Whether an older page exists.
	 * @return string
	 */
	private function nav( $page_id, $number, $has_more ) {
		if ( 1 >= $number && ! $has_more ) {
			return '';
		}
		$base = get_permalink( $page_id );
		$html = '<nav class="citecue-folder-index__nav" aria-label="' . esc_attr__( 'Pages', 'citecue-ai-auto-fix' ) . '">';
		if ( $number > 1 ) {
			$newer = $number - 1 > 1 ? add_query_arg( self::QUERY_VAR, $number - 1, $base ) : $base;
			$html .= '<a class="citecue-folder-index__newer" href="' . esc_url( $newer ) . '">' . esc_html__( 'Newer', 'citecue-ai-auto-fix' ) . '</a> ';
		}
		if ( $has_more ) {
			$html .= '<a class="citecue-folder-index__older" href="' . esc_url( add_query_arg( self::QUERY_VAR, $number + 1, $base ) ) . '">' . esc_html__( 'Older', 'citecue-ai-auto-fix' ) . '</a>';
		}
		return $html . '</nav>';
	}

	/**
	 * An item's summary: its excerpt, else the start of its content. Never runs
	 * `the_content` (the item may be an index too).
	 *
	 * @param WP_Post $item Listed item.
	 * @return string Plain text.
	 */
	private function summary( $item ) {
		$excerpt = trim( wp_strip_all_tags( $item->post_excerpt ) );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}
		$text = wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $item->post_content ) ) );
		return trim( wp_trim_words( $text, self::SUMMARY_WORDS ) );
	}

	/**
	 * Canonical for the core filter: page N is its own canonical.
	 *
	 * @param string|false $url  Canonical URL.
	 * @param WP_Post      $post Post the URL is for.
	 * @return string|false
	 */
	public function filter_core_canonical( $url, $post = null ) {
		if ( $post instanceof WP_Post && (int) get_queried_object_id() !== (int) $post->ID ) {
			return $url;
		}
		return $this->filter_canonical( $url );
	}

	/**
	 * Canonical on index page N > 1 is the page's own URL with `citecue_page=N`.
	 * Page 1 stays bare.
	 *
	 * @param string|false $url Canonical URL from core or an SEO plugin.
	 * @return string|false
	 */
	public function filter_canonical( $url ) {
		$id     = $this->requested_index();
		$number = $this->page_number();
		if ( 0 === $id || $number <= 1 ) {
			return $url;
		}
		return add_query_arg( self::QUERY_VAR, $number, get_permalink( $id ) );
	}

	/**
	 * Adds "More from <index title>" to a child page while its parent is a
	 * published CiteCue index.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function append_back_link( $content ) {
		if ( ! is_singular( 'page' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || 0 >= $post->post_parent ) {
			return $content;
		}
		$parent = get_post( $post->post_parent );
		if ( ! $parent instanceof WP_Post || 'publish' !== $parent->post_status
			|| ! in_array( (int) $parent->ID, Citecue_Folder_Index::index_pages(), true ) ) {
			return $content;
		}

		return $content . '<p class="citecue-folder-index__back"><a href="' . esc_url( get_permalink( $parent ) ) . '">'
			. esc_html(
				sprintf(
					/* translators: %s: title of the folder index page. */
					__( 'More from %s', 'citecue-ai-auto-fix' ),
					wp_strip_all_tags( get_the_title( $parent ) )
				)
			) . '</a></p>';
	}
}
