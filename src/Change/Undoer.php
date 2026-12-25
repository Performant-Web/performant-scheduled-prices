<?php
/**
 * Restores the old price of an applied change, only while the applied price still stands (SPEC §9, F6).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use Exception;
use Performant\ScheduledPrices\Cache\Refresher;
use Performant\ScheduledPrices\Store\ChangeTable;
use WC_Product;
use WP_Error;

/**
 * The service behind "Undo". No hooks; the route and the button check the capability and nonce.
 * Nothing is written to the product until the row is claimed (Must never 1, 4, 5 and 8).
 */
final class Undoer {

	/**
	 * Undo an applied change.
	 *
	 * @param int $change_id The row id.
	 * @return true|WP_Error True when the old price is back; otherwise why it could not be.
	 */
	public static function undo( int $change_id ) {
		$row = ChangeTable::get( $change_id );
		if ( ! $row ) {
			return new WP_Error(
				'perfsp_not_found',
				__( 'That change no longer exists.', 'performant-scheduled-prices-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}
		if ( ChangeTable::APPLIED !== $row['status'] ) {
			return self::cannot( __( 'Only an applied change can be undone.', 'performant-scheduled-prices-for-woocommerce' ) );
		}

		clean_post_cache( (int) $row['product_id'] );
		$product = wc_get_product( (int) $row['product_id'] );
		if ( ! $product instanceof WC_Product || Applier::is_trashed( $product ) ) {
			return self::cannot( __( 'Product no longer exists', 'performant-scheduled-prices-for-woocommerce' ) );
		}

		$problem = self::standing_problem( $product, $row );
		if ( $problem ) {
			return $problem;
		}

		if ( ! ChangeTable::transition( $change_id, ChangeTable::APPLIED, ChangeTable::UNDONE ) ) {
			return self::cannot( __( 'Only an applied change can be undone.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return self::restore( $change_id, $product, $row );
	}

	/**
	 * Whether the applied price has changed, or the old one would sit under the sale price.
	 *
	 * @param WC_Product           $product The product, fresh from the database.
	 * @param array<string, mixed> $row     The change row.
	 */
	private static function standing_problem( WC_Product $product, array $row ): ?WP_Error {
		$current = (string) $product->get_regular_price( 'edit' );
		if ( $current !== (string) $row['new_price'] ) {
			return new WP_Error(
				'perfsp_price_changed',
				sprintf(
					/* translators: %s: the current regular price, or "none". */
					__( 'The price changed since (now %s).', 'performant-scheduled-prices-for-woocommerce' ),
					'' === $current ? __( 'none', 'performant-scheduled-prices-for-woocommerce' ) : $current
				),
				array( 'status' => 409 )
			);
		}
		$sale = (string) $product->get_sale_price( 'edit' );
		if ( '' !== $sale && (float) $sale >= (float) $row['applied_old_price'] ) {
			return self::cannot( __( 'The sale price would be higher than this price', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return null;
	}

	/**
	 * Write the old price through the product object; put the row back if the save fails.
	 *
	 * @param int                  $change_id The row id.
	 * @param WC_Product           $product   The product.
	 * @param array<string, mixed> $row       The change row.
	 * @return true|WP_Error
	 */
	private static function restore( int $change_id, WC_Product $product, array $row ) {
		$old = (string) $row['applied_old_price'];
		try {
			$product->set_regular_price( $old );
			$product->save();
		} catch ( Exception $e ) {
			ChangeTable::transition( $change_id, ChangeTable::UNDONE, ChangeTable::APPLIED );
			return new WP_Error(
				'perfsp_save_failed',
				sprintf(
					/* translators: %s: the error message. */
					__( 'Could not save: %s', 'performant-scheduled-prices-for-woocommerce' ),
					$e->getMessage()
				),
				array( 'status' => 500 )
			);
		}
		Refresher::refresh( $product, (string) $row['new_price'], $old );
		return true;
	}

	/**
	 * A 409 perfsp_cannot_undo error.
	 *
	 * @param string $message The reason.
	 */
	private static function cannot( string $message ): WP_Error {
		return new WP_Error( 'perfsp_cannot_undo', $message, array( 'status' => 409 ) );
	}
}
