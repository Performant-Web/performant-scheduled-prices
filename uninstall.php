<?php
/**
 * Uninstall: on each site, unless its "keep" box is ticked, the changes table, our options, the nightly
 * event and our Action Scheduler actions go (SPEC F9, §9 settings table, §14). Prices are never touched.
 *
 * Self-contained on purpose: WooCommerce may already be inactive, so nothing from src/ is loaded.
 *
 * @package Performant\ScheduledPrices
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are $wpdb->prefix plus a constant; values are prepared. Our own rows only.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * Action Scheduler's actions of our hook, their log lines and our group, on the current site.
 * The tables are WooCommerce's: when one is missing there is nothing of ours in it.
 */
$perfsp_uninstall_actions = function () {
	global $wpdb;
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'perfsp_apply_change' );
	}
	$table_exists = function ( $table ) use ( $wpdb ) {
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	};

	$actions = $wpdb->prefix . 'actionscheduler_actions';
	$logs    = $wpdb->prefix . 'actionscheduler_logs';
	$groups  = $wpdb->prefix . 'actionscheduler_groups';
	if ( $table_exists( $actions ) ) {
		if ( $table_exists( $logs ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE l FROM {$logs} l INNER JOIN {$actions} a ON a.action_id = l.action_id WHERE a.hook = %s", 'perfsp_apply_change' ) );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$actions} WHERE hook = %s", 'perfsp_apply_change' ) );
	}
	if ( $table_exists( $groups ) ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$groups} WHERE slug = %s", 'perfsp' ) );
	}
};

/*
 * Everything of ours on the current site, unless the site's owner ticked "keep" (then nothing goes,
 * the keep option included: provisional, Mike reviews it at the release gate).
 */
$perfsp_uninstall_site = function () use ( $perfsp_uninstall_actions ) {
	global $wpdb;
	if ( '' !== (string) get_option( 'perfsp_keep_data', '' ) ) {
		return;
	}
	delete_option( 'perfsp_retention_days' );
	delete_option( 'perfsp_keep_data' );
	delete_option( 'perfsp_db_version' );
	wp_clear_scheduled_hook( 'perfsp_cleanup' );
	$perfsp_uninstall_actions();
	// Last: DROP TABLE commits any open transaction, so everything above is in by then.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}perfsp_changes" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own table, on uninstall.
};

// One site's failure doesn't stop the walk, and nothing is printed.
$perfsp_uninstall_safely = function () use ( $perfsp_uninstall_site ) {
	global $wpdb;
	$suppressed = $wpdb->suppress_errors( true );
	try {
		$perfsp_uninstall_site();
	} catch ( Throwable $e ) {
		unset( $e );
	}
	$wpdb->suppress_errors( $suppressed );
};

if ( ! is_multisite() ) {
	$perfsp_uninstall_safely();
	return;
}

// Every site, 100 at a time, as Lifecycle\Installer walks them on network activation.
$perfsp_offset = 0;
do {
	$perfsp_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 100,
			'offset' => $perfsp_offset,
		)
	);
	foreach ( $perfsp_site_ids as $perfsp_site_id ) {
		switch_to_blog( (int) $perfsp_site_id );
		$perfsp_uninstall_safely();
		restore_current_blog();
	}
	$perfsp_offset   += 100;
	$perfsp_full_page = 100 === count( $perfsp_site_ids );
} while ( $perfsp_full_page );
