<?php
/**
 * What a cart and a placed order show across an apply (SPEC §11, §15 8).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers what WooCommerce shows a cart and an order after Change\Applier writes a new regular price.
 */
class CartAcrossApplyTest extends WP_UnitTestCase {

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
		WC()->cart->empty_cart();
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_a_placed_order_keeps_its_price_after_an_apply(): void {
		$id    = Products::simple( '10.00' );
		$order = wc_create_order();
		$order->add_product( wc_get_product( $id ), 1 );
		$order->calculate_totals();
		$order->save();
		$order_id = $order->get_id();
		$this->assertSame( '10.00', $this->line_total( $order_id ) );

		$this->assertSame( Applier::APPLIED, Applier::run( $this->add( $id, '10.00', '12.00' ) ) );

		$this->assertSame( '12.00', wc_get_product( $id )->get_regular_price() );
		$this->assertSame( '10.00', $this->line_total( $order_id ), 'An order placed before the apply keeps its line total.' );
	}

	public function test_a_cart_shows_what_it_shows_after_an_apply(): void {
		$id = Products::simple( '10.00' );
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $id, 1 );
		WC()->cart->calculate_totals();
		$this->assertSame( '10.00', $this->cart_price( $id ) );

		$this->assertSame( Applier::APPLIED, Applier::run( $this->add( $id, '10.00', '12.00' ) ) );

		// Reload the cart from its session, as a new request would.
		WC()->cart->get_cart_from_session();
		WC()->cart->calculate_totals();
		$observed = $this->cart_price( $id );

		// Recorded in SPEC §11: WooCommerce's cart shows the new price after a reload, it does not keep the old one.
		$this->assertSame( '12.00', $observed );
	}

	/**
	 * The line total of the first item of an order.
	 *
	 * @param int $order_id The order id.
	 */
	private function line_total( int $order_id ): string {
		$order = wc_get_order( $order_id );
		foreach ( $order->get_items() as $item ) {
			return (string) wc_format_decimal( (string) $item->get_total(), 2 );
		}
		return '';
	}

	/**
	 * The unit price the cart line for a product shows.
	 *
	 * @param int $id Product id.
	 */
	private function cart_price( int $id ): string {
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( (int) $item['product_id'] === $id ) {
				return (string) wc_format_decimal( (string) $item['data']->get_price(), 2 );
			}
		}
		return '';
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
