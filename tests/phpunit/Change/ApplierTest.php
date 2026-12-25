<?php
/**
 * Tests for Change\Applier (SPEC §9, §12 schedule, hand-edit, apply-once, only-regular-price).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\Applier;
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
	}

	public function test_changed_type_is_skipped() {
		$id  = Products::simple( '10.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		( new \WC_Product_Grouped( $id ) )->save();

		$this->assertSame( 'skipped', Applier::run( $row ) );
		$this->assertStringContainsString( "can't be scheduled", ChangeTable::get( $row )['reason'] );
	}

	public function test_sale_price_above_new_price_is_skipped() {
		$id  = Products::simple( '10.00', '8.00' );
		$row = $this->add( $id, '10.00', '12.00' );
		// WooCommerce's own save won't keep a sale price above the regular price, so write the meta.
		update_post_meta( $id, '_sale_price', '13.00' );

		$this->assertSame( 'skipped', Applier::run( $row ) );
		$this->assertSame( 'The sale price would be higher than this price', ChangeTable::get( $row )['reason'] );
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
