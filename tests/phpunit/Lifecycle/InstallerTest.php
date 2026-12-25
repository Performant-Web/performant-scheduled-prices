<?php
/**
 * Tests for the table, the schema version, activation, the nightly event and deactivation.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Lifecycle;

use Performant\ScheduledPrices\Lifecycle\Installer;
use WP_UnitTestCase;

/**
 * Covers Lifecycle\Installer (SPEC §9, §11, §14).
 */
class InstallerTest extends WP_UnitTestCase {

	/**
	 * Sites created by a test, deleted in tear_down (their tables are real, not temporary).
	 *
	 * @var int[]
	 */
	private array $site_ids = array();

	public function set_up() {
		parent::set_up();
		// The test suite turns CREATE TABLE into CREATE TEMPORARY TABLE, which SHOW TABLES can't see.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
	}

	public function tear_down() {
		foreach ( $this->site_ids as $site_id ) {
			wp_delete_site( $site_id );
		}
		$this->drop_table();
		wp_clear_scheduled_hook( Installer::CLEANUP_HOOK );
		parent::tear_down();
	}

	public function test_activate_creates_the_table_the_version_and_the_event() {
		Installer::activate( false );

		$this->assertSame( $this->expected_columns(), $this->columns() );
		$this->assertSame( array( 'PRIMARY', 'product_status', 'run_at', 'status_created' ), $this->index_names() );
		$this->assertSame( '1', get_option( 'perfsp_db_version' ) );
		$this->assertNotFalse( wp_next_scheduled( 'perfsp_cleanup' ) );
	}

	public function test_activate_again_and_maybe_upgrade_change_nothing() {
		Installer::activate( false );
		$first = wp_next_scheduled( 'perfsp_cleanup' );

		Installer::activate( false );
		Installer::maybe_upgrade();

		$this->assertSame( $this->expected_columns(), $this->columns() );
		$this->assertSame( $first, wp_next_scheduled( 'perfsp_cleanup' ) );
		$this->assertCount( 1, $this->cleanup_events() );
	}

	public function test_maybe_upgrade_recreates_a_missing_table() {
		delete_option( 'perfsp_db_version' );

		Installer::maybe_upgrade();

		$this->assertSame( $this->expected_columns(), $this->columns() );
		$this->assertSame( '1', get_option( 'perfsp_db_version' ) );
	}

	public function test_install_returns_false_and_stores_no_version_when_create_fails() {
		delete_option( 'perfsp_db_version' );
		$reject = static function ( $query ) {
			return str_contains( (string) $query, 'CREATE TABLE' ) ? '' : $query;
		};
		add_filter( 'query', $reject );

		$result = Installer::install();

		remove_filter( 'query', $reject );
		$this->assertFalse( $result );
		$this->assertFalse( get_option( 'perfsp_db_version' ) );
	}

	public function test_deactivate_clears_the_event_and_keeps_the_data() {
		global $wpdb;
		Installer::activate( false );
		$row = array(
			'product_id'  => 7,
			'run_at_gmt'  => '2027-01-01 00:00:00',
			'created_gmt' => '2026-12-25 00:00:00',
		);
		$wpdb->insert( Installer::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		Installer::deactivate( false );

		$this->assertFalse( wp_next_scheduled( 'perfsp_cleanup' ) );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '1', get_option( 'perfsp_db_version' ) );
	}

	public function test_activation_makes_no_http_request() {
		$requests = array();
		$record   = static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = $url;
			return $pre;
		};
		add_filter( 'pre_http_request', $record, 10, 3 );

		Installer::activate( false );

		remove_filter( 'pre_http_request', $record, 10 );
		$this->assertSame( array(), $requests );
	}

	/**
	 * Network activation, on a multisite run.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_creates_the_table_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->site_ids[] = self::factory()->blog->create();
		$this->site_ids[] = self::factory()->blog->create();

		Installer::activate( true );

		foreach ( array_merge( array( get_main_site_id() ), $this->site_ids ) as $site_id ) {
			switch_to_blog( $site_id );
			$this->assertSame( $this->expected_columns(), $this->columns(), "Site {$site_id}" );
			$this->assertNotFalse( wp_next_scheduled( 'perfsp_cleanup' ), "Site {$site_id}" );
			wp_clear_scheduled_hook( Installer::CLEANUP_HOOK );
			restore_current_blog();
		}
	}

	/**
	 * A site added after network activation, on a multisite run.
	 *
	 * @group ms-required
	 */
	public function test_a_new_site_gets_its_table_when_network_active() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFSP_FILE ) => time() ) );

		$site_id          = self::factory()->blog->create();
		$this->site_ids[] = $site_id;

		switch_to_blog( $site_id );
		$columns = $this->columns();
		$version = get_option( 'perfsp_db_version' );
		$event   = wp_next_scheduled( 'perfsp_cleanup' );
		restore_current_blog();
		delete_site_option( 'active_sitewide_plugins' );

		$this->assertSame( $this->expected_columns(), $columns );
		$this->assertSame( '1', $version );
		$this->assertNotFalse( $event );
	}

	/**
	 * A deleted site's table, on a multisite run.
	 *
	 * @group ms-required
	 */
	public function test_deleting_a_site_drops_its_table() {
		global $wpdb;
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site_id = self::factory()->blog->create();

		$tables = apply_filters( 'wpmu_drop_tables', array(), $site_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.

		$this->site_ids[] = $site_id;
		$this->assertContains( $wpdb->get_blog_prefix( $site_id ) . 'perfsp_changes', $tables );
	}

	/**
	 * The columns of the table, name => type, null and default, on the current site.
	 *
	 * @return array<string, string>
	 */
	private function columns(): array {
		global $wpdb;
		$columns = array();
		foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . Installer::table() ) as $column ) { // phpcs:ignore WordPress.DB
			$type                      = (string) preg_replace( '/^bigint\(20\)/', 'bigint', (string) $column->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$columns[ $column->Field ] = $type . ' ' . $column->Null . ' ' . var_export( $column->Default, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}
		return $columns;
	}

	/**
	 * The 15 columns from the issue (SPEC §9).
	 *
	 * @return array<string, string>
	 */
	private function expected_columns(): array {
		return array(
			'id'                => 'bigint unsigned NO NULL',
			'product_id'        => 'bigint unsigned NO NULL',
			'parent_id'         => "bigint unsigned NO '0'",
			'product_name'      => "varchar(200) NO ''",
			'old_price'         => "varchar(32) NO ''",
			'new_price'         => "varchar(32) NO ''",
			'run_at_gmt'        => 'datetime NO NULL',
			'store_tz'          => "varchar(64) NO ''",
			'status'            => "varchar(20) NO 'pending'",
			'reason'            => "varchar(200) NO ''",
			'applied_at_gmt'    => 'datetime YES NULL',
			'applied_old_price' => "varchar(32) NO ''",
			'batch_id'          => "varchar(32) NO ''",
			'created_by'        => "bigint unsigned NO '0'",
			'created_gmt'       => 'datetime NO NULL',
		);
	}

	/**
	 * The table's index names, sorted.
	 *
	 * @return string[]
	 */
	private function index_names(): array {
		global $wpdb;
		$names = array_unique( (array) $wpdb->get_col( 'SHOW INDEX FROM ' . Installer::table(), 2 ) ); // phpcs:ignore WordPress.DB
		sort( $names );
		return array_values( $names );
	}

	/**
	 * Every scheduled perfsp_cleanup event.
	 *
	 * @return array<int, mixed>
	 */
	private function cleanup_events(): array {
		$events = array();
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( isset( $hooks['perfsp_cleanup'] ) ) {
				$events[ $timestamp ] = $hooks['perfsp_cleanup'];
			}
		}
		return $events;
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'perfsp_changes' ); // phpcs:ignore WordPress.DB
		delete_option( 'perfsp_db_version' );
	}
}
