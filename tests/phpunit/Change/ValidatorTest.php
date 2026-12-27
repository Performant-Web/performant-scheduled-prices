<?php
/**
 * Tests for the change validator.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\Validator;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\Validator (SPEC §9, F1).
 */
class ValidatorTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		$this->separators( '.', ',' );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		remove_all_filters( 'perfsp_can_schedule' );
		remove_all_filters( 'wc_get_price_decimal_separator' );
		remove_all_filters( 'wc_get_price_thousand_separator' );
		parent::tear_down();
	}

	public function test_parse_price_with_dot_decimal() {
		$this->assertSame( '12.00', Validator::parse_price( '12.00' ) );
		$this->assertSame( '12.5', Validator::parse_price( '12.5' ) );
		$this->assertSame( '1234.50', Validator::parse_price( ' 1,234.50 ' ) );
		$this->assertSame( '0', Validator::parse_price( '0' ) );
	}

	public function test_parse_price_errors() {
		$this->assertSame( 'perfsp_price_empty', Validator::parse_price( '' )->get_error_code() );
		$this->assertSame( 'perfsp_price_negative', Validator::parse_price( '-1' )->get_error_code() );
		foreach ( array( 'abc', '12.5.0', '1e3' ) as $input ) {
			$this->assertSame( 'perfsp_price_nan', Validator::parse_price( $input )->get_error_code(), $input );
		}
		$this->assertSame( 'perfsp_price_long', Validator::parse_price( str_repeat( '1', 33 ) )->get_error_code() );
	}

	public function test_parse_price_with_comma_decimal() {
		$this->separators( ',', '.' );
		$this->assertSame( '12.50', Validator::parse_price( '12,50' ) );
		$this->assertSame( '1234.5', Validator::parse_price( '1.234,5' ) );
		$error = Validator::parse_price( '12.50' );
		$this->assertSame( 'perfsp_price_nan', $error->get_error_code() );
		$this->assertStringContainsString( '12,50', $error->get_error_message() );
	}

	public function test_is_offered() {
		$simple   = wc_get_product( Products::simple() );
		$external = wc_get_product( Products::external() );
		$variable = Products::variable();
		$grouped  = wc_get_product( Products::grouped( array( $simple->get_id() ) ) );

		$this->assertTrue( Validator::is_offered( $simple ) );
		$this->assertTrue( Validator::is_offered( $external ) );
		$this->assertTrue( Validator::is_offered( wc_get_product( $variable['variations']['S'] ) ) );
		$this->assertFalse( Validator::is_offered( wc_get_product( $variable['parent'] ) ) );
		$this->assertFalse( Validator::is_offered( $grouped ) );

		$trashed = wc_get_product( Products::simple() );
		wp_trash_post( $trashed->get_id() );
		$this->assertFalse( Validator::is_offered( wc_get_product( $trashed->get_id() ) ) );

		wp_trash_post( $variable['parent'] );
		$this->assertFalse( Validator::is_offered( wc_get_product( $variable['variations']['M'] ) ) );

		add_filter( 'perfsp_can_schedule', '__return_false' );
		$this->assertFalse( Validator::is_offered( $simple ) );
	}

	public function test_waiting_rule() {
		$pending = Products::simple();
		$skipped = Products::simple();
		ChangeTable::insert(
			array(
				'product_id' => $pending,
				'new_price'  => '9.00',
				'run_at_gmt' => '2030-01-01 10:00:00',
			)
		);
		$row = ChangeTable::insert(
			array(
				'product_id' => $skipped,
				'new_price'  => '9.00',
				'run_at_gmt' => '2030-01-01 10:00:00',
			)
		);
		ChangeTable::transition( $row, 'pending', 'skipped' );

		$this->assertSame( array(), Validator::check_item( $pending, '8.00', '2030-02-01 10:00:00' )['errors'], 'A later time is allowed.' );
		$this->assertSame( array(), Validator::check_item( $pending, '8.00' )['errors'], 'No time, no order check.' );
		$this->assertCount( 1, Validator::check_item( $pending, '8.00', '2030-01-01 10:00:00' )['errors'], 'The same time is refused.' );
		$this->assertCount( 1, Validator::check_item( $pending, '8.00', '2029-12-01 10:00:00' )['errors'], 'An earlier time is refused.' );
		$this->assertSame( array(), Validator::check_item( $skipped, '8.00', '2029-12-01 10:00:00' )['errors'] );
	}

	public function test_check_item_price_rules() {
		$id = Products::simple( '10.00' );

		$lower = Validator::check_item( $id, '8.00' );
		$this->assertSame( array(), $lower['errors'] );
		$this->assertSame( '8.00', $lower['new_price'] );
		$this->assertSame( array( 'The new price is the same as the current one.' ), Validator::check_item( $id, '10' )['errors'] );
		$this->assertSame( array(), Validator::check_item( $id, '12' )['errors'] );
	}

	public function test_check_item_collects_every_error() {
		$this->assertSame( array( 'Product no longer exists' ), Validator::check_item( 999999, '5' )['errors'] );

		$variable = Products::variable();
		$errors   = Validator::check_item( $variable['parent'], 'abc' )['errors'];
		$this->assertSame(
			array( 'Choose one of this product\'s variations instead.', 'Enter the price as a number, like 12.50.' ),
			$errors
		);
	}

	public function test_owner_messages_go_through_translation() {
		// Tag only our text domain, so a message that skips __() comes back untagged.
		add_filter(
			'gettext',
			static function ( $translated, $text, $domain ) {
				return 'performant-scheduled-prices-for-woocommerce' === $domain ? '[' . $translated . ']' : $translated;
			},
			10,
			3
		);
		$simple   = Products::simple();
		$variable = Products::variable();
		$grouped  = Products::grouped( array( $simple ) );
		$pending  = Products::simple();
		ChangeTable::insert(
			array(
				'product_id' => $pending,
				'new_price'  => '9.00',
				'run_at_gmt' => '2030-01-01 10:00:00',
			)
		);
		add_filter(
			'perfsp_can_schedule',
			static function () {
				return false;
			}
		);
		$messages = array(
			Validator::parse_price( '' )->get_error_message(),
			Validator::parse_price( '-1' )->get_error_message(),
			Validator::parse_price( 'abc' )->get_error_message(),
			Validator::parse_price( str_repeat( '1', 33 ) )->get_error_message(),
			Validator::check_product( 999999 )->get_error_message(),
			Validator::check_product( $variable['parent'] )->get_error_message(),
			Validator::check_product( $grouped )->get_error_message(),
			Validator::check_product( $simple )->get_error_message(),
			Validator::check_waiting( $pending, '2029-01-01 10:00:00' )->get_error_message(),
			Validator::check_item( $simple, '10' )['errors'][0],
		);
		foreach ( $messages as $message ) {
			$this->assertStringStartsWith( '[', $message );
			$this->assertStringEndsWith( ']', $message );
		}
		remove_all_filters( 'gettext' );
	}

	private function separators( string $decimal, string $thousands ): void {
		add_filter(
			'wc_get_price_decimal_separator',
			static function () use ( $decimal ) {
				return $decimal;
			}
		);
		add_filter(
			'wc_get_price_thousand_separator',
			static function () use ( $thousands ) {
				return $thousands;
			}
		);
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
