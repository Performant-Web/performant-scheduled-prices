<?php
/**
 * Tests for the rule calculator.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\RuleCalculator;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\RuleCalculator (SPEC §9 component 18, F11, §15 item 11).
 */
class RuleCalculatorTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
	}

	public function tear_down() {
		delete_option( 'woocommerce_price_num_decimals' );
		delete_option( 'woocommerce_price_decimal_sep' );
		delete_option( 'woocommerce_price_thousand_sep' );
		parent::tear_down();
	}

	public function test_the_four_rules() {
		$this->assertSame( '11.00', RuleCalculator::apply( '10.00', 'raise_percent', '10' ) );
		$this->assertSame( '9.00', RuleCalculator::apply( '10.00', 'lower_percent', '10' ) );
		$this->assertSame( '12.50', RuleCalculator::apply( '10.00', 'raise_amount', '2.5' ) );
		$this->assertSame( '7.50', RuleCalculator::apply( '10.00', 'lower_amount', '2.5' ) );
	}

	public function test_a_result_of_zero_or_less_is_refused() {
		$this->assertWPError( RuleCalculator::apply( '10.00', 'lower_amount', '10' ) );
		$this->assertWPError( RuleCalculator::apply( '10.00', 'lower_amount', '12' ) );
		$this->assertWPError( RuleCalculator::apply( '10.00', 'lower_percent', '100' ) );
		$this->assertSame( 'The rule would make the price zero or less.', RuleCalculator::apply( '10.00', 'lower_amount', '10' )->get_error_message() );
	}

	public function test_rounding_follows_the_store_decimals() {
		$this->assertSame( '11.49', RuleCalculator::apply( '9.99', 'raise_percent', '15' ) );
		update_option( 'woocommerce_price_num_decimals', '0' );
		$this->assertSame( '11', RuleCalculator::apply( '9.99', 'raise_percent', '15' ) );
	}

	public function test_a_bad_value_is_refused_with_one_message() {
		foreach ( array( '', '-5', '0', 'abc' ) as $value ) {
			$result = RuleCalculator::apply( '10.00', 'raise_percent', $value );
			$this->assertWPError( $result, $value );
			$this->assertSame( 'Enter the rule as a number greater than zero.', $result->get_error_message(), $value );
		}
	}

	public function test_a_comma_store_reads_a_comma_value() {
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		$this->assertSame( '12.50', RuleCalculator::apply( '10.00', 'raise_amount', '2,5' ) );
	}

	public function test_no_base_price_is_refused() {
		$this->assertSame( 'This product has no regular price to calculate from.', RuleCalculator::apply( '', 'raise_percent', '10' )->get_error_message() );
	}

	public function test_an_unknown_type_is_refused() {
		$this->assertWPError( RuleCalculator::apply( '10.00', 'double', '10' ) );
	}
}
