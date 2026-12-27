<?php
/**
 * Tests for the change scheduler.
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
 * Covers Change\Scheduler (SPEC §9, F1, F2, §14).
 */
class SchedulerTest extends WP_UnitTestCase {

	/**
	 * Outside requests seen.
	 *
	 * @var int
	 */
	private $http_calls = 0;

	/**
	 * Product whose action Action Scheduler is made to refuse.
	 *
	 * @var int
	 */
	private $refused_product = 0;

	/**
	 * A second database connection holding the schedule lock, or null.
	 *
	 * @var ?\mysqli
	 */
	private $lock_db = null;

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
		$this->http_calls = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
	}

	public function tear_down() {
		if ( $this->lock_db ) {
			$this->lock_db->close(); // Closing the session frees any lock it still holds.
		}
		as_unschedule_all_actions( Scheduler::HOOK );
		remove_filter( 'pre_as_schedule_single_action', array( $this, 'refuse_action_for_refused_product' ), 10 );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_confirm_stores_a_row_and_one_action() {
		$id    = Products::simple( '10.00' );
		$input = $this->input( array( $id => '12.00' ) );
		$out   = Scheduler::confirm( $input, 7, $this->now() );

		$this->assertSame( 'saved', $out['status'] );
		$this->assertSame( 1, $out['saved'] );
		$this->assertSame( array(), $out['not_saved'] );
		$row = ChangeTable::get( $out['change_ids'][0] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( $id, $row['product_id'] );
		$this->assertSame( '10.00', $row['old_price'] );
		$this->assertSame( '12.00', $row['new_price'] );
		$this->assertSame( '2027-01-03 14:00:00', $row['run_at_gmt'] );
		$this->assertSame( 'America/Toronto', $row['store_tz'] );
		$this->assertSame( 7, $row['created_by'] );
		$this->assertSame( $input['batch_id'], $row['batch_id'] );
		$this->assertNotSame( '', $row['product_name'] );

		$actions = as_get_scheduled_actions(
			array(
				'hook'   => Scheduler::HOOK,
				'group'  => Scheduler::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $actions );
		$action = \ActionScheduler::store()->fetch_action( $actions[0] );
		$this->assertSame( array( $row['id'] ), $action->get_args() );
		$this->assertSame( strtotime( '2027-01-03 14:00:00 UTC' ), $action->get_schedule()->get_date()->getTimestamp() );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_no_save_without_confirm() {
		$id    = Products::simple( '10.00' );
		$good  = $this->input( array( $id => '12.00' ) );
		$other = $this->input( array( $id => '13.00' ) );
		$cases = array(
			'no token'       => array_merge( $good, array( 'token' => '' ) ),
			'forged token'   => array_merge( $good, array( 'token' => str_repeat( 'a', 64 ) ) ),
			'other price'    => array_merge( $good, array( 'token' => $other['token'] ) ),
			'other batch id' => array_merge( $good, array( 'batch_id' => 'x' ) ),
		);
		foreach ( $cases as $name => $input ) {
			$out = Scheduler::confirm( $input, 1, $this->now() );
			$this->assertWPError( $out, $name );
			$this->assertSame( 'perfsp_not_previewed', $out->get_error_code(), $name );
		}
		$this->assertSame( 0, ChangeTable::count( array( 'pending' ) ) );
		$this->assertSame( 0, $this->action_count() );
	}

	public function test_a_second_confirm_while_the_lock_is_held_is_busy_then_saves_once() {
		$id            = Products::simple( '10.00' );
		$input         = $this->input( array( $id => '12.00' ) );
		$this->lock_db = $this->hold_schedule_lock();

		$start   = microtime( true );
		$busy    = $this->scheduler_without_lock_wait()::confirm( $input, 1, $this->now() );
		$elapsed = microtime( true ) - $start;

		$this->assertWPError( $busy );
		$this->assertSame( 'perfsp_busy', $busy->get_error_code() );
		$this->assertLessThan( 2, $elapsed, 'The busy answer must not wait for the lock.' );
		$this->assertSame( 0, ChangeTable::count( array( 'pending' ) ) );
		$this->assertSame( 0, $this->action_count() );

		$this->release_schedule_lock( $this->lock_db );
		$this->lock_db = null;
		$out           = Scheduler::confirm( $input, 1, $this->now() );

		$this->assertSame( 'saved', $out['status'] );
		$this->assertSame( 1, $out['saved'] );
		$this->assertSame( 1, ChangeTable::count( array( 'pending' ) ) );
		$this->assertSame( 1, $this->action_count() );
	}

	public function test_a_product_with_no_regular_price_is_confirmed_with_an_empty_old_price() {
		$id  = Products::no_price();
		$out = Scheduler::confirm( $this->input( array( $id => '12.00' ) ), 1, $this->now() );

		$this->assertSame( 'saved', $out['status'] );
		$this->assertSame( 1, $out['saved'] );
		$this->assertSame( array(), $out['not_saved'] );
		$row = ChangeTable::get( $out['change_ids'][0] );
		$this->assertSame( '', $row['old_price'] );
		$this->assertSame( '12.00', $row['new_price'] );
		$this->assertSame( 1, $this->action_count() );
	}

	public function test_changed_price_is_stale() {
		$id    = Products::simple( '10.00' );
		$input = $this->input( array( $id => '12.00' ) );
		$prod  = wc_get_product( $id );
		$prod->set_regular_price( '11.00' );
		$prod->save();

		$out = Scheduler::confirm( $input, 1, $this->now() );
		$this->assertSame( 'stale', $out['status'] );
		$this->assertTrue( $out['preview']['rows'][0]['changed'] );
		$this->assertSame( 0, ChangeTable::count( array( 'pending' ) ) );
		$this->assertSame( 0, $this->action_count() );
	}

	public function test_a_change_waiting_since_the_preview_is_stale() {
		$id    = Products::simple( '10.00' );
		$input = $this->input( array( $id => '12.00' ) );
		ChangeTable::insert(
			array(
				'product_id' => $id,
				'new_price'  => '15.00',
				'run_at_gmt' => '2027-02-01 00:00:00',
			)
		);
		$out = Scheduler::confirm( $input, 1, $this->now() );
		$this->assertSame( 'stale', $out['status'] );
		$this->assertTrue( $out['preview']['rows'][0]['changed'] );
		$this->assertStringStartsWith( 'Choose a time after the change already waiting', $out['preview']['rows'][0]['errors'][0] );
		$this->assertSame( 1, ChangeTable::count( array( 'pending' ) ) );
		$this->assertSame( 0, $this->action_count() );
	}

	public function test_sale_price_error_row_is_not_saved_others_are() {
		$ok     = Products::simple( '10.00' );
		$sale   = Products::simple( '10.00', '8.00' );
		$prices = array(
			$ok   => '12.00',
			$sale => '7.00',
		);
		$out    = Scheduler::confirm( $this->input( $prices ), 1, $this->now() );

		$this->assertSame( 'saved', $out['status'] );
		$this->assertSame( 1, $out['saved'] );
		$this->assertCount( 1, $out['not_saved'] );
		$this->assertSame( $sale, $out['not_saved'][0]['product_id'] );
		$this->assertContains( 'The sale price would be higher than this price', $out['not_saved'][0]['errors'] );
		$this->assertSame( 1, $this->action_count() );
	}

	public function test_refused_action_cancels_its_row_and_the_rest_are_saved() {
		$ids                   = Products::batch( 3 );
		$this->refused_product = $ids[1];
		add_filter( 'pre_as_schedule_single_action', array( $this, 'refuse_action_for_refused_product' ), 10, 4 );
		$out = Scheduler::confirm( $this->input( array_fill_keys( $ids, '500.00' ) ), 1, $this->now() );

		$this->assertSame( 2, $out['saved'] );
		$this->assertCount( 2, $out['change_ids'] );
		$this->assertSame( $ids[1], $out['not_saved'][0]['product_id'] );
		$this->assertContains( 'Could not be scheduled.', $out['not_saved'][0]['errors'] );
		$cancelled = ChangeTable::query( array( 'statuses' => array( ChangeTable::CANCELLED ) ) );
		$this->assertCount( 1, $cancelled );
		$this->assertSame( $ids[1], (int) $cancelled[0]['product_id'] );
		$this->assertSame( 'Could not be scheduled.', $cancelled[0]['reason'] );
		$this->assertFalse( as_has_scheduled_action( Scheduler::HOOK, array( $cancelled[0]['id'] ), Scheduler::GROUP ) );
		$this->assertSame( 2, ChangeTable::count( array( 'pending' ) ) );
		foreach ( $out['change_ids'] as $id ) {
			$this->assertTrue( as_has_scheduled_action( Scheduler::HOOK, array( $id ), Scheduler::GROUP ) );
		}
		$this->assertSame( 2, $this->action_count() );
	}

	/**
	 * Action Scheduler's pre-schedule filter: refuse the action of one product, as a failed insert would.
	 *
	 * @param mixed  $pre       Value from earlier filters.
	 * @param int    $timestamp Run time.
	 * @param string $hook      Action hook.
	 * @param array  $args      Action arguments: the row id.
	 * @return mixed 0 to refuse, otherwise $pre.
	 */
	public function refuse_action_for_refused_product( $pre, $timestamp, $hook, $args ) {
		$row = Scheduler::HOOK === $hook ? ChangeTable::get( (int) $args[0] ) : null;
		return $row && (int) $row['product_id'] === $this->refused_product ? 0 : $pre;
	}

	public function test_200_rows_and_no_scheduler() {
		$prices = array();
		foreach ( Products::batch( 200 ) as $id ) {
			$prices[ $id ] = '500.00';
		}
		$input = $this->input( $prices );
		$out   = Scheduler::confirm( $input, 1, $this->now() );
		$this->assertSame( 200, $out['saved'] );
		$this->assertSame( 200, $this->action_count() );
		$this->assertSame( 0, $this->http_calls );

		$this->drop_table();
		Installer::install();
		$none = $this->unavailable_scheduler()::confirm( $input, 1, $this->now() );
		$this->assertSame( 'perfsp_no_scheduler', $none->get_error_code() );
		$this->assertSame( 0, ChangeTable::count( array( 'pending' ) ) );
	}

	public function test_deactivate_and_activate() {
		$ids = Products::batch( 3 );
		$out = Scheduler::confirm( $this->input( array_fill_keys( $ids, '500.00' ) ), 1, $this->now() );
		$this->assertSame( 3, $out['saved'] );
		$overdue  = $out['change_ids'][0];
		$applying = $out['change_ids'][1];
		global $wpdb;
		$wpdb->update( Installer::table(), array( 'run_at_gmt' => '2020-01-01 00:00:00' ), array( 'id' => $overdue ) ); // phpcs:ignore WordPress.DB
		ChangeTable::transition( $applying, 'pending', 'applying' );

		Installer::deactivate();
		$this->assertSame( 0, $this->action_count() );
		$this->assertSame( 2, ChangeTable::count( array( 'pending' ) ) );

		$before = time();
		Installer::activate();
		Installer::activate();
		$this->assertSame( 2, $this->action_count() );
		$this->assertTrue( as_has_scheduled_action( Scheduler::HOOK, array( $overdue ), Scheduler::GROUP ) );
		$this->assertFalse( as_has_scheduled_action( Scheduler::HOOK, array( $applying ), Scheduler::GROUP ) );
		$next = as_next_scheduled_action( Scheduler::HOOK, array( $overdue ), Scheduler::GROUP );
		$this->assertGreaterThanOrEqual( $before, $next );
		$this->assertLessThanOrEqual( time(), $next );
	}

	/**
	 * Build the confirm input from a real preview.
	 *
	 * @param array<int, string> $prices New price by product id.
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

	/**
	 * A scheduler class whose Action Scheduler is reported missing.
	 */
	private function unavailable_scheduler(): Scheduler {
		return new class() extends Scheduler {
			/**
			 * Reports Action Scheduler as missing.
			 */
			protected static function scheduler_available(): bool {
				return false;
			}
		};
	}

	/**
	 * A scheduler whose lock wait is zero, so a held lock answers at once.
	 */
	private function scheduler_without_lock_wait(): Scheduler {
		return new class() extends Scheduler {
			/**
			 * No wait for the lock.
			 */
			protected static function lock_wait(): int {
				return 0;
			}
		};
	}

	/**
	 * Take the schedule lock from a second connection, as a concurrent confirm would.
	 */
	private function hold_schedule_lock(): \mysqli { // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- A second session is the only way to hold a lock another request holds.
		global $wpdb;
		$host_port = explode( ':', DB_HOST, 2 );
		$db        = new \mysqli( $host_port[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host_port[1] ) ? (int) $host_port[1] : 3306 ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli
		$name      = $db->real_escape_string( $wpdb->prefix . 'perfsp_schedule' );
		$result    = $db->query( "SELECT GET_LOCK('{$name}', 0)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A named lock, from a second connection.
		$this->assertSame( 1, (int) $result->fetch_row()[0], 'The test could not take the lock.' );
		return $db;
	}

	/**
	 * Release the schedule lock held by hold_schedule_lock()'s connection.
	 *
	 * @param \mysqli $db The connection that holds it.
	 */
	private function release_schedule_lock( \mysqli $db ): void {
		global $wpdb;
		$name = $db->real_escape_string( $wpdb->prefix . 'perfsp_schedule' );
		$db->query( "SELECT RELEASE_LOCK('{$name}')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A named lock, from a second connection.
	}

	private function action_count(): int {
		$args = array(
			'hook'     => Scheduler::HOOK,
			'per_page' => -1,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
		);
		return count( as_get_scheduled_actions( $args, 'ids' ) );
	}

	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-01-01 12:00:00', new DateTimeZone( 'UTC' ) );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
