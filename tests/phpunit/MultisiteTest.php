<?php
/**
 * Multisite: a change scheduled on one site stays on that site, from confirm to clean-up (SPEC §11).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Change\Canceller;
use Performant\ScheduledPrices\Change\Planner;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Change\Undoer;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Store\Retention;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Runs the main flow on a second site of a network and checks nothing crosses to the main site.
 *
 * Every test needs a multisite run; on single site each one skips.
 */
class MultisiteTest extends WP_UnitTestCase {

	/**
	 * The second site, or 0.
	 *
	 * @var int
	 */
	private $site_b = 0;

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( ! is_multisite() ) {
			return;
		}
		$this->drop_tables();
		$this->site_b = self::factory()->blog->create();
		update_option( 'timezone_string', 'America/Toronto' );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
	}

	public function tear_down() {
		if ( is_multisite() ) {
			$this->drop_tables();
			as_unschedule_all_actions( Scheduler::HOOK );
			if ( $this->site_b ) {
				wp_delete_site( $this->site_b );
			}
		}
		parent::tear_down();
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_confirm_stores_rows_in_site_b_only() {
		$this->require_multisite();
		$main_before = $this->on_main( fn() => $this->main_setup_and_count() );

		$this->on_b( fn() => $this->install_here() );
		$this->on_b(
			function () {
				$id  = Products::simple( '10.00' );
				$out = Scheduler::confirm( $this->input( array( $id => '12.00' ) ), 7, $this->now() );
				$this->assertSame( 'saved', $out['status'] );
				$this->assertSame( 1, ChangeTable::count( array( 'pending' ) ) );
			}
		);

		$this->on_main(
			function () use ( $main_before ) {
				$this->assertSame( $main_before, ChangeTable::count( array( 'pending' ) ) );
			}
		);
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_the_action_lives_in_site_b_and_not_on_the_main_site() {
		$this->require_multisite();
		$this->on_main( fn() => $this->install_here() );
		$this->on_b(
			function () {
				$this->install_here();
				$id = Products::simple( '10.00' );
				Scheduler::confirm( $this->input( array( $id => '12.00' ) ), 7, $this->now() );
				$this->assertCount( 1, $this->pending_actions() );
			}
		);

		$this->on_main( fn() => $this->assertCount( 0, $this->pending_actions() ) );
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_applying_on_site_b_changes_only_site_b_products() {
		$this->require_multisite();
		$main_id = $this->on_main( fn() => $this->main_product() );
		$row_id  = $this->on_b(
			function () {
				$this->install_here();
				$id  = Products::simple( '10.00' );
				$out = Scheduler::confirm( $this->input( array( $id => '12.00' ) ), 7, $this->now() );
				return $out['change_ids'][0];
			}
		);

		$this->on_b(
			function () use ( $row_id ) {
				$this->assertSame( Applier::APPLIED, Applier::run( $row_id ) );
			}
		);

		$this->on_main( fn() => $this->assertSame( '10.00', wc_get_product( $main_id )->get_regular_price() ) );
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_cancel_and_undo_on_site_b_leave_the_main_site_alone() {
		$this->require_multisite();
		$main_id = $this->on_main( fn() => $this->main_product() );

		list( $cancel_id, $applied_id ) = $this->on_b(
			function () {
				$this->install_here();
				$id     = Products::simple( '10.00' );
				$other  = Products::simple( '10.00' );
				$first  = Scheduler::confirm( $this->input( array( $id => '12.00' ) ), 7, $this->now() );
				$second = Scheduler::confirm( $this->input( array( $other => '13.00' ) ), 7, $this->now() );
				Applier::run( $first['change_ids'][0] );
				return array( $second['change_ids'][0], $first['change_ids'][0] );
			}
		);

		$this->on_b(
			function () use ( $cancel_id, $applied_id ) {
				$this->assertTrue( Canceller::cancel( $cancel_id ) );
				$this->assertTrue( Undoer::undo( $applied_id ) );
			}
		);

		$this->on_main(
			function () use ( $main_id ) {
				$this->assertSame( 0, ChangeTable::count( array( 'pending', 'cancelled', 'applied', 'undone' ) ) );
				$this->assertSame( '10.00', wc_get_product( $main_id )->get_regular_price() );
			}
		);
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_retention_on_site_b_deletes_only_site_bs_settled_rows() {
		$this->require_multisite();
		$this->on_main(
			function () {
				$this->install_here();
				$this->insert_old_settled();
			}
		);
		$this->on_b(
			function () {
				$this->install_here();
				$this->insert_old_settled();
				update_option( Retention::OPTION, 1 );
				$this->assertSame( 1, Retention::run() );
			}
		);

		$this->on_main(
			function () {
				$this->assertSame( 1, ChangeTable::count( array( 'applied' ) ) );
				$this->assertFalse( get_option( Retention::OPTION ) );
			}
		);
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_the_changes_route_on_the_main_site_lists_none_of_site_bs_changes() {
		$this->require_multisite();
		$this->on_b(
			function () {
				$this->install_here();
				$id = Products::simple( '10.00' );
				Scheduler::confirm( $this->input( array( $id => '12.00' ) ), 7, $this->now() );
			}
		);

		$this->on_main(
			function () {
				$this->install_here();
				$main = Products::simple( '10.00' );
				ChangeTable::insert(
					array(
						'product_id' => $main,
						'old_price'  => '10.00',
						'new_price'  => '11.00',
						'run_at_gmt' => '2027-01-03 14:00:00',
					)
				);
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
				$response = rest_do_request( new WP_REST_Request( 'GET', '/performant-scheduled-prices/v1/changes' ) );
				$ids      = wp_list_pluck( $response->get_data(), 'product_id' );
				$this->assertSame( array( $main ), array_map( 'intval', $ids ) );
				$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
			}
		);
	}

	/**
	 * A multisite-only check.
	 *
	 * @group ms-required
	 */
	public function test_no_network_screen_is_registered() {
		$this->require_multisite();
		global $wp_filter;
		$hook = $wp_filter['network_admin_menu'] ?? null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Read-only check.

		$ours = array();
		foreach ( $hook ? $hook->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				$class    = is_array( $function ) ? ( is_object( $function[0] ) ? get_class( $function[0] ) : (string) $function[0] ) : '';
				if ( str_contains( $class, 'Performant' ) ) {
					$ours[] = $class;
				}
			}
		}
		$this->assertSame( array(), $ours );
	}

	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	/**
	 * Run a callable on the main site, then return to where we were.
	 *
	 * @param callable $call The work.
	 * @return mixed The callable's return value.
	 */
	private function on_main( callable $call ) {
		switch_to_blog( get_main_site_id() );
		try {
			return $call();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Run a callable on site B, then return to where we were.
	 *
	 * @param callable $call The work.
	 * @return mixed The callable's return value.
	 */
	private function on_b( callable $call ) {
		switch_to_blog( $this->site_b );
		try {
			return $call();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Create the table and the WooCommerce tables on the current site, as activation does.
	 */
	private function install_here(): void {
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		// Action Scheduler's tables are per site and only made on activation, so a new site needs them too.
		foreach ( array( new \ActionScheduler_StoreSchema(), new \ActionScheduler_LoggerSchema() ) as $schema ) {
			$schema->register_tables();
			foreach ( array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs' ) as $table ) {
				// update_table() is private in Action Scheduler; this is what its own activation calls.
				$create = \Closure::bind(
					function () use ( $table ) {
						$this->update_table( $table );
					},
					$schema,
					\ActionScheduler_Abstract_Schema::class
				);
				$create();
			}
		}
		if ( class_exists( 'WC_Install' ) ) {
			\WC_Install::install();
		}
	}

	/**
	 * A main-site product, with the main site's table installed.
	 *
	 * @return int
	 */
	private function main_product(): int {
		$this->install_here();
		return Products::simple( '10.00' );
	}

	/**
	 * Main site: install and report the pending count.
	 *
	 * @return int
	 */
	private function main_setup_and_count(): int {
		$this->install_here();
		return ChangeTable::count( array( 'pending' ) );
	}

	/**
	 * Action Scheduler's pending actions for our hook on the current site.
	 *
	 * @return int[]
	 */
	private function pending_actions(): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => Scheduler::HOOK,
				'group'    => Scheduler::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
	}

	/**
	 * A settled row older than any retention, on the current site.
	 */
	private function insert_old_settled(): void {
		$id = ChangeTable::insert(
			array(
				'product_id' => 1,
				'old_price'  => '10.00',
				'new_price'  => '11.00',
				'run_at_gmt' => '2020-01-01 00:00:00',
				'created_by' => 1,
			)
		);
		ChangeTable::transition( $id, ChangeTable::PENDING, ChangeTable::APPLIED, array( 'applied_at_gmt' => '2020-01-01 00:00:00' ) );
	}

	/**
	 * A confirm input for the given product prices, as the preview would build it.
	 *
	 * @param array<int, string> $prices New regular price by product id.
	 * @return array<string, mixed>
	 */
	private function input( array $prices ): array {
		$items = array();
		foreach ( $prices as $id => $price ) {
			$items[] = array(
				'product_id' => $id,
				'new_price'  => $price,
			);
		}
		$p     = Planner::preview( $items, '2027-01-03', '09:00', null, $this->now() );
		$shown = array();
		foreach ( $p['rows'] as $row ) {
			$shown[ $row['product_id'] ] = $row['old_price'];
		}
		return array(
			'batch_id' => $p['batch_id'],
			'date'     => '2027-01-03',
			'time'     => '09:00',
			'items'    => $items,
			'shown'    => $shown,
			'token'    => $p['token'],
		);
	}

	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-01-01 12:00:00', new DateTimeZone( 'UTC' ) );
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( array( get_main_site_id(), $this->site_b ) as $site_id ) {
			$prefix = $wpdb->get_blog_prefix( $site_id );
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $prefix . 'perfsp_changes' ); // phpcs:ignore WordPress.DB
		}
	}
}
