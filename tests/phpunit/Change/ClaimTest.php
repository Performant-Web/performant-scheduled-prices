<?php
/**
 * Tests for the atomic pending-to-applying claim (SPEC §9, §12 apply-once).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Claim;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_UnitTestCase;

/**
 * Covers Change\Claim.
 */
class ClaimTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
	}

	public function tear_down() {
		remove_all_filters( 'action_scheduler_timeout_period' );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_first_claim_moves_pending_to_applying_and_stores_the_time() {
		$id  = $this->add( 1 );
		$now = $this->time_at( '2030-01-01 10:00:00' );

		$this->assertTrue( Claim::claim( $id, $now ) );

		$row = ChangeTable::get( $id );
		$this->assertSame( 'applying', $row['status'] );
		$this->assertSame( '2030-01-01 10:00:00', $row['applied_at_gmt'] );
	}

	public function test_second_claim_returns_false_and_keeps_the_first_time() {
		$id = $this->add( 1 );
		Claim::claim( $id, $this->time_at( '2030-01-01 10:00:00' ) );

		$this->assertFalse( Claim::claim( $id, $this->time_at( '2030-01-01 10:05:00' ) ) );

		$this->assertSame( '2030-01-01 10:00:00', ChangeTable::get( $id )['applied_at_gmt'] );
	}

	public function test_claim_changes_nothing_for_settled_or_missing_rows() {
		foreach ( array( 'applied', 'skipped', 'cancelled', 'undone' ) as $status ) {
			$id = $this->add( 2 );
			ChangeTable::transition( $id, 'pending', $status );

			$this->assertFalse( Claim::claim( $id, $this->time_at( '2030-01-01 10:00:00' ) ), $status );

			$row = ChangeTable::get( $id );
			$this->assertSame( $status, $row['status'] );
			$this->assertNull( $row['applied_at_gmt'] );
		}
		$this->assertFalse( Claim::claim( 999999, $this->time_at( '2030-01-01 10:00:00' ) ) );
	}

	public function test_claim_is_one_update_guarded_by_pending_and_no_select_first() {
		$id     = $this->add( 3 );
		$seen   = array();
		$record = static function ( $sql ) use ( &$seen ) {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );

		Claim::claim( $id, $this->time_at( '2030-01-01 10:00:00' ) );

		remove_filter( 'query', $record );
		$on_table = array_values( array_filter( $seen, static fn( $sql ) => false !== strpos( $sql, Installer::table() ) ) );
		$this->assertCount( 1, $on_table, 'The claim must be a single statement on the table.' );
		$this->assertStringStartsWith( 'UPDATE ', $on_table[0] );
		$this->assertStringContainsString( "status = 'pending'", $on_table[0] );
	}

	public function test_stuck_limit_is_twice_action_scheduler_timeout() {
		$this->assertSame( 600, Claim::stuck_after() );

		add_filter( 'action_scheduler_timeout_period', static fn() => 60 );
		$this->assertSame( 120, Claim::stuck_after() );
	}

	public function test_applying_row_is_needs_a_look_only_after_the_limit() {
		$id = $this->add( 4 );
		Claim::claim( $id, $this->time_at( '2030-01-01 10:00:00' ) );
		$row = ChangeTable::get( $id );

		$this->assertFalse( Claim::needs_a_look( $row, $this->time_at( '2030-01-01 10:09:59' ) ) );
		$this->assertFalse( Claim::needs_a_look( $row, $this->time_at( '2030-01-01 10:10:00' ) ) );
		$this->assertTrue( Claim::needs_a_look( $row, $this->time_at( '2030-01-01 10:10:01' ) ) );
	}

	public function test_filtered_timeout_changes_the_limit() {
		add_filter( 'action_scheduler_timeout_period', static fn() => 60 );
		$id = $this->add( 5 );
		Claim::claim( $id, $this->time_at( '2030-01-01 10:00:00' ) );
		$row = ChangeTable::get( $id );

		$this->assertFalse( Claim::needs_a_look( $row, $this->time_at( '2030-01-01 10:02:00' ) ) );
		$this->assertTrue( Claim::needs_a_look( $row, $this->time_at( '2030-01-01 10:02:01' ) ) );
	}

	public function test_pending_and_applied_rows_are_never_needs_a_look() {
		$pending = $this->add( 6 );
		$applied = $this->add( 7 );
		Claim::claim( $applied, $this->time_at( '2030-01-01 10:00:00' ) );
		ChangeTable::transition( $applied, 'applying', 'applied' );

		$far_later = $this->time_at( '2031-01-01 00:00:00' );
		$this->assertFalse( Claim::needs_a_look( ChangeTable::get( $pending ), $far_later ) );
		$this->assertFalse( Claim::needs_a_look( ChangeTable::get( $applied ), $far_later ) );
	}

	private function time_at( string $gmt ): DateTimeImmutable {
		return new DateTimeImmutable( $gmt, new DateTimeZone( 'UTC' ) );
	}

	private function add( int $product_id ): int {
		return ChangeTable::insert(
			array(
				'product_id' => $product_id,
				'new_price'  => '10.00',
				'run_at_gmt' => '2030-01-01 09:00:00',
			)
		);
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
