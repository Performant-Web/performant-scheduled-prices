<?php
/**
 * Tests for the change planner.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Planner;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\Planner (SPEC §9, F1, F2).
 */
class PlannerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		update_option( 'timezone_string', 'America/Toronto' );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_preview_of_a_batch_stores_nothing() {
		$items = array();
		foreach ( Products::batch( 14 ) as $id ) {
			$items[] = array(
				'product_id' => $id,
				'new_price'  => '20.00',
			);
		}
		wp_salt( 'auth' ); // Core saves its salts on first use; that is not the planner.
		$before = $this->counts();
		$p      = Planner::preview( $items, '2027-01-03', '09:00', null, $this->now() );

		$this->assertCount( 14, $p['rows'] );
		$this->assertSame( '3 Jan 2027, 09:00 (UTC-05:00)', $p['when'] );
		$this->assertSame( '14 products change on 3 Jan 2027, 09:00', $p['summary'] );
		$this->assertSame( 'Lab batch 01', $p['rows'][0]['name'] );
		$this->assertSame( '5.00', $p['rows'][0]['old_price'] );
		$this->assertSame( '20.00', $p['rows'][0]['new_price'] );
		$this->assertSame( $before, $this->counts() );
		$this->assertFalse( has_action( 'perfsp_apply_change' ) );
		$this->assertFalse( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'perfsp_apply_change' ) );
	}

	public function test_sale_product_warning_and_error() {
		$id = Products::simple( '10.00', '8.00' );
		$ok = Planner::preview( array( $this->item( $id, '12.00' ) ), '2027-01-03', '09:00', null, $this->now() );
		$this->assertSame( array( 'On sale: the sale price stays as it is.' ), $ok['rows'][0]['warnings'] );
		$this->assertSame( array(), $ok['rows'][0]['errors'] );
		$this->assertSame( 1, $ok['valid_count'] );

		foreach ( array( '8.00', '7.00' ) as $price ) {
			$bad = Planner::preview( array( $this->item( $id, $price ) ), '2027-01-03', '09:00', null, $this->now() );
			$this->assertContains( 'The sale price would be higher than this price', $bad['rows'][0]['errors'] );
			$this->assertSame( 0, $bad['valid_count'] );
			$this->assertSame( 'No product can change: fix the rows marked.', $bad['summary'] );
		}
	}

	public function test_refusals() {
		$id = Products::simple();
		$p  = Planner::preview( array( $this->item( $id, '12' ) ), '2027-01-01', '06:00', null, $this->now() );
		$this->assertSame( 'Choose a time in the future.', $p->get_error_message() );

		$many = array_fill( 0, 201, $this->item( $id, '12' ) );
		$this->assertSame( 'perfsp_batch_too_big', Planner::preview( $many, '2027-01-03', '09:00', null, $this->now() )->get_error_code() );
		$this->assertSame( 'perfsp_batch_empty', Planner::preview( array(), '2027-01-03', '09:00', null, $this->now() )->get_error_code() );
	}

	public function test_duplicate_and_variable_parent() {
		$id  = Products::simple();
		$var = Products::variable();
		$p   = Planner::preview(
			array( $this->item( $id, '12' ), $this->item( $id, '13' ), $this->item( $var['parent'], '14' ) ),
			'2027-01-03',
			'09:00',
			null,
			$this->now()
		);
		$this->assertSame( array(), $p['rows'][0]['errors'] );
		$this->assertContains( 'Listed twice in this batch.', $p['rows'][1]['errors'] );
		$this->assertContains( 'Choose one of this product\'s variations instead.', $p['rows'][2]['errors'] );
	}

	public function test_verify_and_mark_changed() {
		$ids = Products::batch( 2 );
		$p   = Planner::preview( array( $this->item( $ids[0], '20' ), $this->item( $ids[1], '21' ) ), '2027-01-03', '09:00', null, $this->now() );
		$in  = array(
			'batch_id'   => $p['batch_id'],
			'run_at_gmt' => $p['run_at_gmt'],
			'rows'       => $p['rows'],
		);
		$this->assertTrue( Planner::verify( $in, $p['token'] ) );

		$tampered = array(
			'rows.0.new_price' => '19',
			'rows.1.old_price' => '1',
			'run_at_gmt'       => '2027-01-03 15:00:00',
			'batch_id'         => 'other',
		);
		foreach ( $tampered as $path => $value ) {
			$alt  = $in;
			$keys = explode( '.', $path );
			if ( 3 === count( $keys ) ) {
				$alt[ $keys[0] ][ (int) $keys[1] ][ $keys[2] ] = $value;
			} else {
				$alt[ $keys[0] ] = $value;
			}
			$this->assertFalse( Planner::verify( $alt, $p['token'] ), $path );
		}

		$marked = Planner::mark_changed(
			$p,
			array(
				$ids[0] => '5.00',
				$ids[1] => '99.00',
			)
		);
		$this->assertFalse( $marked['rows'][0]['changed'] );
		$this->assertTrue( $marked['rows'][1]['changed'] );
	}

	private function item( int $id, string $price ): array {
		return array(
			'product_id' => $id,
			'new_price'  => $price,
		);
	}

	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-01-01 12:00:00', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Row counts of the change and options tables.
	 *
	 * @return array
	 */
	private function counts(): array {
		global $wpdb;
		return array(
			(int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ), // phpcs:ignore WordPress.DB
			implode( ',', $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} ORDER BY option_name" ) ), // phpcs:ignore WordPress.DB
		);
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
