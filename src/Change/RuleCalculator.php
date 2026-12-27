<?php
/**
 * Rule calculator: a percentage or amount rule turned into a fixed price.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use WP_Error;

/**
 * Pure arithmetic for SPEC §9 component 18 (F11). It reads store settings only and stores nothing.
 */
final class RuleCalculator {

	public const TYPES = array( 'raise_percent', 'lower_percent', 'raise_amount', 'lower_amount' );

	/**
	 * Apply a rule to a price.
	 *
	 * @param string $base  The price the change starts from, a plain decimal such as 10.00.
	 * @param string $type  One of self::TYPES.
	 * @param string $value What the owner typed, in the store's number format.
	 * @return string|WP_Error The new price as a plain decimal, rounded to the store's price decimals.
	 */
	public static function apply( string $base, string $type, string $value ) {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new WP_Error( 'perfsp_rule_type', __( 'Choose a rule type.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$number = Validator::parse_price( $value );
		if ( is_wp_error( $number ) || (float) $number <= 0 ) {
			return new WP_Error( 'perfsp_rule_value', self::value_message() );
		}
		if ( '' === $base ) {
			return new WP_Error( 'perfsp_rule_base', __( 'This product has no regular price to calculate from.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$sign   = str_starts_with( $type, 'raise' ) ? 1 : -1;
		$start  = (float) $base;
		$result = str_ends_with( $type, 'percent' ) ? $start * ( 1 + $sign * (float) $number / 100 ) : $start + $sign * (float) $number;
		$price  = wc_format_decimal( $result, wc_get_price_decimals() );
		if ( (float) $price <= 0 ) {
			return new WP_Error( 'perfsp_rule_zero', __( 'The rule would make the price zero or less.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return $price;
	}

	/**
	 * The one message for a bad rule value.
	 */
	public static function value_message(): string {
		return __( 'Enter the rule as a number greater than zero.', 'performant-scheduled-prices-for-woocommerce' );
	}
}
