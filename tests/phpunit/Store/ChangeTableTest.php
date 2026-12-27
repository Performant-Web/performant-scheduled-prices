<?php
/**
 * Tests for the changes table's data access.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Store;

use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_UnitTestCase;

/**
 * Covers Store\ChangeTable (SPEC §9).
 */
class ChangeTableTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Real tables, so SHOW TABLES and DROP behave as in production.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_insert_then_get_returns_typed_columns_and_exact_prices() {
		$id  = ChangeTable::insert(
			array(
				'product_id' => '42',
				'new_price'  => '1234.5',
				'old_price'  => '0',
				'run_at_gmt' => '2030-01-01 10:00:00',
				'status'     => 'applied',
				'bogus'      => 'x',
			)
		);
		$row = ChangeTable::get( $id );

		$this->assertGreaterThan( 0, $id );
		$this->assertSame( $id, $row['id'] );
		$this->assertSame( 42, $row['product_id'] );
		$this->assertSame( 0, $row['parent_id'] );
		$this->assertSame( 0, $row['created_by'] );
		$this->assertSame( '1234.5', $row['new_price'] );
		$this->assertSame( '0', $row['old_price'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertNull( $row['applied_at_gmt'] );
		$this->assertNotSame( '', $row['created_gmt'] );
		$this->assertCount( 15, $row );
		$this->assertNull( ChangeTable::get( $id + 100 ) );
	}

	public function test_long_name_is_cut_to_200_characters() {
		$id = $this->add( 1, array( 'product_name' => str_repeat( 'é', 250 ) ) );
		$this->assertSame( 200, mb_strlen( ChangeTable::get( $id )['product_name'] ) );
	}

	public function test_missing_table_is_quiet() {
		$this->drop_table();

		$this->assertSame( 0, $this->add( 1 ) );
		$this->assertNull( ChangeTable::get( 1 ) );
		$this->assertSame( array(), ChangeTable::query( array( 'statuses' => array( 'pending' ) ) ) );
		$this->assertSame( 0, ChangeTable::count( array( 'pending' ) ) );
		$this->assertFalse( ChangeTable::transition( 1, 'pending', 'applying' ) );
	}

	public function test_waiting_for_finds_only_pending_and_applying() {
		$statuses = array( 'pending', 'applying', 'applied', 'skipped', 'cancelled', 'undone' );
		foreach ( $statuses as $i => $status ) {
			$id = $this->add( 100 + $i );
			ChangeTable::transition( $id, 'pending', $status );
		}
		$this->assertSame( 'pending', ChangeTable::waiting_for( 100 )['status'] );
		$this->assertSame( 'applying', ChangeTable::waiting_for( 101 )['status'] );
		foreach ( array( 102, 103, 104, 105 ) as $product_id ) {
			$this->assertNull( ChangeTable::waiting_for( $product_id ) );
		}
		$this->assertSame( array( 100, 101 ), array_keys( ChangeTable::waiting_for_many( range( 100, 105 ) ) ) );
	}

	public function test_waiting_for_many_keeps_the_row_due_last() {
		foreach ( array( '2030-03-01', '2030-05-01', '2030-04-01' ) as $day ) {
			$this->add(
				7,
				array(
					'run_at_gmt' => $day . ' 10:00:00',
					'new_price'  => (int) substr( $day, 6, 1 ) . '.00',
				)
			);
		}
		$this->assertSame( '5.00', ChangeTable::waiting_for_many( array( 7 ) )[7]['new_price'] );
	}

	public function test_waiting_for_many_is_one_query() {
		global $wpdb;
		$this->add( 5 );
		$before = $wpdb->num_queries;
		$found  = ChangeTable::waiting_for_many( range( 1, 200 ) );

		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame( array( 5 ), array_keys( $found ) );
	}

	public function test_transition_is_conditional() {
		$id = $this->add( 1 );

		$this->assertTrue( ChangeTable::transition( $id, 'pending', 'applying' ) );
		$this->assertFalse( ChangeTable::transition( $id, 'pending', 'applying' ) );
		$this->assertSame( 'applying', ChangeTable::get( $id )['status'] );

		$fields = array(
			'applied_at_gmt'    => '2030-01-01 10:00:01',
			'applied_old_price' => '9.90',
		);
		$this->assertTrue( ChangeTable::transition( $id, 'applying', 'applied', $fields ) );
		$this->assertFalse( ChangeTable::transition( $id, 'pending', 'cancelled' ) );
		$row = ChangeTable::get( $id );
		$this->assertSame( 'applied', $row['status'] );
		$this->assertSame( '2030-01-01 10:00:01', $row['applied_at_gmt'] );
		$this->assertSame( '9.90', $row['applied_old_price'] );
	}

	public function test_transition_rejects_unknown_field() {
		$id = $this->add( 1 );
		$this->expectException( \InvalidArgumentException::class );
		ChangeTable::transition( $id, 'pending', 'applying', array( 'new_price' => '1' ) );
	}

	public function test_query_orders_and_pages_and_counts() {
		$late   = $this->add( 1, array( 'run_at_gmt' => '2030-01-02 00:00:00' ) );
		$first  = $this->add( 2, array( 'run_at_gmt' => '2030-01-01 00:00:00' ) );
		$second = $this->add( 3, array( 'run_at_gmt' => '2030-01-01 00:00:00' ) );
		$args   = array( 'statuses' => array( 'pending' ) );

		$ids = wp_list_pluck( ChangeTable::query( $args ), 'id' );
		$this->assertSame( array( $first, $second, $late ), $ids );
		$paged = array(
			'statuses' => array( 'pending' ),
			'per_page' => 2,
			'page'     => 2,
		);
		$page  = ChangeTable::query( $paged );
		$this->assertSame( array( $late ), wp_list_pluck( $page, 'id' ) );

		$counts = ChangeTable::count_by_status();
		$this->assertSame( array( 'pending', 'applying', 'applied', 'skipped', 'cancelled', 'undone' ), array_keys( $counts ) );
		$this->assertSame( 3, $counts['pending'] );
		$this->assertSame( 3, ChangeTable::count( array( 'pending', 'applying' ) ) );
	}

	public function test_delete_settled_before_removes_only_settled_rows_due_before_cutoff() {
		foreach ( array( 'pending', 'applying', 'applied', 'skipped', 'cancelled', 'undone' ) as $i => $status ) {
			$this->add_with_status( 200 + $i, $status, '2029-01-01 00:00:00' );
		}
		$future = $this->add_with_status( 210, 'applied', '2031-01-01 00:00:00' );

		$deleted = ChangeTable::delete_settled_before( '2030-01-01 00:00:00', 100 );

		$this->assertSame( 4, $deleted );
		$all  = array(
			'statuses' => array( 'pending', 'applying', 'applied', 'skipped', 'cancelled', 'undone' ),
			'per_page' => 100,
		);
		$left = wp_list_pluck( ChangeTable::query( $all ), 'status' );
		sort( $left );
		$this->assertSame( array( 'applied', 'applying', 'pending' ), $left );
		$this->assertNotNull( ChangeTable::get( $future ) );
	}

	public function test_delete_settled_before_stops_at_limit() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->add_with_status( 300 + $i, 'applied', '2029-01-01 00:00:00' );
		}

		$this->assertSame( 2, ChangeTable::delete_settled_before( '2030-01-01 00:00:00', 2 ) );
		$this->assertSame( 3, ChangeTable::count( array( 'applied' ) ) );
		$this->assertSame( 0, ChangeTable::delete_settled_before( '2030-01-01 00:00:00', 0 ) );
	}

	public function test_delete_oldest_settled_takes_oldest_by_due_time_then_id() {
		$first         = $this->add_with_status( 400, 'applied', '2030-01-01 00:00:00' );
		$second        = $this->add_with_status( 401, 'skipped', '2030-01-01 00:00:00' );
		$late          = $this->add_with_status( 402, 'cancelled', '2030-01-02 00:00:00' );
		$older_waiting = $this->add( 403, array( 'run_at_gmt' => '2029-01-01 00:00:00' ) );

		$this->assertSame( 2, ChangeTable::delete_oldest_settled( 2 ) );

		$this->assertNull( ChangeTable::get( $first ) );
		$this->assertNull( ChangeTable::get( $second ) );
		$this->assertNotNull( ChangeTable::get( $late ) );
		$this->assertNotNull( ChangeTable::get( $older_waiting ) );
	}

	public function test_delete_oldest_settled_never_takes_waiting_rows() {
		$this->add_with_status( 500, 'pending', '2020-01-01 00:00:00' );
		$this->add_with_status( 501, 'applying', '2020-01-01 00:00:00' );

		$this->assertSame( 0, ChangeTable::delete_oldest_settled( 10 ) );
		$this->assertSame( 0, ChangeTable::delete_oldest_settled( 0 ) );
		$this->assertSame( 2, ChangeTable::count( array( 'pending', 'applying' ) ) );
	}

	public function test_delete_methods_are_quiet_when_table_missing() {
		$this->drop_table();

		$this->assertSame( 0, ChangeTable::delete_settled_before( '2030-01-01 00:00:00', 10 ) );
		$this->assertSame( 0, ChangeTable::delete_oldest_settled( 10 ) );
	}

	private function add_with_status( int $product_id, string $status, string $run_at_gmt ): int {
		$id = $this->add( $product_id, array( 'run_at_gmt' => $run_at_gmt ) );
		if ( 'pending' !== $status ) {
			ChangeTable::transition( $id, 'pending', $status );
		}
		return $id;
	}

	private function add( int $product_id, array $extra = array() ): int {
		$defaults = array(
			'product_id' => $product_id,
			'new_price'  => '10.00',
			'run_at_gmt' => '2030-01-01 10:00:00',
		);
		return ChangeTable::insert( array_merge( $defaults, $extra ) );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}

	public function test_export_page_returns_500_rows_in_order_and_nothing_past_the_end() {
		global $wpdb;
		$table  = Installer::table();
		$values = array();
		for ( $i = 1; $i <= 520; $i++ ) {
			$values[] = $wpdb->prepare( '(%d, %s, %s, %s)', $i, 'pending', '1', gmdate( 'Y-m-d H:i:s', 1900000000 + $i * 60 ) );
		}
		$wpdb->query( "INSERT INTO {$table} (product_id, status, new_price, run_at_gmt) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB

		$first  = ChangeTable::export_page( array( 'pending' ), 'ASC', 1 );
		$second = ChangeTable::export_page( array( 'pending' ), 'ASC', 2 );
		$desc   = ChangeTable::export_page( array( 'pending' ), 'DESC', 1 );

		$this->assertCount( 500, $first );
		$this->assertSame( 1, $first[0]['product_id'] );
		$this->assertCount( 20, $second );
		$this->assertSame( 501, $second[0]['product_id'] );
		$this->assertCount( 500, $desc );
		$this->assertSame( 520, $desc[0]['product_id'] );
		$this->assertSame( array(), ChangeTable::export_page( array( 'pending' ), 'ASC', 3 ) );
	}
}
