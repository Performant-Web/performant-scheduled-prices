<?php
/**
 * Test-only WooCommerce product factory for PHPUnit (SPEC §12).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Lab;

use PHPUnit\Framework\TestCase;
use WC_Product;
use WC_Product_External;
use WC_Product_Grouped;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;

/**
 * Real WooCommerce products, saved through WooCommerce's own classes. Every SKU starts with LAB-.
 */
class Products {

	/**
	 * Skip the test when the site has no WooCommerce.
	 *
	 * @param TestCase $test The running test.
	 */
	public static function skip_without_woocommerce( TestCase $test ): void {
		if ( ! class_exists( 'WC_Product' ) ) {
			$test->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	/**
	 * A simple product, optionally on sale.
	 *
	 * @param string $regular Regular price.
	 * @param string $sale    Sale price, or empty.
	 */
	public static function simple( string $regular = '10.00', string $sale = '' ): int {
		$product = new WC_Product_Simple();
		$product->set_name( 'Lab simple' );
		$product->set_regular_price( $regular );
		$product->set_sale_price( $sale );
		return self::save( $product, 'LAB-SIMPLE-' . wp_generate_password( 6, false ) );
	}

	/**
	 * An external product.
	 *
	 * @param string $regular Regular price.
	 */
	public static function external( string $regular = '25.00' ): int {
		$product = new WC_Product_External();
		$product->set_name( 'Lab external' );
		$product->set_product_url( home_url( '/' ) );
		$product->set_regular_price( $regular );
		return self::save( $product, 'LAB-EXTERNAL-' . wp_generate_password( 6, false ) );
	}

	/**
	 * A variable product with one variation per entry.
	 *
	 * @param array<string,string> $prices Regular price by size.
	 * @return array{parent:int,variations:array<string,int>}
	 */
	public static function variable( array $prices = array(
		'S' => '20.00',
		'M' => '21.00',
		'L' => '22.00',
	) ): array {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array_map( 'strval', array_keys( $prices ) ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'Lab variable' );
		$parent->set_attributes( array( $attribute ) );
		$parent_id = self::save( $parent, 'LAB-VARIABLE-' . wp_generate_password( 6, false ) );

		$variations = array();
		foreach ( $prices as $size => $price ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'size' => (string) $size ) );
			$variation->set_regular_price( $price );
			$variation->set_status( 'publish' );
			$variation->set_sku( 'LAB-VARIABLE-' . $size . '-' . wp_generate_password( 6, false ) );
			$variations[ $size ] = $variation->save();
		}
		WC_Product_Variable::sync( $parent_id );

		return array(
			'parent'     => $parent_id,
			'variations' => $variations,
		);
	}

	/**
	 * A grouped product.
	 *
	 * @param int[] $children Child product ids.
	 */
	public static function grouped( array $children ): int {
		$product = new WC_Product_Grouped();
		$product->set_name( 'Lab grouped' );
		$product->set_children( $children );
		return self::save( $product, 'LAB-GROUPED-' . wp_generate_password( 6, false ) );
	}

	/**
	 * A simple product with no regular price.
	 */
	public static function no_price(): int {
		$product = new WC_Product_Simple();
		$product->set_name( 'Lab no price' );
		return self::save( $product, 'LAB-NOPRICE-' . wp_generate_password( 6, false ) );
	}

	/**
	 * Simple products at 5.00, 6.00, … one apart.
	 *
	 * @param int $count How many.
	 * @return int[]
	 */
	public static function batch( int $count = 14 ): array {
		$ids = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$product = new WC_Product_Simple();
			$product->set_name( sprintf( 'Lab batch %02d', $i ) );
			$product->set_regular_price( number_format( 4 + $i, 2, '.', '' ) );
			$ids[] = self::save( $product, sprintf( 'LAB-BATCH-%02d-%s', $i, wp_generate_password( 6, false ) ) );
		}
		return $ids;
	}

	/**
	 * Publish and save a product with a SKU.
	 *
	 * @param WC_Product $product The product.
	 * @param string     $sku     Its SKU.
	 */
	private static function save( WC_Product $product, string $sku ): int {
		$product->set_sku( $sku );
		$product->set_status( 'publish' );
		return $product->save();
	}
}
