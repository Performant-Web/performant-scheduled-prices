<?php
/**
 * Clears WooCommerce's product transients after a write and tells the site (SPEC §9 Caches).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Cache;

use WC_Product;

/**
 * Called by Change\Applier and Change\Undoer after the product's save() has returned. No hooks of its own.
 *
 * We clear only WooCommerce's transients for the product and its parent. Page caches, CDNs and host caches
 * are the site's to purge, from the perfsp_price_applied action this class fires.
 */
final class Refresher {

	/**
	 * Clear the product's transients and, for a variation, its parent's. Then fire perfsp_price_applied.
	 *
	 * @param WC_Product $product The product, after its save() returned.
	 * @param string     $old_price The regular price replaced, as WooCommerce stores it.
	 * @param string     $new_price The regular price written, as WooCommerce stores it.
	 */
	public static function refresh( WC_Product $product, string $old_price, string $new_price ): void {
		$product_id = (int) $product->get_id();
		wc_delete_product_transients( $product_id );

		// A variation's parent carries its price range and its variation prices in transients too.
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id > 0 ) {
			wc_delete_product_transients( $parent_id );
		}

		/**
		 * Fires after a scheduled regular price is written, so a site can purge its own caches.
		 *
		 * @param int    $product_id The product id.
		 * @param string $old_price The regular price replaced.
		 * @param string $new_price The regular price written.
		 */
		do_action( 'perfsp_price_applied', $product_id, $old_price, $new_price );
	}
}
