<?php
/**
 * Tests for the lab's product factory and dev-site fixture (SPEC §12).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Lab\Products and tests/fixtures/products/products.php.
 */
class LabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
	}

	public function test_simple_and_on_sale(): void {
		$product = wc_get_product( Products::simple() );
		$this->assertSame( 'simple', $product->get_type() );
		$this->assertSame( 'Lab simple', $product->get_name() );
		$this->assertSame( 'publish', $product->get_status() );
		$this->assertStringStartsWith( 'LAB-', $product->get_sku() );
		$this->assertSame( '10.00', $product->get_regular_price( 'edit' ) );
		$this->assertSame( '', $product->get_sale_price( 'edit' ) );

		$sale = wc_get_product( Products::simple( '10.00', '8.00' ) );
		$this->assertSame( '8.00', $sale->get_sale_price( 'edit' ) );
	}

	public function test_external(): void {
		$product = wc_get_product( Products::external() );
		$this->assertSame( 'external', $product->get_type() );
		$this->assertSame( 'Lab external', $product->get_name() );
		$this->assertStringStartsWith( 'LAB-', $product->get_sku() );
		$this->assertSame( '25.00', $product->get_regular_price( 'edit' ) );
	}

	public function test_variable(): void {
		$made   = Products::variable();
		$parent = wc_get_product( $made['parent'] );
		$this->assertSame( 'variable', $parent->get_type() );
		$this->assertSame( 'Lab variable', $parent->get_name() );
		$this->assertStringStartsWith( 'LAB-', $parent->get_sku() );
		$this->assertSame( array( 'S', 'M', 'L' ), array_keys( $made['variations'] ) );
		$expected = array(
			'S' => '20.00',
			'M' => '21.00',
			'L' => '22.00',
		);
		foreach ( $made['variations'] as $size => $id ) {
			$variation = wc_get_product( $id );
			$this->assertSame( $made['parent'], $variation->get_parent_id() );
			$this->assertSame( $expected[ $size ], $variation->get_regular_price( 'edit' ) );
		}
	}

	public function test_grouped_and_no_price(): void {
		$children = array( Products::simple(), Products::external() );
		$grouped  = wc_get_product( Products::grouped( $children ) );
		$this->assertSame( 'grouped', $grouped->get_type() );
		$this->assertSame( 'Lab grouped', $grouped->get_name() );
		$this->assertSame( $children, $grouped->get_children() );

		$none = wc_get_product( Products::no_price() );
		$this->assertSame( 'Lab no price', $none->get_name() );
		$this->assertSame( '', $none->get_regular_price( 'edit' ) );
	}

	public function test_batch(): void {
		$ids = Products::batch();
		$this->assertCount( 14, $ids );
		$this->assertSame( '5.00', wc_get_product( $ids[0] )->get_regular_price( 'edit' ) );
		$this->assertSame( '18.00', wc_get_product( $ids[13] )->get_regular_price( 'edit' ) );
		$this->assertSame( 'Lab batch 14', wc_get_product( $ids[13] )->get_name() );
	}

	public function test_fixture_small_then_remove(): void {
		$first = $this->run_fixture( 'small' );
		foreach ( array( 'simple', 'on_sale', 'external', 'variable', 'variations', 'grouped', 'no_price', 'batch' ) as $key ) {
			$this->assertArrayHasKey( $key, $first );
		}
		$this->assertCount( 14, $first['batch'] );
		$this->assertCount( 3, $first['variations'] );
		$this->assertSame( '8.00', wc_get_product( $first['on_sale'] )->get_sale_price( 'edit' ) );
		$this->assertCount( 23, $this->lab_ids() );
		$this->assert_no_perfsp_data();

		$second = $this->run_fixture( 'small' );
		$this->assertNotSame( $first['simple'], $second['simple'] );
		$this->assertCount( 23, $this->lab_ids() );

		$this->run_fixture( 'remove' );
		$this->assertSame( array(), $this->lab_ids() );
		$this->assert_no_perfsp_data();
	}

	/**
	 * Run the fixture as `wp eval-file` does, and decode what it prints.
	 *
	 * @param string $action small or remove.
	 * @return array<string,mixed>
	 */
	private function run_fixture( string $action ): array {
		$args = array( $action ); // phpcs:ignore VariableAnalysis -- read by the included file.
		ob_start();
		include dirname( __DIR__ ) . '/fixtures/products/products.php';
		$out = (string) ob_get_clean();
		return '' === $out ? array() : (array) json_decode( $out, true );
	}

	/**
	 * Ids of products and variations with a LAB- SKU.
	 *
	 * @return int[]
	 */
	private function lab_ids(): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'LAB-%'" ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	private function assert_no_perfsp_data(): void {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( 'perfsp' ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like ) ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $like, '%transient%' ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}
}
