<?php
/**
 * Folder index lifecycle: the publish-once sweep, the upgrade and parking on
 * deactivation.
 *
 * @package Citecue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lifecycle of the folder index. Filled in by a later batch; no-ops until then.
 */
class Citecue_Folder_Index_Lifecycle {

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
	}

	/**
	 * Runs the one-time upgrade work, once per version.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
	}

	/**
	 * Drafts the published index pages on deactivation.
	 *
	 * @return void
	 */
	public static function park() {
	}

	/**
	 * Republishes the parked index pages on activation.
	 *
	 * @return void
	 */
	public static function unpark() {
	}

	/**
	 * Asks for a sweep at the end of this request.
	 *
	 * @return void
	 */
	public static function request_sweep() {
	}
}
