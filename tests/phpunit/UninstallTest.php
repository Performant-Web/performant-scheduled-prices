<?php
/**
 * Tests for uninstall.php.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads of our own rows.

/**
 * Covers uninstall.php (SPEC F9, §9 settings table, §12 uninstall, §14).
 */
class UninstallTest extends WP_UnitTestCase {

	private const OPTIONS = array( 'perfsp_retention_days', 'perfsp_keep_data', 'perfsp_db_version' );

	/**
	 * Sites created by a test, deleted in tear_down.
	 *
	 * @var int[]
	 */
	private array $site_ids = array();

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not available.' );
		}
		// Real tables: the suite's temporary ones are invisible to SHOW TABLES.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's constant, which uninstall.php requires.
			define( 'WP_UNINSTALL_PLUGIN', 'performant-scheduled-prices-for-woocommerce/performant-scheduled-prices-for-woocommerce.php' );
		}
		// Start clean: earlier tests leave committed rows behind (a DROP TABLE commits the suite's transaction).
		delete_option( 'perfsp_keep_data' );
		$this->uninstall();
	}

	public function tear_down() {
		foreach ( $this->site_ids as $site_id ) {
			wp_delete_site( $site_id );
		}
		delete_option( 'perfsp_keep_data' );
		$this->uninstall();
		parent::tear_down();
	}

	public function test_uninstall_removes_everything_and_keeps_prices() {
		$product_id = Products::simple( '10.00' );
		$action_ids = $this->store_data( false );

		$this->uninstall();

		$this->assertFalse( $this->table_exists() );
		foreach ( self::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		$this->assertFalse( wp_next_scheduled( Installer::CLEANUP_HOOK ) );
		$this->assertSame( 0, $this->action_count() );
		$this->assertSame( 0, $this->log_count( $action_ids ) );
		$this->assertSame( 0, $this->group_count() );
		$this->assertSame( '10.00', wc_get_product( $product_id )->get_regular_price() );
	}

	public function test_keep_ticked_leaves_everything() {
		$product_id = Products::simple( '10.00' );
		$action_ids = $this->store_data( true );

		$this->uninstall();

		$this->assertTrue( $this->table_exists() );
		$this->assertSame( '1', $this->row_count() );
		$this->assertSame( '30', get_option( 'perfsp_retention_days' ) );
		$this->assertSame( '1', get_option( 'perfsp_keep_data' ) );
		$this->assertSame( '1', get_option( 'perfsp_db_version' ) );
		$this->assertNotFalse( wp_next_scheduled( Installer::CLEANUP_HOOK ) );
		$this->assertSame( 2, $this->action_count() );
		$this->assertGreaterThan( 0, $this->log_count( $action_ids ) );
		$this->assertSame( 1, $this->group_count() );
		$this->assertSame( '10.00', wc_get_product( $product_id )->get_regular_price() );
	}

	/**
	 * Each site decides by its own keep box, on a multisite run.
	 *
	 * @group ms-required
	 */
	public function test_each_site_decides_by_its_own_keep_box() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$keep             = self::factory()->blog->create();
		$drop             = self::factory()->blog->create();
		$this->site_ids[] = $keep;
		$this->site_ids[] = $drop;
		$sites            = array(
			$keep => '1',
			$drop => '',
		);
		foreach ( $sites as $site_id => $keep_value ) {
			switch_to_blog( $site_id );
			Installer::activate_site();
			update_option( 'perfsp_retention_days', '30' );
			update_option( 'perfsp_keep_data', $keep_value );
			restore_current_blog();
		}

		$this->uninstall();

		switch_to_blog( $keep );
		$kept = array( $this->table_exists(), get_option( 'perfsp_db_version' ), get_option( 'perfsp_retention_days' ), get_option( 'perfsp_keep_data' ) );
		restore_current_blog();
		switch_to_blog( $drop );
		$dropped = array( $this->table_exists(), get_option( 'perfsp_db_version' ), get_option( 'perfsp_retention_days' ), get_option( 'perfsp_keep_data' ) );
		restore_current_blog();

		$this->assertSame( array( true, '1', '30', '1' ), $kept );
		$this->assertSame( array( false, false, false, false ), $dropped );

		// Let tear_down clean the kept site too.
		switch_to_blog( $keep );
		delete_option( 'perfsp_keep_data' );
		restore_current_blog();
	}

	/**
	 * The table with a row, the event, all three options and two of our actions (one pending, one complete).
	 *
	 * @param bool $keep Tick "keep".
	 * @return int[] The action ids.
	 */
	private function store_data( bool $keep ): array {
		global $wpdb;
		Installer::activate_site();
		$wpdb->insert(
			Installer::table(),
			array(
				'product_id'  => 7,
				'run_at_gmt'  => '2027-01-01 00:00:00',
				'created_gmt' => '2026-12-25 00:00:00',
			)
		);
		update_option( 'perfsp_retention_days', '30' );
		update_option( 'perfsp_keep_data', $keep ? '1' : '' );
		$pending = as_schedule_single_action( time() + HOUR_IN_SECONDS, 'perfsp_apply_change', array( 1 ), 'perfsp' );
		$done    = as_schedule_single_action( time() + HOUR_IN_SECONDS, 'perfsp_apply_change', array( 2 ), 'perfsp' );
		\ActionScheduler::store()->mark_complete( $done );

		$this->assertTrue( $this->table_exists() );
		$this->assertSame( 2, $this->action_count() );
		$this->assertSame( 1, $this->group_count() );
		return array( (int) $pending, (int) $done );
	}

	private function uninstall(): void {
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	private function table_exists(): bool {
		global $wpdb;
		return Installer::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Installer::table() ) ) );
	}

	private function row_count(): string {
		global $wpdb;
		$table = Installer::table();
		return (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	private function action_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = %s", 'perfsp_apply_change' ) );
	}

	/**
	 * Log lines of the given actions.
	 *
	 * @param int[] $action_ids Action ids.
	 */
	private function log_count( array $action_ids ): int {
		global $wpdb;
		$ids = implode( ',', array_map( 'intval', $action_ids ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id IN ({$ids})" );
	}

	private function group_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", 'perfsp' ) );
	}
}
