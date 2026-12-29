<?php
/**
 * Tests for applying, cancelling and undoing chained changes (F10, apply half).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use ActionScheduler;
use ActionScheduler_Store;
use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Change\Canceller;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Change\Undoer;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers the apply half of F10.
 */
class ChainApplyTest extends WP_UnitTestCase {

	/**
	 * The store use_db_store() replaced, to put back.
	 *
	 * @var ActionScheduler_Store|null
	 */
	private $old_store = null;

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
		as_unschedule_all_actions( Scheduler::HOOK );
	}

	public function tear_down() {
		if ( null !== $this->old_store ) {
			$prop = new \ReflectionProperty( ActionScheduler_Store::class, 'store' );
			$prop->setAccessible( true );
			$prop->setValue( null, $this->old_store );
			$this->old_store = null;
		}
		as_unschedule_all_actions( Scheduler::HOOK );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_both_apply_in_order_and_a_second_run_writes_nothing() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id );
		$a   = $ids[0];
		$b   = $ids[1];

		$this->assertSame( 'applied', Applier::run( $a ) );
		$this->assertSame( 'applied', Applier::run( $b ) );
		$this->assertSame( '14.00', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( 'applied', ChangeTable::get( $a )['status'] );
		$this->assertSame( 'applied', ChangeTable::get( $b )['status'] );

		$this->assertSame( 'not_claimed', Applier::run( $a ) );
		$this->assertSame( 'not_claimed', Applier::run( $b ) );
		$this->assertSame( '14.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_a_hand_edit_skips_the_first_and_so_the_second() {
		$id      = Products::simple( '10.00' );
		$ids     = $this->chain( $id );
		$a       = $ids[0];
		$b       = $ids[1];
		$product = wc_get_product( $id );
		$product->set_regular_price( '11.00' );
		$product->save();

		$this->assertSame( 'skipped', Applier::run( $a ) );
		$this->assertSame( 'skipped', Applier::run( $b ) );

		$this->assertStringStartsWith( 'Price was edited', ChangeTable::get( $a )['reason'] );
		$this->assertSame( 'The change before it did not apply', ChangeTable::get( $b )['reason'] );
		$this->assertSame( '11.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_the_second_run_early_goes_back_to_pending_with_a_new_action() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id );
		$a   = $ids[0];
		$b   = $ids[1];

		$this->assertSame( 'not_claimed', Applier::run( $b ) );
		$this->assertSame( 'pending', ChangeTable::get( $b )['status'] );
		$this->assertTrue( (bool) as_has_scheduled_action( Scheduler::HOOK, array( $b ), Scheduler::GROUP ) );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );

		$this->assertSame( 'applied', Applier::run( $a ) );
		$this->assertSame( 'applied', Applier::run( $b ) );
		$this->assertSame( '14.00', wc_get_product( $id )->get_regular_price() );
	}

	/**
	 * The put-back runs inside the action for the same change, so that action is still in-progress when
	 * Action Scheduler is asked for a new unique one. The runner claims the action first, as on a live site.
	 *
	 * Why the new action must be a new row: Action Scheduler 4.2.0 (WooCommerce's bundled copy,
	 * classes/data-stores/ActionScheduler_DBStore.php) guards a unique insert with
	 * build_where_clause_for_insert() (lines 292-326), which selects an existing row whose status is
	 * STATUS_PENDING *or* STATUS_RUNNING with the same hook, group_id and args. The running action would match,
	 * so a unique put-back is refused and returns 0. The put-back must therefore be scheduled non-unique, and
	 * only when no pending action exists for the row.
	 *
	 * Why this test forces ActionScheduler_DBStore: PHPUnit loads ActionScheduler_HybridStore, which has no
	 * save_unique_action(). ActionScheduler_ActionFactory::store_unique_action() then falls back to find_action()
	 * for a PENDING row only, so an in-progress action never blocks and the insert is not unique at all (the
	 * SQL carries no unique_key and `WHERE ( SELECT NULL FROM DUAL ) IS NULL`). The live site uses the DB store.
	 */
	public function test_the_put_back_gets_a_new_action_when_the_runner_runs_the_second_change() {
		$this->use_db_store();
		$id        = Products::simple( '10.00' );
		$ids       = $this->chain( $id );
		$b         = $ids[1];
		$action_id = $this->pending_action_id( $b );
		$seen      = null;
		$record    = static function () use ( &$seen, $action_id ) {
			$seen = ActionScheduler::store()->get_status( $action_id );
		};
		add_action( Scheduler::HOOK, $record, 1 );

		ActionScheduler::runner()->process_action( $action_id, 'test' );
		remove_action( Scheduler::HOOK, $record, 1 );

		$this->assertSame( ActionScheduler_Store::STATUS_RUNNING, $seen, 'The action must be in-progress while the put-back runs.' );
		$this->assertSame( 'pending', ChangeTable::get( $b )['status'] );
		$this->assertTrue( (bool) as_has_scheduled_action( Scheduler::HOOK, array( $b ), Scheduler::GROUP ) );
		$this->assertNotSame( $action_id, $this->pending_action_id( $b ), 'The new action must be a new row, not the one that ran.' );
		$pending = as_get_scheduled_actions(
			array(
				'hook'   => Scheduler::HOOK,
				'args'   => array( $b ),
				'group'  => Scheduler::GROUP,
				'status' => 'pending',
			),
			ARRAY_A
		);
		$this->assertCount( 1, $pending, 'Exactly one pending action for the change.' );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_two_pending_actions_for_one_change_apply_it_once() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id );
		$a   = $ids[0];
		as_unschedule_all_actions( Scheduler::HOOK, array( $a ), Scheduler::GROUP );
		as_schedule_single_action( time() - 60, Scheduler::HOOK, array( $a ), Scheduler::GROUP, true );
		as_schedule_single_action( time() - 60, Scheduler::HOOK, array( $a ), Scheduler::GROUP, false );
		$pending = ActionScheduler::store()->query_actions(
			array(
				'hook'   => Scheduler::HOOK,
				'args'   => array( $a ),
				'group'  => Scheduler::GROUP,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		);
		$this->assertCount( 2, $pending );

		$writes = 0;
		$count  = static function () use ( &$writes, $id ) {
			$args = func_get_args();
			if ( (int) $args[1] === $id && '_regular_price' === $args[2] ) {
				++$writes;
			}
		};
		add_action( 'updated_post_meta', $count, 10, 4 );
		ActionScheduler::runner()->process_action( (int) $pending[0], 'test' );
		ActionScheduler::runner()->process_action( (int) $pending[1], 'test' );
		remove_action( 'updated_post_meta', $count, 10 );

		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( 1, $writes, 'The regular price is written once.' );
		$this->assertSame( ChangeTable::APPLIED, ChangeTable::get( $a )['status'] );
		$this->assertSame( Applier::NOT_CLAIMED, Applier::run( $a ) );
	}

	/**
	 * Make Action Scheduler use the DB store for this test, as a live site does, and put the old store back after.
	 */
	private function use_db_store(): void {
		$prop = new \ReflectionProperty( ActionScheduler_Store::class, 'store' );
		$prop->setAccessible( true );
		$this->old_store = $prop->getValue();
		$prop->setValue( null, new \ActionScheduler_DBStore() );
	}

	public function test_undo_of_the_first_is_refused_after_the_second_applied() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id );
		$a   = $ids[0];
		$b   = $ids[1];
		Applier::run( $a );
		Applier::run( $b );

		$result = Undoer::undo( $a );

		$this->assertWPError( $result );
		$this->assertSame( 'The price changed since (now 14.00).', $result->get_error_message() );
		$this->assertSame( '14.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_a_cancel_in_the_middle_is_refused_until_the_later_ones_are_cancelled() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id, true );
		$a   = $ids[0];
		$b   = $ids[1];
		$c   = $ids[2];

		$refused = Canceller::cancel( $b );
		$this->assertWPError( $refused );
		$this->assertSame( 'perfsp_chain_later', $refused->get_error_code() );
		$this->assertSame( 'Cancel the later changes first.', $refused->get_error_message() );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
		$this->assertSame( 'pending', ChangeTable::get( $b )['status'] );
		$this->assertTrue( (bool) as_has_scheduled_action( Scheduler::HOOK, array( $b ), Scheduler::GROUP ) );

		$this->assertTrue( Canceller::cancel( $c ) );
		$this->assertTrue( Canceller::cancel( $b ) );
		$this->assertSame( 'applied', Applier::run( $a ) );
		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
	}

	/**
	 * Two (or three) chained rows 10 → 12 → 14 (→ 16), each with an action.
	 *
	 * @param int  $id    Product id.
	 * @param bool $third Add a third.
	 * @return int[]
	 */
	private function chain( int $id, bool $third = false ): array {
		$steps = array(
			array( '10.00', '12.00', '2027-02-01 14:00:00' ),
			array( '12.00', '14.00', '2027-03-01 14:00:00' ),
		);
		if ( $third ) {
			$steps[] = array( '14.00', '16.00', '2027-04-01 14:00:00' );
		}
		$ids = array();
		foreach ( $steps as $i => $step ) {
			$row   = ChangeTable::insert(
				array(
					'product_id'  => $id,
					'old_price'   => $step[0],
					'new_price'   => $step[1],
					'run_at_gmt'  => $step[2],
					'created_gmt' => gmdate( 'Y-m-d H:i:s', 1000000 + $i ),
				)
			);
			$ids[] = $row;
			as_schedule_single_action( strtotime( $step[2] . ' UTC' ), Scheduler::HOOK, array( $row ), Scheduler::GROUP, true );
		}
		return $ids;
	}

	/**
	 * The id of the pending Action Scheduler action for one change row.
	 *
	 * @param int $change_id The row id.
	 */
	private function pending_action_id( int $change_id ): int {
		$ids = ActionScheduler::store()->query_actions(
			array(
				'hook'   => Scheduler::HOOK,
				'args'   => array( $change_id ),
				'group'  => Scheduler::GROUP,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		);
		return (int) $ids[0];
	}

	private function drop_table(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Test cleanup.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( Installer::table() ) );
	}
}
