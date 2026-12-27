<?php
/**
 * Tests for Change\Canceller (SPEC §9 component 8, F5 criteria 2 and 5).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Change\Canceller;
use Performant\ScheduledPrices\Change\Claim;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Change\Validator;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\Canceller.
 */
class CancellerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
	}

	public function tear_down() {
		as_unschedule_all_actions( Scheduler::HOOK );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_a_pending_row_is_cancelled_unscheduled_and_never_applied() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		as_schedule_single_action( $this->time_at( '2030-01-01 09:00:00' )->getTimestamp(), Scheduler::HOOK, array( $row ), Scheduler::GROUP, true );

		$this->assertTrue( Canceller::cancel( $row ) );

		$this->assertSame( ChangeTable::CANCELLED, ChangeTable::get( $row )['status'] );
		$this->assertFalse( as_has_scheduled_action( Scheduler::HOOK, array( $row ), Scheduler::GROUP ) );
		$this->assertSame( Applier::NOT_CLAIMED, Applier::run( $row ) );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );
		$this->assertTrue( Validator::check_waiting( $id ) );
	}

	public function test_rows_that_are_not_waiting_return_409_and_stay_unchanged() {
		$statuses = array(
			ChangeTable::APPLIED,
			ChangeTable::SKIPPED,
			ChangeTable::CANCELLED,
			ChangeTable::UNDONE,
		);
		foreach ( $statuses as $status ) {
			$id  = Products::simple( '10.00' );
			$row = $this->add( $id, '10.00', '12.00' );
			ChangeTable::transition( $row, ChangeTable::PENDING, $status );

			$result = Canceller::cancel( $row );

			$this->assertWPError( $result, $status );
			$this->assertSame( 'perfsp_not_pending', $result->get_error_code() );
			$this->assertSame( 409, $result->get_error_data()['status'] );
			$this->assertSame( $status, ChangeTable::get( $row )['status'] );
		}
	}

	public function test_an_applying_row_claimed_a_minute_ago_is_not_cancelled() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		$now = $this->time_at( '2030-01-01 10:00:00' );
		Claim::claim( $row, $now->modify( '-60 seconds' ) );

		$result = Canceller::cancel( $row, $now );

		$this->assertSame( 'perfsp_not_pending', $result->get_error_code() );
		$this->assertSame( ChangeTable::APPLYING, ChangeTable::get( $row )['status'] );
	}

	public function test_an_applying_row_stuck_longer_than_the_limit_is_cancelled_with_a_reason() {
		$id      = Products::simple( '10.00' );
		$row     = $this->add( $id, '10.00', '12.00' );
		$claimed = $this->time_at( '2030-01-01 10:00:00' );
		Claim::claim( $row, $claimed );
		$now = $claimed->modify( '+' . ( Claim::stuck_after() + 1 ) . ' seconds' );

		$this->assertTrue( Canceller::cancel( $row, $now ) );

		$changed = ChangeTable::get( $row );
		$this->assertSame( ChangeTable::CANCELLED, $changed['status'] );
		$this->assertSame( "Cancelled after it didn't finish. Check the product's price.", $changed['reason'] );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( Applier::NOT_CLAIMED, Applier::run( $row, $now ) );
	}

	public function test_a_missing_row_returns_404() {
		$result = Canceller::cancel( 987654 );

		$this->assertWPError( $result );
		$this->assertSame( 'perfsp_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_cancel_in_the_middle_of_a_chain_is_409_through_the_route_and_403_for_a_subscriber() {
		$id    = Products::simple( '10.00' );
		$first = $this->add( $id, '10.00', '12.00' );
		$later = ChangeTable::insert(
			array(
				'product_id' => $id,
				'old_price'  => '12.00',
				'new_price'  => '14.00',
				'run_at_gmt' => '2030-02-01 09:00:00',
			)
		);
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $manager );
		$request  = new \WP_REST_Request( 'POST', '/performant-scheduled-prices/v1/changes/' . $first . '/cancel' );
		$response = rest_do_request( $request );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'Cancel the later changes first.', $response->get_data()['message'] );
		$this->assertSame( ChangeTable::PENDING, ChangeTable::get( $first )['status'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertSame( ChangeTable::PENDING, ChangeTable::get( $later )['status'] );
	}

	private function time_at( string $gmt ): DateTimeImmutable {
		return new DateTimeImmutable( $gmt, new DateTimeZone( 'UTC' ) );
	}

	private function add( int $product_id, string $old, string $new_price ): int {
		return ChangeTable::insert(
			array(
				'product_id' => $product_id,
				'old_price'  => $old,
				'new_price'  => $new_price,
				'run_at_gmt' => '2030-01-01 09:00:00',
			)
		);
	}

	private function drop_table(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Test cleanup.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( Installer::table() ) );
	}
}
