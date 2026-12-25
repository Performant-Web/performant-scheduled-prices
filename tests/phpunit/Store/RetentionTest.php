<?php
/**
 * Tests for the nightly clean-up.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Store;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Store\Retention;
use WP_UnitTestCase;

/**
 * Covers Store\Retention (SPEC §9, F7).
 */
class RetentionTest extends WP_UnitTestCase {

	private const NOW = '2030-06-01 12:00:00';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( Retention::OPTION );
		Installer::install();
		$this->forget_exists();
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( Retention::OPTION );
		parent::tear_down();
	}

	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( self::NOW, new DateTimeZone( 'UTC' ) );
	}

	private function ago( int $days ): string {
		return $this->now()->modify( "-{$days} days" )->format( 'Y-m-d H:i:s' );
	}

	private function row( string $status, string $run_at ): int {
		$id = ChangeTable::insert(
			array(
				'product_id' => 1,
				'new_price'  => '5',
				'run_at_gmt' => $run_at,
			)
		);
		global $wpdb;
		$wpdb->update( Installer::table(), array( 'status' => $status ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test set-up.
		return $id;
	}

	/**
	 * Insert many rows with multi-row INSERTs.
	 *
	 * @param int    $count  Rows.
	 * @param string $status Status.
	 * @param string $start  First run_at_gmt; each row is one second later.
	 */
	private function bulk( int $count, string $status, string $start ): void {
		global $wpdb;
		$table = Installer::table();
		$base  = strtotime( $start . ' UTC' );
		for ( $i = 0; $i < $count; $i += 1000 ) {
			$values = array();
			$end    = min( $count, $i + 1000 );
			for ( $j = $i; $j < $end; $j++ ) {
				$values[] = $wpdb->prepare( "(1, 0, '', '', '5', %s, '', %s, '', '', '', 0, %s)", gmdate( 'Y-m-d H:i:s', $base + $j ), $status, self::NOW ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			$wpdb->query( "INSERT INTO {$table} (product_id, parent_id, product_name, old_price, new_price, run_at_gmt, store_tz, status, reason, applied_old_price, batch_id, created_by, created_gmt) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
	}

	public function test_age_deletes_settled_rows_past_a_year_and_keeps_waiting_ones() {
		$old    = $this->row( 'applied', $this->ago( 366 ) );
		$recent = $this->row( 'undone', $this->ago( 364 ) );
		$pend   = $this->row( 'pending', $this->ago( 1000 ) );
		$apply  = $this->row( 'applying', $this->ago( 1000 ) );

		$this->assertSame( 1, Retention::run( $this->now() ) );
		$this->assertNull( ChangeTable::get( $old ) );
		$this->assertNotNull( ChangeTable::get( $recent ) );
		$this->assertNotNull( ChangeTable::get( $pend ) );
		$this->assertNotNull( ChangeTable::get( $apply ) );
	}

	public function test_days_option_is_used_and_invalid_values_give_365() {
		update_option( Retention::OPTION, 30 );
		$this->assertSame( 30, Retention::days() );
		$old = $this->row( 'skipped', $this->ago( 31 ) );
		Retention::run( $this->now() );
		$this->assertNull( ChangeTable::get( $old ) );

		foreach ( array( 0, -5, 'abc', 3651, '' ) as $bad ) {
			update_option( Retention::OPTION, $bad );
			$this->assertSame( 365, Retention::days() );
		}
	}

	public function test_cap_removes_the_oldest_by_run_at() {
		$this->bulk( 10050, 'applied', $this->ago( 10 ) );
		$pend = $this->row( 'pending', $this->ago( 400 ) );

		$this->assertSame( 50, Retention::run( $this->now() ) );
		$this->assertSame( 10000, ChangeTable::count( ChangeTable::SETTLED ) );
		$this->assertNotNull( ChangeTable::get( $pend ) );
		$oldest = ChangeTable::query(
			array(
				'statuses' => array( 'applied' ),
				'per_page' => 1,
			)
		);
		$this->assertSame( gmdate( 'Y-m-d H:i:s', strtotime( $this->ago( 10 ) . ' UTC' ) + 50 ), $oldest[0]['run_at_gmt'] );
	}

	public function test_old_rows_go_in_batches_of_500_and_the_time_limit_stops_work() {
		global $wpdb;
		$this->bulk( 10000, 'applied', $this->ago( 500 ) );

		$this->assertSame( 500, Retention::run( $this->now(), 0 ) );
		$this->assertSame( 9500, ChangeTable::count( ChangeTable::SETTLED ) );

		$wpdb->queries = array();
		$wpdb->flush();
		$wpdb->save_queries = true;
		$this->assertSame( 9500, Retention::run( $this->now() ) );
		$this->assertSame( 0, ChangeTable::count( ChangeTable::SETTLED ) );
		$deletes = array_filter(
			$wpdb->queries,
			static function ( $q ) {
				return 0 === strpos( $q[0], 'DELETE' );
			}
		);
		$this->assertCount( 20, $deletes );
		foreach ( $deletes as $q ) {
			$this->assertStringContainsString( 'LIMIT 500', $q[0] );
		}
	}

	public function test_cleanup_action_runs_it() {
		$old = $this->row( 'applied', gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) );
		do_action( 'perfsp_cleanup' );
		$this->assertNull( ChangeTable::get( $old ) );
	}

	public function test_missing_table_does_nothing() {
		$this->drop_table();
		$this->forget_exists();
		$this->assertSame( 0, Retention::run( $this->now() ) );
	}

	/**
	 * Clear ChangeTable's per-request table check.
	 */
	private function forget_exists(): void {
		$property = new \ReflectionProperty( ChangeTable::class, 'exists' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
}
