<?php
/**
 * Tests for Change\Applier (SPEC §9, §12 schedule, hand-edit, apply-once, only-regular-price).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Change\Undoer;
use Performant\ScheduledPrices\Change\Validator;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\Applier.
 */
class ApplierTest extends WP_UnitTestCase {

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
		remove_all_actions( 'perfsp_price_applied' );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_applies_the_new_regular_price() {
		$id    = Products::simple( '10.00' );
		$row   = $this->add( $id, '10.00', '12.00' );
		$fired = 0;
		add_action(
			'perfsp_price_applied',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		$this->assertSame( 'applied', Applier::run( $row ) );

		$product = wc_get_product( $id );
		$this->assertSame( '12.00', $product->get_regular_price() );
		$this->assertSame( '12.00', $product->get_price() );
		$changed = ChangeTable::get( $row );
		$this->assertSame( 'applied', $changed['status'] );
		$this->assertSame( '10.00', $changed['applied_old_price'] );
		$this->assertSame( 1, $fired );
	}

	public function test_second_run_and_cancelled_rows_write_nothing() {
		$id    = Products::simple( '10.00' );
		$row   = $this->add( $id, '10.00', '12.00' );
		$fired = 0;
		add_action(
			'perfsp_price_applied',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		Applier::run( $row );
		$this->assertSame( 'not_claimed', Applier::run( $row ) );
		$this->assertSame( 1, $fired );

		$other  = Products::simple( '10.00' );
		$cancel = $this->add( $other, '10.00', '12.00' );
		ChangeTable::transition( $cancel, 'pending', 'cancelled' );
		$this->assertSame( 'not_claimed', Applier::run( $cancel ) );
		$this->assertSame( 1, $fired, 'A cancelled row fires nothing.' );
		$this->assertSame( '10.00', wc_get_product( $other )->get_regular_price() );
	}

	public function test_hand_edited_price_is_skipped() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		$p   = wc_get_product( $id );
		$p->set_regular_price( '11.00' );
		$p->save();

		$this->assertSame( 'skipped', Applier::run( $row ) );

		$this->assertSame( 'Price was edited after scheduling (now 11.00, expected 10.00)', ChangeTable::get( $row )['reason'] );
		$this->assertSame( '11.00', wc_get_product( $id )->get_regular_price() );
		$this->assertTrue( Validator::check_waiting( $id ) );
	}

	public function test_a_product_with_no_regular_price_gets_the_price_and_undo_clears_it() {
		$id  = Products::no_price();
		$row = $this->add( $id, '', '12.00' );

		$this->assertSame( 'applied', Applier::run( $row ) );
		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( '', ChangeTable::get( $row )['applied_old_price'] );

		$this->assertTrue( Undoer::undo( $row ) );
		$this->assertSame( '', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( ChangeTable::UNDONE, ChangeTable::get( $row )['status'] );
	}

	public function test_a_product_with_no_regular_price_edited_by_hand_is_skipped() {
		$id  = Products::no_price();
		$row = $this->add( $id, '', '12.00' );
		$p   = wc_get_product( $id );
		$p->set_regular_price( '9.00' );
		$p->save();

		$this->assertSame( 'skipped', Applier::run( $row ) );
		$this->assertSame( 'Price was edited after scheduling (now 9.00, expected none)', ChangeTable::get( $row )['reason'] );
		$this->assertSame( '9.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_missing_trashed_and_orphaned_products_are_skipped() {
		$trashed = Products::simple( '10.00' );
		wp_trash_post( $trashed );
		$ids = Products::variable();
		$var = $ids['variations']['S'];
		wp_trash_post( $ids['parent'] );
		$gone = Products::simple( '10.00' );
		wp_delete_post( $gone, true );

		foreach ( array( $trashed, $var, $gone ) as $pid ) {
			$row = $this->add( $pid, '10.00', '12.00' );
			$this->assertSame( 'skipped', Applier::run( $row ) );
			$this->assertSame( 'Product no longer exists', ChangeTable::get( $row )['reason'] );
		}
		$this->assertTrue( Validator::check_waiting( $gone ) );
	}

	public function test_changed_type_is_skipped() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		( new \WC_Product_Grouped( $id ) )->save();

		$this->assertSame( 'skipped', Applier::run( $row ) );
		$this->assertStringContainsString( "can't be scheduled", ChangeTable::get( $row )['reason'] );
		$this->assertTrue( Validator::check_waiting( $id ) );
	}

	public function test_sale_price_above_new_price_is_skipped() {
		$id  = Products::simple( '10.00', '8.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		// WooCommerce's own save won't keep a sale price above the regular price, so write the meta.
		update_post_meta( $id, '_sale_price', '13.00' );

		$this->assertSame( 'skipped', Applier::run( $row ) );
		$this->assertSame( 'The sale price would be higher than this price', ChangeTable::get( $row )['reason'] );
		$this->assertTrue( Validator::check_waiting( $id ) );
	}

	public function test_only_the_regular_price_changes() {
		$id     = Products::simple( '10.00', '8.00' );
		$row    = $this->add( $id, '10.00', '12.00' );
		$before = $this->meta( $id );

		Applier::run( $row );

		$product = wc_get_product( $id );
		$this->assertSame( '12.00', $product->get_regular_price() );
		$this->assertSame( '8.00', $product->get_sale_price() );
		$this->assertSame( '8.00', $product->get_price() );
		$after = $this->meta( $id );
		unset( $before['_regular_price'], $before['_price'], $after['_regular_price'], $after['_price'] );
		$this->assertSame( $before, $after );
	}

	public function test_variation_change_updates_the_parent_range() {
		$ids = Products::variable();
		$row = $this->add( $ids['variations']['S'], '20.00', '25.00' );

		$this->assertSame( 'applied', Applier::run( $row ) );
		\WC_Post_Data::deferred_product_sync( $ids['parent'] );

		$this->assertSame( '25.00', wc_get_product( $ids['parent'] )->get_variation_regular_price( 'max', true ) );
	}

	public function test_a_run_makes_no_http_request() {
		$id   = Products::simple( '10.00' );
		$row  = $this->add( $id, '10.00', '12.00' );
		$http = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);

		Applier::run( $row );
		remove_all_filters( 'pre_http_request' );

		$this->assertSame( 0, $http );
	}

	public function test_late_run_through_the_queue_runner_applies_once() {
		$id     = Products::simple( '10.00' );
		$row    = $this->add( $id, '10.00', '12.00' );
		$due    = time() - HOUR_IN_SECONDS;
		$run_at = gmdate( 'Y-m-d H:i:s', $due );
		$this->set_run_at( $row, $run_at );
		as_schedule_single_action( $due, 'perfsp_apply_change', array( $row ), 'perfsp' );
		$fired = 0;
		add_action(
			'perfsp_price_applied',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		\ActionScheduler_QueueRunner::instance()->run();

		$changed = ChangeTable::get( $row );
		$this->assertSame( 'applied', $changed['status'] );
		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
		$late = strtotime( $changed['applied_at_gmt'] . ' UTC' ) - strtotime( $run_at . ' UTC' );
		$this->assertEqualsWithDelta( HOUR_IN_SECONDS, $late, 120 );
		$this->assertSame( 1, $fired );

		\ActionScheduler_QueueRunner::instance()->run();
		$this->assertSame( 1, $fired );
		$this->assertSame( $changed, ChangeTable::get( $row ) );
	}

	public function test_prices_are_written_through_the_product_object() {
		$id    = Products::simple( '10.00' );
		$row   = $this->add( $id, '10.00', '12.00' );
		$src   = dirname( __DIR__, 3 ) . '/src/';
		$bad   = array();
		$check = static function ( $check_value ) use ( $src, &$bad ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Test only.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( in_array( $frame['function'], array( 'update_post_meta', 'add_post_meta', 'update_metadata', 'add_metadata' ), true ) && isset( $frame['file'] ) && 0 === strpos( $frame['file'], $src ) ) {
					$bad[] = $frame['file'] . ':' . ( $frame['line'] ?? 0 );
				}
			}
			return $check_value;
		};
		add_filter( 'update_post_metadata', $check );
		add_filter( 'add_post_metadata', $check );

		$queries = $this->our_queries( $row );

		$this->assert_counter_sees_the_change_write( $queries );
		$this->assertSame( array(), array_unique( $bad ), 'No meta write is made from our src/.' );
		global $wpdb;
		foreach ( $queries as $sql ) {
			$this->assertDoesNotMatchRegularExpression( '/' . preg_quote( $wpdb->posts, '/' ) . '|' . preg_quote( $wpdb->postmeta, '/' ) . '/', $sql );
		}
		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_one_apply_makes_six_queries_or_fewer_from_our_code() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );

		$queries = $this->our_queries( $row );

		$this->assert_counter_sees_the_change_write( $queries );
		$this->assertLessThanOrEqual( 6, count( $queries ), implode( "\n", $queries ) );
	}

	public function test_a_failed_save_skips_with_a_reason_cut_to_200_characters() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		add_action(
			'woocommerce_before_product_object_save',
			static function () {
				throw new \Exception( str_repeat( 'x', 300 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test exception.
			}
		);

		$this->assertSame( 'skipped', Applier::run( $row ) );
		remove_all_actions( 'woocommerce_before_product_object_save' );

		$reason = ChangeTable::get( $row )['reason'];
		$this->assertSame( 200, mb_strlen( $reason ) );
		$this->assertStringStartsWith( 'Could not save: ', $reason );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );
		$this->assertTrue( Validator::check_waiting( $id ) );
	}

	/**
	 * Run one change and return the SQL of the queries our own code made, WooCommerce's save excluded.
	 *
	 * @param int $row The change id.
	 * @return string[]
	 */
	private function our_queries( int $row ): array {
		global $wpdb;
		$saved_queries = $wpdb->queries;
		// WordPress records queries because the bootstrap sets SAVEQUERIES; see bootstrap.php.
		$wpdb->queries = array();

		Applier::run( $row );

		// Counted: queries whose backtrace has a frame in our src/. Dropped: any trace that also
		// mentions WooCommerce's save path (WC_, wc_get_product, the post cache, meta helpers).
		// That drop is safe for the posts/postmeta check because meta writes made from our src/
		// are caught by the backtrace spy in test_prices_are_written_through_the_product_object.
		$ours = array();
		foreach ( $wpdb->queries as $query ) {
			$trace = (string) $query[2];
			if ( preg_match( '/Performant\\\\ScheduledPrices\\\\(?!Tests)/', $trace ) && ! preg_match( '/WC_|WooCommerce|wc_get_product|clean_post_cache|wp_cache|get_post_meta|update_post_meta/', $trace ) ) {
				$ours[] = (string) $query[0];
			}
		}
		$wpdb->queries = $saved_queries;
		return $ours;
	}

	/**
	 * Positive control: the counter must see our change-row UPDATE, or a count of 0 proves nothing.
	 *
	 * @param string[] $queries SQL from our_queries().
	 */
	private function assert_counter_sees_the_change_write( array $queries ): void {
		$found = false;
		foreach ( $queries as $sql ) {
			if ( 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, Installer::table() ) ) {
				$found = true;
			}
		}
		$this->assertTrue( $found, "The query counter recorded no UPDATE on the change table:\n" . implode( "\n", $queries ) );
	}

	private function set_run_at( int $row, string $run_at ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
		$wpdb->update( Installer::table(), array( 'run_at_gmt' => $run_at ), array( 'id' => $row ) );
	}

	/**
	 * Post meta, sorted by key.
	 *
	 * @param int $id Product id.
	 * @return array<string, mixed>
	 */
	private function meta( int $id ): array {
		clean_post_cache( $id );
		$meta = array_map(
			static function ( $values ) {
				return $values[0];
			},
			get_post_meta( $id )
		);
		ksort( $meta );
		return $meta;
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
