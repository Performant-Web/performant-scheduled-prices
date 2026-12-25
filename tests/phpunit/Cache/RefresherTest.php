<?php
/**
 * Tests for the cache refresh after a write (SPEC §9 Caches, F3 criterion 5).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Cache;

use Performant\ScheduledPrices\Cache\Refresher;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * Covers Cache\Refresher.
 */
class RefresherTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
	}

	public function tear_down() {
		remove_all_actions( 'perfsp_price_applied' );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	public function test_refreshing_a_variation_clears_its_parent_transients() {
		$ids    = Products::variable();
		$parent = $ids['parent'];
		set_transient( 'wc_product_children_' . $parent, array( 'stale' ), HOUR_IN_SECONDS );
		set_transient( 'wc_var_prices_' . $parent, array( 'stale' ), HOUR_IN_SECONDS );

		Refresher::refresh( new WC_Product_Variation( $ids['variations']['S'] ), '20.00', '23.00' );

		$this->assertFalse( get_transient( 'wc_product_children_' . $parent ) );
		$this->assertFalse( get_transient( 'wc_var_prices_' . $parent ) );
	}

	public function test_refreshing_a_simple_product_clears_its_own_transients() {
		$id = Products::simple( '10.00' );
		set_transient( 'wc_product_children_' . $id, array( 'stale' ), HOUR_IN_SECONDS );

		Refresher::refresh( wc_get_product( $id ), '10.00', '12.00' );

		$this->assertFalse( get_transient( 'wc_product_children_' . $id ) );
	}

	public function test_fires_perfsp_price_applied_once_with_typed_arguments() {
		$id    = Products::simple( '10.00' );
		$calls = array();
		add_action(
			'perfsp_price_applied',
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
			},
			10,
			3
		);

		Refresher::refresh( wc_get_product( $id ), '10.00', '12.00' );

		$this->assertCount( 1, $calls );
		$this->assertSame( array( $id, '10.00', '12.00' ), $calls[0] );
		$this->assertIsInt( $calls[0][0] );
		$this->assertIsString( $calls[0][1] );
		$this->assertIsString( $calls[0][2] );
	}

	public function test_makes_no_outside_request() {
		$id       = Products::simple( '10.00' );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'perfsp_test', 'No request expected.' );
			}
		);

		Refresher::refresh( wc_get_product( $id ), '10.00', '12.00' );

		$this->assertSame( 0, $requests );
	}

	public function test_does_not_flush_the_object_cache() {
		$id = Products::simple( '10.00' );
		wp_cache_set( 'probe', 1, 'perfsp_test' );

		Refresher::refresh( wc_get_product( $id ), '10.00', '12.00' );

		$this->assertSame( 1, wp_cache_get( 'probe', 'perfsp_test' ) );
	}
}
