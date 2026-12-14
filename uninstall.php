<?php
/**
 * Uninstall cleanup. Removes plugin options, transients and the cron event.
 * Content pushed by CiteCue is regular WordPress content owned by the site —
 * it is deliberately NOT deleted.
 *
 * @package Citecue
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'citecue_settings' );
delete_option( 'citecue_publish_default' );
delete_option( 'citecue_crawlers' );
delete_option( 'citecue_activity' );
delete_option( 'citecue_cache_salt' );
delete_option( 'citecue_auth_failed' );
delete_option( 'citecue_projects_cache' );
delete_option( 'citecue_last_config_at' );
delete_option( 'citecue_install_verified' );
delete_option( 'citecue_report_given_up' );
delete_option( 'citecue_report_not_before' );
delete_option( 'citecue_index_pages' );
delete_option( 'citecue_index_parked' );
delete_option( 'citecue_folder_index_upgraded' );

/*
 * One row per administrator and dismissed notice, stored through
 * update_user_option() — so the key carries the site's table prefix.
 *
 * Every site's prefix, not just this one's. WordPress includes this file once,
 * for the site uninstalling the plugin, which is the right scope for the
 * options above: those live in per-site tables that go away with the site.
 * usermeta is one shared table for the whole network, so a key left behind
 * there is left behind for good, on a table that outlives every site that ever
 * wrote to it.
 */
global $wpdb;

$citecue_dismissal_keys = array( 'citecue_dismissed_seo_head_reconnect', 'citecue_dismissed_publish_default' );
$citecue_site_ids       = array( null );

if ( is_multisite() ) {
	// One indexed query returning ids. Uninstall happens once, so paying for
	// the full list here is cheaper than orphaning rows nothing else cleans up.
	$citecue_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
}

foreach ( $citecue_site_ids as $citecue_site_id ) {
	foreach ( $citecue_dismissal_keys as $citecue_dismissal_key ) {
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix( $citecue_site_id ) . $citecue_dismissal_key, '', true );
	}

	// The folder index options live in each site's own options table.
	if ( null !== $citecue_site_id ) {
		switch_to_blog( (int) $citecue_site_id );
		delete_option( 'citecue_index_pages' );
		delete_option( 'citecue_index_parked' );
		delete_option( 'citecue_folder_index_upgraded' );
		restore_current_blog();
	}
}

unset( $citecue_dismissal_key, $citecue_dismissal_keys, $citecue_site_ids, $citecue_site_id );

/*
 * Status reports: one option per permanently deleted post still waiting to be
 * reported, and the per-post marks and last-reported values on the posts CiteCue
 * pushed. The posts themselves stay (see above); only the plugin's bookkeeping
 * goes.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'citecue_deleted_report_' ) . '%' ) );

/*
 * Conditional publication: one command receipt, one operation binding and one
 * revision token per command CiteCue ever sent. They are kept for the life of
 * the install on purpose — a receipt is what makes a replayed command safe —
 * so nothing prunes them, and uninstall is the only place they go.
 */
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'citecue_command_' ) . '%',
		$wpdb->esc_like( 'citecue_operation_' ) . '%',
		$wpdb->esc_like( 'citecue_revision_' ) . '%'
	)
);
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s OR meta_key = %s",
		$wpdb->esc_like( '_citecue_report_' ) . '%',
		$wpdb->esc_like( '_citecue_reported_' ) . '%',
		$wpdb->esc_like( '_citecue_move_' ) . '%',
		'_citecue_managed'
	)
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
wp_cache_flush();

delete_transient( 'citecue_circuit' );
delete_transient( 'citecue_ingest_rate' );
delete_transient( 'citecue_connect_state' );
// Page/llms.txt/SEO-head transients are salt-keyed and expire on their own
// within a day.

wp_clear_scheduled_hook( 'citecue_daily_sync' );
wp_clear_scheduled_hook( 'citecue_report_drain' );
// Single events, one per URL awaiting a metadata refresh. wp_unschedule_hook()
// rather than wp_clear_scheduled_hook(), which only clears events whose
// arguments match the ones passed — each of these carries its own URL.
wp_unschedule_hook( 'citecue_refresh_seo_head' );
