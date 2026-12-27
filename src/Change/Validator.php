<?php
/**
 * Change validator: the price parser, schedulable products, the order of a chain of changes.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Time\StoreTime;
use WC_Product;
use WP_Error;

/**
 * Input checks at the edge (SPEC §9 component 2; F1). No hooks registered.
 */
final class Validator {

	public const TYPES = array( 'simple', 'external', 'variation' );

	/** The price column is VARCHAR(32) (SPEC §9). */
	private const MAX_PRICE_LENGTH = 32;

	/**
	 * Turn the owner's entry into a plain decimal string, never rounded.
	 *
	 * @param string $input What the owner typed, in the store's number format.
	 * @return string|WP_Error
	 */
	public static function parse_price( string $input ) {
		$clean = str_replace( array( ' ', "\xC2\xA0" ), '', trim( $input ) );
		if ( '' === $clean ) {
			return new WP_Error( 'perfsp_price_empty', __( 'Enter a new price.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$d = preg_quote( wc_get_price_decimal_separator(), '/' );
		$t = wc_get_price_thousand_separator();
		// Thousands separators count only in groups of three, so 12.50 is not 1250 in a comma store.
		$int = '\d+';
		if ( '' !== $t && wc_get_price_decimal_separator() !== $t ) {
			$t   = preg_quote( $t, '/' );
			$int = '(?:\d{1,3}(?:' . $t . '\d{3})+|\d+)';
		}
		if ( ! preg_match( '/^(-?)(' . $int . ')(?:' . $d . '(\d+))?$/', $clean, $match ) ) {
			return new WP_Error(
				'perfsp_price_nan',
				sprintf(
					/* translators: %s: an example price in the store's decimal format, such as 12,50. */
					__( 'Enter the price as a number, like %s.', 'performant-scheduled-prices-for-woocommerce' ),
					'12' . wc_get_price_decimal_separator() . '50'
				)
			);
		}
		if ( '-' === $match[1] ) {
			return new WP_Error( 'perfsp_price_negative', __( 'The price can\'t be negative.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$digits = preg_replace( '/\D/', '', $match[2] );
		$price  = wc_format_decimal( $digits . ( isset( $match[3] ) ? '.' . $match[3] : '' ) );
		if ( strlen( $price ) > self::MAX_PRICE_LENGTH ) {
			return new WP_Error( 'perfsp_price_long', __( 'That price is too long.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return $price;
	}

	/**
	 * Whether a product can be offered for scheduling.
	 *
	 * @param WC_Product $product The product.
	 */
	public static function is_offered( WC_Product $product ): bool {
		return ! is_wp_error( self::check_loaded( $product ) );
	}

	/**
	 * Load a product and check that it can be scheduled.
	 *
	 * @param int $product_id Product or variation id.
	 * @return WC_Product|WP_Error
	 */
	public static function check_product( int $product_id ) {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : false;
		if ( ! $product instanceof WC_Product ) {
			return self::missing();
		}
		return self::check_loaded( $product );
	}

	/**
	 * A later change must come after the last one waiting (F10).
	 *
	 * @param int                                   $product_id Product or variation id.
	 * @param ?string                               $run_at_gmt The batch's UTC time; null skips the order check.
	 * @param array<int, array<string, mixed>>|null $waiting    Rows from waiting_for_many(), if already loaded.
	 * @return true|WP_Error
	 */
	public static function check_waiting( int $product_id, ?string $run_at_gmt = null, ?array $waiting = null ) {
		$row = self::last_waiting( $product_id, $waiting );
		if ( $row && null !== $run_at_gmt && $run_at_gmt <= $row['run_at_gmt'] ) {
			return new WP_Error(
				'perfsp_chain_order',
				sprintf(
					/* translators: %s: date and time of the change already waiting, in store time. */
					__( 'Choose a time after the change already waiting (%s).', 'performant-scheduled-prices-for-woocommerce' ),
					StoreTime::when( $row['run_at_gmt'] )
				)
			);
		}
		return true;
	}

	/**
	 * The waiting or applying row due last for a product, if any.
	 *
	 * @param int                                   $product_id Product or variation id.
	 * @param array<int, array<string, mixed>>|null $waiting    Rows from waiting_for_many(), if already loaded.
	 * @return array<string, mixed>|null
	 */
	private static function last_waiting( int $product_id, ?array $waiting ): ?array {
		$row = null === $waiting ? ChangeTable::waiting_for( $product_id ) : ( $waiting[ $product_id ] ?? null );
		return $row && in_array( $row['status'], ChangeTable::WAITING, true ) ? $row : null;
	}

	/**
	 * Check a whole row and collect every error.
	 *
	 * @param int                                   $product_id Product or variation id.
	 * @param string                                $raw_price  The owner's entry.
	 * @param ?string                               $run_at_gmt The batch's UTC time; null skips the order check.
	 * @param array<int, array<string, mixed>>|null $waiting    Rows from waiting_for_many(), if already loaded.
	 * @return array{product: ?WC_Product, old_price: string, new_price: string, errors: string[]}
	 */
	public static function check_item( int $product_id, string $raw_price, ?string $run_at_gmt = null, ?array $waiting = null ): array {
		$errors  = array();
		$product = self::check_product( $product_id );
		if ( is_wp_error( $product ) ) {
			$errors[] = $product->get_error_message();
			$product  = null;
		}
		$price     = self::parse_price( $raw_price );
		$new_price = '';
		if ( is_wp_error( $price ) ) {
			$errors[] = $price->get_error_message();
		} else {
			$new_price = $price;
		}
		$wait = self::check_waiting( $product_id, $run_at_gmt, $waiting );
		if ( is_wp_error( $wait ) ) {
			$errors[] = $wait->get_error_message();
		}
		$last    = self::last_waiting( $product_id, $waiting );
		$current = $product ? (string) ( $last ? $last['new_price'] : $product->get_regular_price( 'edit' ) ) : '';
		if ( $product && '' !== $new_price ) {
			if ( '' !== $current && (float) wc_format_decimal( $current ) === (float) $new_price ) {
				$errors[] = __( 'The new price is the same as the current one.', 'performant-scheduled-prices-for-woocommerce' );
			}
		}
		return array(
			'product'   => $product,
			'old_price' => $current,
			'new_price' => $new_price,
			'errors'    => $errors,
		);
	}

	/**
	 * Type, trash and filter checks on a loaded product.
	 *
	 * @param WC_Product $product The product.
	 * @return WC_Product|WP_Error
	 */
	private static function check_loaded( WC_Product $product ) {
		if ( 'trash' === $product->get_status() ) {
			return self::missing();
		}
		if ( $product->is_type( 'variation' ) && in_array( self::parent_status( $product ), array( '', 'trash' ), true ) ) {
			return self::missing();
		}
		if ( $product->is_type( 'variable' ) ) {
			return new WP_Error( 'perfsp_product_variable', __( 'Choose one of this product\'s variations instead.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		if ( ! in_array( $product->get_type(), self::TYPES, true ) ) {
			return new WP_Error( 'perfsp_product_type', __( 'This product type can\'t be scheduled.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		if ( ! apply_filters( 'perfsp_can_schedule', true, $product ) ) {
			return new WP_Error( 'perfsp_product_blocked', __( 'This product can\'t be scheduled on this site.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return $product;
	}

	/**
	 * A variation's parent post status, or empty when it has no parent.
	 *
	 * @param WC_Product $variation The variation.
	 */
	private static function parent_status( WC_Product $variation ): string {
		$status = get_post_status( $variation->get_parent_id() );
		return false === $status ? '' : $status;
	}

	/**
	 * The error for a product that is gone or in the trash.
	 */
	private static function missing(): WP_Error {
		return new WP_Error( 'perfsp_product_missing', __( 'Product no longer exists', 'performant-scheduled-prices-for-woocommerce' ) );
	}
}
