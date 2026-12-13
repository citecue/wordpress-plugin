<?php
/**
 * Shared fixture for the folder index tests: a site that mirrors aeotools.tech.
 *
 * @package Citecue
 */

/**
 * Base class for tests that need a folder page with answer pages and Calendar
 * posts around it.
 */
abstract class Citecue_Folder_Index_Test_Case extends Citecue_Test_Case {

	/**
	 * Boots a clean per-request state for the index.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		Citecue_Folder_Index::reset();
	}

	/**
	 * Creates a CiteCue folder page (`_citecue_folder`), a draft holding the
	 * block by default, as `Citecue_Page_Folders::create()` leaves it.
	 *
	 * @param string $slug      Page slug.
	 * @param int    $parent_id Parent page ID.
	 * @param string $content   Page content.
	 * @param string $status    Page status.
	 * @return int Page ID.
	 */
	protected function create_folder_page( $slug = 'articles', $parent_id = 0, $content = null, $status = 'draft' ) {
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_title'   => ucwords( str_replace( '-', ' ', $slug ) ),
				'post_name'    => $slug,
				'post_parent'  => $parent_id,
				'post_content' => null === $content ? Citecue_Folder_Index::MARKUP : $content,
			)
		);
		update_post_meta( $id, '_citecue_folder', 1 );
		return (int) $id;
	}

	/**
	 * Creates a CiteCue answer page (a child page with `_citecue_external_id`
	 * and `_citecue_source`).
	 *
	 * @param int    $folder_id Parent page ID.
	 * @param string $slug      Page slug.
	 * @param string $date      Publish date, `Y-m-d H:i:s`.
	 * @param array  $overrides Extra wp_insert_post() arguments.
	 * @return int Page ID.
	 */
	protected function create_answer_page( $folder_id, $slug, $date, array $overrides = array() ) {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_title'  => ucwords( str_replace( '-', ' ', $slug ) ),
					'post_name'   => $slug,
					'post_parent' => $folder_id,
					'post_date'   => $date,
				),
				$overrides
			)
		);
		update_post_meta( $id, '_citecue_external_id', 'answer-' . $slug );
		update_post_meta( $id, '_citecue_source', 'answer_page:' . $slug );
		return (int) $id;
	}

	/**
	 * Creates a CiteCue Calendar article (`_citecue_calendar`), a post by default.
	 *
	 * @param string $slug      Post slug.
	 * @param string $date      Publish date, `Y-m-d H:i:s`.
	 * @param array  $overrides Extra wp_insert_post() arguments.
	 * @return int Post ID.
	 */
	protected function create_calendar_post( $slug, $date, array $overrides = array() ) {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_title'  => ucwords( str_replace( '-', ' ', $slug ) ),
					'post_name'   => $slug,
					'post_date'   => $date,
				),
				$overrides
			)
		);
		update_post_meta( $id, '_citecue_external_id', 'calendar-' . $slug );
		update_post_meta( $id, '_citecue_source', 'citecue_calendar:' . $slug );
		update_post_meta( $id, '_citecue_calendar', 1 );
		return (int) $id;
	}

	/**
	 * Builds the aeotools.tech site: a draft `/articles/` folder page with the
	 * block, 7 published answer pages and 3 published Calendar posts.
	 *
	 * @return array{folder:int,answers:int[],calendar:int[]} IDs, answers oldest first.
	 */
	protected function create_aeotools_fixture() {
		$folder  = $this->create_folder_page( 'articles' );
		$answers = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$answers[] = $this->create_answer_page( $folder, 'answer-' . $i, sprintf( '2026-11-%02d 10:00:00', $i ) );
		}
		$calendar = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$calendar[] = $this->create_calendar_post( 'calendar-' . $i, sprintf( '2026-12-%02d 09:00:00', $i ) );
		}
		return array(
			'folder'   => $folder,
			'answers'  => $answers,
			'calendar' => $calendar,
		);
	}
}
