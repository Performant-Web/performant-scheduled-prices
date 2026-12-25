<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\ScheduledPrices
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfsp_like  = '%' . $wpdb->esc_like( 'perfsp' ) . '%';
$perfsp_found = array();
$perfsp_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfsp_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfsp_found[] = $where . ':' . $name;
	}
};

$perfsp_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfsp_sites as $perfsp_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfsp_site );
	}
	$perfsp_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfsp_like ) );
	$perfsp_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfsp_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfsp_hooks ) {
		foreach ( array_keys( (array) $perfsp_hooks ) as $perfsp_hook ) {
			if ( false !== strpos( (string) $perfsp_hook, 'perfsp' ) ) {
				$perfsp_found[] = 'cron:' . $perfsp_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfsp_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfsp' ) . '%' ) );
	$perfsp_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfsp_groups ) ) ) ) {
		$perfsp_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfsp_groups} WHERE slug LIKE %s", $perfsp_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfsp_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfsp_like ) );
}
$perfsp_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfsp_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfsp*' ) as $perfsp_path ) {
	$perfsp_found[] = 'uploads:' . basename( (string) $perfsp_path );
}

$perfsp_found = array_values( array_unique( $perfsp_found ) );
sort( $perfsp_found );
echo wp_json_encode( $perfsp_found );
