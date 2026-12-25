<?php
/**
 * Test-only: the lab's WooCommerce products on the dev site (SPEC §12). Run with
 * `wp eval-file tests/fixtures/products/products.php <small|remove>`.
 *
 * `small` removes any earlier set, creates the products below and prints their ids as JSON.
 * `remove` force-deletes every product whose SKU starts with LAB-. It uses no plugin code or data.
 *
 * @package Performant\ScheduledPrices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride -- a test-only script run by wp eval-file.

/** The products: name => regular price (sale price where given). Specs read the same names and prices. */
$lab_products = array(
	'simple'   => array( 'Lab simple', '10.00', '' ),
	'on_sale'  => array( 'Lab on sale', '10.00', '8.00' ),
	'external' => array( 'Lab external', '25.00', '' ),
);
$lab_sizes    = array(
	'S' => '20.00',
	'M' => '21.00',
	'L' => '22.00',
);
$lab_batch    = 14;

$lab_args   = isset( $args ) ? (array) $args : array();
$lab_action = $lab_args[0] ?? '';

$lab_remove = static function () {
	$found = wc_get_products(
		array(
			'sku'    => 'LAB-',
			'limit'  => -1,
			'type'   => array_keys( wc_get_product_types() ),
			'status' => 'any',
			'return' => 'objects',
		)
	);
	foreach ( $found as $product ) {
		if ( 0 === strpos( (string) $product->get_sku(), 'LAB-' ) ) {
			$product->delete( true );
		}
	}
};

$lab_save = static function ( WC_Product $product, string $sku ): int {
	$product->set_sku( $sku );
	$product->set_status( 'publish' );
	return $product->save();
};

if ( 'remove' === $lab_action ) {
	$lab_remove();
	return;
}

if ( 'small' !== $lab_action ) {
	WP_CLI::error( 'Usage: wp eval-file products.php <small|remove>' );
	return;
}

$lab_remove();
$lab_ids = array();

foreach ( array( 'simple', 'on_sale' ) as $lab_key ) {
	$product = new WC_Product_Simple();
	$product->set_name( $lab_products[ $lab_key ][0] );
	$product->set_regular_price( $lab_products[ $lab_key ][1] );
	$product->set_sale_price( $lab_products[ $lab_key ][2] );
	$lab_ids[ $lab_key ] = $lab_save( $product, 'LAB-' . strtoupper( $lab_key ) );
}

$product = new WC_Product_External();
$product->set_name( $lab_products['external'][0] );
$product->set_product_url( home_url( '/' ) );
$product->set_regular_price( $lab_products['external'][1] );
$lab_ids['external'] = $lab_save( $product, 'LAB-EXTERNAL' );

$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Size' );
$attribute->set_options( array_keys( $lab_sizes ) );
$attribute->set_visible( true );
$attribute->set_variation( true );
$product = new WC_Product_Variable();
$product->set_name( 'Lab variable' );
$product->set_attributes( array( $attribute ) );
$lab_ids['variable']   = $lab_save( $product, 'LAB-VARIABLE' );
$lab_ids['variations'] = array();
foreach ( $lab_sizes as $lab_size => $lab_price ) {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $lab_ids['variable'] );
	$variation->set_attributes( array( 'size' => $lab_size ) );
	$variation->set_regular_price( $lab_price );
	$variation->set_status( 'publish' );
	$variation->set_sku( 'LAB-VARIABLE-' . $lab_size );
	$lab_ids['variations'][ $lab_size ] = $variation->save();
}
WC_Product_Variable::sync( $lab_ids['variable'] );

$product = new WC_Product_Grouped();
$product->set_name( 'Lab grouped' );
$product->set_children( array( $lab_ids['simple'], $lab_ids['external'] ) );
$lab_ids['grouped'] = $lab_save( $product, 'LAB-GROUPED' );

$product = new WC_Product_Simple();
$product->set_name( 'Lab no price' );
$lab_ids['no_price'] = $lab_save( $product, 'LAB-NOPRICE' );

$lab_ids['batch'] = array();
for ( $lab_i = 1; $lab_i <= $lab_batch; $lab_i++ ) {
	$product = new WC_Product_Simple();
	$product->set_name( sprintf( 'Lab batch %02d', $lab_i ) );
	$product->set_regular_price( number_format( 4 + $lab_i, 2, '.', '' ) );
	$lab_ids['batch'][] = $lab_save( $product, sprintf( 'LAB-BATCH-%02d', $lab_i ) );
}

echo wp_json_encode( $lab_ids );
