<?php
/**
 * Tests for Change\Undoer (SPEC §9, §12 undo).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Change\Undoer;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\Undoer.
 */
class UndoerTest extends WP_UnitTestCase {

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
		remove_all_actions( 'woocommerce_before_product_object_save' );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_restores_the_old_price() {
		$id  = Products::simple( '10.00' );
		$row = $this->applied( $id, '10.00', '12.00' );
		$log = array();
		add_action(
			'perfsp_price_applied',
			static function ( $pid, $old, $restored ) use ( &$log ) {
				$log[] = array( $pid, $old, $restored );
			},
			10,
			3
		);

		$this->assertTrue( Undoer::undo( $row ) );

		$product = wc_get_product( $id );
		$this->assertSame( '10.00', $product->get_regular_price() );
		$this->assertSame( '10.00', $product->get_price() );
		$this->assertSame( 'undone', ChangeTable::get( $row )['status'] );
		$this->assertSame( array( array( $id, '12.00', '10.00' ) ), $log );
	}

	public function test_edited_price_is_refused() {
		$id  = Products::simple( '10.00' );
		$row = $this->applied( $id, '10.00', '12.00' );
		$p   = wc_get_product( $id );
		$p->set_regular_price( '12.50' );
		$p->save();

		$result = Undoer::undo( $row );

		$this->assertWPError( $result );
		$this->assertSame( 'perfsp_price_changed', $result->get_error_code() );
		$this->assertSame( 'The price changed since (now 12.50).', $result->get_error_message() );
		$this->assertSame( '12.50', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( 'applied', ChangeTable::get( $row )['status'] );
	}

	public function test_second_undo_and_other_statuses_are_refused() {
		$id  = Products::simple( '10.00' );
		$row = $this->applied( $id, '10.00', '12.00' );
		$this->assertTrue( Undoer::undo( $row ) );
		$again = Undoer::undo( $row );
		$this->assertSame( 'perfsp_cannot_undo', $again->get_error_code() );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );

		foreach ( array( 'skipped', 'cancelled', 'pending' ) as $status ) {
			$other = Products::simple( '10.00' );
			$new   = $this->add( $other, '10.00', '12.00' );
			if ( 'pending' !== $status ) {
				ChangeTable::transition( $new, 'pending', 'applying' );
				ChangeTable::transition( $new, 'applying', $status );
			}
			$result = Undoer::undo( $new );
			$this->assertSame( 'perfsp_cannot_undo', $result->get_error_code(), $status );
			$this->assertSame( '10.00', wc_get_product( $other )->get_regular_price() );
		}
		$this->assertSame( 'perfsp_not_found', Undoer::undo( 999999 )->get_error_code() );
	}

	public function test_sale_price_at_or_above_old_price_is_refused() {
		$id  = Products::simple( '10.00', '9.00' );
		$row = $this->applied( $id, '10.00', '12.00' );
		update_post_meta( $id, '_sale_price', '10.00' );

		$result = Undoer::undo( $row );

		$this->assertSame( 'perfsp_cannot_undo', $result->get_error_code() );
		$this->assertSame( 'The sale price would be higher than this price', $result->get_error_message() );
		$product = wc_get_product( $id );
		$this->assertSame( '10.00', $product->get_sale_price() );
		$this->assertSame( '12.00', $product->get_regular_price() );
		$this->assertSame( 'applied', ChangeTable::get( $row )['status'] );
	}

	public function test_trashed_product_is_refused() {
		$id  = Products::simple( '10.00' );
		$row = $this->applied( $id, '10.00', '12.00' );
		wp_trash_post( $id );

		$result = Undoer::undo( $row );

		$this->assertSame( 'perfsp_cannot_undo', $result->get_error_code() );
		$this->assertSame( 'applied', ChangeTable::get( $row )['status'] );
	}

	public function test_variation_with_trashed_parent_is_refused() {
		$made      = Products::variable( array( 'S' => '10.00' ) );
		$variation = $made['variations']['S'];
		$row       = $this->applied( $variation, '10.00', '12.00' );
		wp_trash_post( $made['parent'] );
		// WooCommerce trashes variations with their parent; put the variation back to publish so only the parent is trashed.
		$own = wc_get_product( $variation );
		$own->set_status( 'publish' );
		$own->save();
		$this->assertSame( 'publish', wc_get_product( $variation )->get_status( 'edit' ) );

		$result = Undoer::undo( $row );

		$this->assertWPError( $result );
		$this->assertSame( 'perfsp_cannot_undo', $result->get_error_code() );
		$this->assertSame( 'Product no longer exists', $result->get_error_message() );
		$this->assertSame( '12.00', wc_get_product( $variation )->get_regular_price() );
		$this->assertSame( 'applied', ChangeTable::get( $row )['status'] );
	}

	public function test_failed_save_puts_the_row_back() {
		$id  = Products::simple( '10.00' );
		$row = $this->applied( $id, '10.00', '12.00' );
		add_action(
			'woocommerce_before_product_object_save',
			static function () {
				throw new \Exception( 'Disk full' );
			}
		);

		$result = Undoer::undo( $row );
		remove_all_actions( 'woocommerce_before_product_object_save' );

		$this->assertSame( 'perfsp_save_failed', $result->get_error_code() );
		$this->assertSame( 'Could not save: Disk full', $result->get_error_message() );
		$this->assertSame( 'applied', ChangeTable::get( $row )['status'] );
		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_prices_are_written_through_the_product_object() {
		$id    = Products::simple( '10.00' );
		$row   = $this->applied( $id, '10.00', '12.00' );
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

		$this->assertTrue( Undoer::undo( $row ) );

		$this->assertSame( array(), array_unique( $bad ), 'No meta write is made from our src/.' );
		$this->assertSame( '10.00', wc_get_product( $id )->get_regular_price() );
	}

	private function applied( int $product_id, string $old, string $new_price ): int {
		$row = $this->add( $product_id, $old, $new_price );
		$this->assertSame( 'applied', Applier::run( $row ) );
		return $row;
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
