<?php
/**
 * The changes table, its schema version, activation, the nightly event and deactivation.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Lifecycle;

use Performant\ScheduledPrices\Change\Scheduler;

/**
 * Creates and upgrades the table per site (SPEC §9, §11, §14; CORE C12). Uninstall is its own issue.
 */
final class Installer {

	/** The schema version, separate from the plugin version so a release without a schema change migrates nothing. */
	public const DB_VERSION = '1';

	public const VERSION_OPTION = 'perfsp_db_version';

	public const CLEANUP_HOOK = 'perfsp_cleanup';

	/** Sites handled per get_sites() call on network activation and deactivation. */
	private const SITES_PER_PAGE = 100;

	/**
	 * The table's name on the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfsp_changes';
	}

	/**
	 * Run each migration above the stored version on the current site, then store the version.
	 *
	 * @return bool False when the table is still missing; the version is then not stored, so admin_init retries.
	 */
	public static function install(): bool {
		$stored = (int) get_option( self::VERSION_OPTION, '0' );
		foreach ( self::migrations() as $version => $migration ) {
			if ( $version > $stored ) {
				$migration();
			}
		}
		if ( ! self::table_exists() ) {
			return false;
		}
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		return true;
	}

	/**
	 * On admin_init: install or upgrade only when the stored schema version differs. Never on the front end.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( self::VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Activation: the table and the nightly event, on one site or on every site of the network.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		self::for_each_site( (bool) $network_wide, array( self::class, 'activate_site' ) );
	}

	/**
	 * Deactivation: removes the nightly event. Keeps the table, its rows and every option (SPEC §14).
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::for_each_site( (bool) $network_wide, array( self::class, 'deactivate_site' ) );
	}

	/**
	 * On wp_initialize_site: a new site gets its table and event when the plugin is network-active (SPEC §11).
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( \WP_Site $site ): void {
		$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( ! isset( $network_plugins[ plugin_basename( PERFSP_FILE ) ] ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * On wpmu_drop_tables: a deleted site's table goes with the site's own tables.
	 *
	 * @param string[] $tables  Tables WordPress will drop.
	 * @param int      $site_id The site being deleted.
	 * @return string[]
	 */
	public static function drop_site_table( $tables, $site_id ): array {
		global $wpdb;
		$tables   = (array) $tables;
		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . 'perfsp_changes';
		return $tables;
	}

	/**
	 * The table and the nightly event on the current site.
	 */
	public static function activate_site(): void {
		self::install();
		if ( false === wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
		Scheduler::reschedule_pending();
	}

	/**
	 * Remove the nightly event on the current site.
	 */
	public static function deactivate_site(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		Scheduler::unschedule_all();
	}

	/**
	 * The migrations by schema version, oldest first.
	 *
	 * @return array<int, callable(): void>
	 */
	private static function migrations(): array {
		return array(
			1 => array( self::class, 'create_table' ),
		);
	}

	/**
	 * Migration 1: create the table (SPEC §9). dbDelta also brings an older shape up to this one.
	 */
	private static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
product_id bigint(20) unsigned NOT NULL,
parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
product_name varchar(200) NOT NULL DEFAULT '',
old_price varchar(32) NOT NULL DEFAULT '',
new_price varchar(32) NOT NULL DEFAULT '',
run_at_gmt datetime NOT NULL,
store_tz varchar(64) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT 'pending',
reason varchar(200) NOT NULL DEFAULT '',
applied_at_gmt datetime NULL DEFAULT NULL,
applied_old_price varchar(32) NOT NULL DEFAULT '',
batch_id varchar(32) NOT NULL DEFAULT '',
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_gmt datetime NOT NULL,
PRIMARY KEY  (id),
KEY product_status (product_id,status),
KEY run_at (run_at_gmt),
KEY status_created (status,created_gmt)
) {$collate};"
		);
	}

	/**
	 * Whether the table exists on the current site.
	 */
	private static function table_exists(): bool {
		global $wpdb;
		$table = self::table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A schema check, not data.
	}

	/**
	 * Run a callback on the current site, or on every site of the network, 100 sites at a time.
	 *
	 * @param bool     $network_wide Every site of the network.
	 * @param callable $callback     Runs once per site, switched to it.
	 */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => self::SITES_PER_PAGE,
					'offset' => $offset,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$callback();
				restore_current_blog();
			}
			$offset   += self::SITES_PER_PAGE;
			$full_page = count( $site_ids ) === self::SITES_PER_PAGE;
		} while ( $full_page );
	}
}
