<?php
/**
 * Tests for rule items in a batch (F11).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Planner;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers rules through Planner and Scheduler.
 */
class RulesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not available.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		update_option( 'timezone_string', 'America/Toronto' );
		as_unschedule_all_actions( Scheduler::HOOK );
	}

	public function tear_down() {
		as_unschedule_all_actions( Scheduler::HOOK );
		delete_option( 'timezone_string' );
		$this->drop_table();
		parent::tear_down();
	}

	public function test_each_item_of_a_batch_gets_its_own_result() {
		$a = Products::simple( '10.00' );
		$b = Products::simple( '20.00' );
		$c = Products::simple( '30.00' );
		$p = $this->preview(
			array(
				$this->rule( $a, 'raise_percent', '10' ),
				$this->fixed( $b, '25.00' ),
				$this->rule( $c, 'lower_amount', '5' ),
			)
		);
		$this->assertSame( '11.00', $p['rows'][0]['new_price'] );
		$this->assertSame( '25.00', $p['rows'][1]['new_price'] );
		$this->assertSame( '25.00', $p['rows'][2]['new_price'] );
		$this->assertSame(
			array(
				'type'  => 'raise_percent',
				'value' => '10',
			),
			$p['rows'][0]['rule']
		);
		$this->assertArrayNotHasKey( 'rule', $p['rows'][1] );
		$this->assertSame( 3, $p['valid_count'] );
	}

	public function test_a_rule_starts_from_the_waiting_change() {
		$id = Products::simple( '10.00' );
		ChangeTable::insert(
			array(
				'product_id' => $id,
				'old_price'  => '10.00',
				'new_price'  => '12.00',
				'run_at_gmt' => '2027-01-20 14:00:00',
			)
		);
		$p = $this->preview( array( $this->rule( $id, 'raise_percent', '10' ) ), '2027-02-01' );
		$this->assertSame( '12.00', $p['rows'][0]['old_price'] );
		$this->assertSame( '13.20', $p['rows'][0]['new_price'] );
	}

	public function test_only_the_fixed_price_is_stored() {
		$id    = Products::simple( '10.00' );
		$items = array( $this->rule( $id, 'raise_percent', '10' ) );
		$p     = $this->preview( $items );
		$res   = $this->confirm( $items, $p );
		$this->assertSame( 1, $res['saved'] );
		$rows = ChangeTable::waiting_for_many( array( $id ) );
		$this->assertSame( '11.00', $rows[ $id ]['new_price'] );
		global $wpdb;
		$dump = wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Installer::table(), ARRAY_A ) ); // phpcs:ignore WordPress.DB
		$this->assertStringNotContainsString( 'raise_percent', (string) $dump );
		$this->assertStringNotContainsString( 'raise_percent', (string) wp_json_encode( wp_load_alloptions() ) );
	}

	public function test_a_price_edited_after_the_preview_is_a_stale_preview() {
		$id    = Products::simple( '10.00' );
		$items = array( $this->rule( $id, 'raise_percent', '10' ) );
		$p     = $this->preview( $items );
		$prod  = wc_get_product( $id );
		$prod->set_regular_price( '20.00' );
		$prod->save();
		$res = $this->confirm( $items, $p );
		$this->assertSame( 'stale', $res['status'] );
		$this->assertTrue( $res['preview']['rows'][0]['changed'] );
		$this->assertSame( '22.00', $res['preview']['rows'][0]['new_price'] );
		$this->assertSame( 0, array_sum( ChangeTable::count_by_status() ) );
	}

	public function test_a_product_without_a_regular_price_is_refused() {
		$id = Products::no_price();
		$p  = $this->preview( array( $this->rule( $id, 'raise_percent', '10' ) ) );
		$this->assertSame( array( 'This product has no regular price to calculate from.' ), $p['rows'][0]['errors'] );
		$this->assertSame( 0, $p['valid_count'] );
	}

	public function test_a_bad_rule_value_and_a_zero_result_are_refused() {
		$id = Products::simple( '10.00' );
		$p  = $this->preview(
			array(
				$this->rule( $id, 'raise_percent', '0' ),
				$this->rule( Products::simple( '10.00' ), 'lower_amount', '10' ),
			)
		);
		$this->assertSame( array( 'Enter the rule as a number greater than zero.' ), $p['rows'][0]['errors'] );
		$this->assertSame( array( 'The rule would make the price zero or less.' ), $p['rows'][1]['errors'] );
	}

	public function test_a_rule_below_the_sale_price_gets_the_sale_refusal() {
		$id = Products::simple( '10.00', '8.00' );
		$p  = $this->preview( array( $this->rule( $id, 'lower_percent', '30' ) ) );
		$this->assertSame( array( 'The sale price would be higher than this price' ), $p['rows'][0]['errors'] );
	}

	private function rule( int $id, string $type, string $value ): array {
		return array(
			'product_id' => $id,
			'rule'       => array(
				'type'  => $type,
				'value' => $value,
			),
		);
	}

	private function fixed( int $id, string $price ): array {
		return array(
			'product_id' => $id,
			'new_price'  => $price,
		);
	}

	private function preview( array $items, string $date = '2027-01-03' ): array {
		return Planner::preview( $items, $date, '09:00', null, $this->now() );
	}

	private function confirm( array $items, array $p, string $date = '2027-01-03' ): array {
		$shown = array();
		foreach ( $p['rows'] as $row ) {
			$shown[ $row['product_id'] ] = $row['old_price'];
		}
		return Scheduler::confirm(
			array(
				'batch_id' => $p['batch_id'],
				'date'     => $date,
				'time'     => '09:00',
				'items'    => $items,
				'shown'    => $shown,
				'token'    => $p['token'],
			),
			1,
			$this->now()
		);
	}

	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-01-01 12:00:00', new DateTimeZone( 'UTC' ) );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
