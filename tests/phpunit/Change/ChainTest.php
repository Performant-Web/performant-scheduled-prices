<?php
/**
 * Tests for chained changes: several waiting changes for one product (F10, scheduling half).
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
 * Covers the scheduling half of F10.
 */
class ChainTest extends WP_UnitTestCase {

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

	public function test_a_later_change_takes_the_waiting_new_price_as_its_old_price() {
		$id = $this->product_with_change( '12.00', '2027-02-01 14:00:00' );

		$row = $this->preview( $id, '14.00', '2027-03-01' )['rows'][0];
		$this->assertSame( array(), $row['errors'] );
		$this->assertSame( '12.00', $row['old_price'] );
		$this->assertSame( '14.00', $row['new_price'] );

		$out = $this->confirm( $id, '14.00', '2027-03-01' );
		$this->assertSame( 'saved', $out['status'] );
		$stored = ChangeTable::get( $out['change_ids'][0] );
		$this->assertSame( '12.00', $stored['old_price'] );
		$this->assertSame( '14.00', $stored['new_price'] );
		$this->assertSame( 2, ChangeTable::count( array( 'pending' ) ) );
	}

	public function test_a_time_not_after_the_waiting_change_is_refused() {
		$id = $this->product_with_change( '12.00', '2027-02-01 14:00:00' );

		foreach ( array( '2027-02-01', '2027-01-15' ) as $date ) {
			$errors = $this->preview( $id, '14.00', $date, '09:00' )['rows'][0]['errors'];
			$this->assertSame( array( 'Choose a time after the change already waiting (1 Feb 2027, 09:00).' ), $errors );
		}
	}

	public function test_a_third_change_follows_the_second() {
		$id = $this->product_with_change( '12.00', '2027-02-01 14:00:00' );
		$this->confirm( $id, '14.00', '2027-03-01' );

		$row = $this->preview( $id, '16.00', '2027-04-01' )['rows'][0];
		$this->assertSame( '14.00', $row['old_price'] );
		$this->assertSame( array(), $row['errors'] );
	}

	public function test_a_row_being_applied_counts_as_the_last_change() {
		$id  = $this->product_with_change( '12.00', '2027-02-01 14:00:00' );
		$row = ChangeTable::waiting_for( $id );
		ChangeTable::transition( (int) $row['id'], 'pending', 'applying' );

		$early = $this->preview( $id, '14.00', '2027-01-15' )['rows'][0];
		$this->assertStringStartsWith( 'Choose a time after', $early['errors'][0] );
		$later = $this->preview( $id, '14.00', '2027-03-01' )['rows'][0];
		$this->assertSame( '12.00', $later['old_price'] );
	}

	public function test_the_new_price_equal_to_the_waiting_one_is_refused_as_the_same() {
		$id = $this->product_with_change( '12.00', '2027-02-01 14:00:00' );
		$this->assertSame(
			array( 'The new price is the same as the current one.' ),
			$this->preview( $id, '12.00', '2027-03-01' )['rows'][0]['errors']
		);
	}

	private function product_with_change( string $price, string $run_at ): int {
		$id = Products::simple( '10.00' );
		ChangeTable::insert(
			array(
				'product_id' => $id,
				'old_price'  => '10.00',
				'new_price'  => $price,
				'run_at_gmt' => $run_at,
			)
		);
		return $id;
	}

	private function items( int $id, string $price ): array {
		return array(
			array(
				'product_id' => $id,
				'new_price'  => $price,
			),
		);
	}

	private function preview( int $id, string $price, string $date, string $time = '09:00' ): array {
		return Planner::preview( $this->items( $id, $price ), $date, $time, null, $this->now() );
	}

	private function confirm( int $id, string $price, string $date ): array {
		$p = $this->preview( $id, $price, $date );
		return Scheduler::confirm(
			array(
				'batch_id' => $p['batch_id'],
				'date'     => $date,
				'time'     => '09:00',
				'items'    => $this->items( $id, $price ),
				'shown'    => array( $id => $p['rows'][0]['old_price'] ),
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
