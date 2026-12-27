<?php
/**
 * Tests for the CSV importer.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Csv;

use Performant\ScheduledPrices\Csv\Importer;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Csv\Importer (SPEC §9 component 20, F13).
 */
class ImporterTest extends WP_UnitTestCase {

	/**
	 * Files made by a test.
	 *
	 * @var string[]
	 */
	private $files = array();

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		update_option( 'timezone_string', 'America/Toronto' );
	}

	public function tear_down() {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_fourteen_valid_rows_give_fourteen_items() {
		$csv = "product,new_price\n";
		foreach ( Products::batch( 14 ) as $id ) {
			$csv .= "$id,20.00\n";
		}
		$result = $this->read( $csv );
		$this->assertCount( 14, $result['items'] );
		$this->assertSame( array(), $result['refused'] );
		$this->assertSame( '20.00', $result['items'][0]['new_price'] );
	}

	public function test_semicolon_bom_quotes_and_case_insensitive_header() {
		$id     = Products::simple();
		$csv    = "\xEF\xBB\xBF\"Product\";\" New_Price \";Notes\n$id;\"12.50\";\"Shirt; blue\"\n";
		$result = $this->read( $csv );
		$this->assertSame( array(), $result['refused'] );
		$this->assertSame( $id, $result['items'][0]['product_id'] );
		$this->assertSame( '12.50', $result['items'][0]['new_price'] );
	}

	public function test_quoted_field_with_a_comma() {
		$id     = Products::simple();
		$csv    = "product,notes,new_price\n$id,\"Shirt, blue\",12.50\n";
		$result = $this->read( $csv );
		$this->assertCount( 1, $result['items'] );
		$this->assertSame( '12.50', $result['items'][0]['new_price'] );
	}

	public function test_sku_and_id_both_resolve() {
		$a   = Products::simple();
		$b   = Products::simple();
		$sku = wc_get_product( $b )->get_sku();
		$res = $this->read( "product,new_price\n$a,11.00\n$sku,12.00\n" );
		$this->assertSame( array( $a, $b ), wp_list_pluck( $res['items'], 'product_id' ) );
	}

	public function test_bad_rows_are_refused_with_reasons_and_the_rest_stay() {
		$ok   = Products::simple();
		$var  = Products::variable();
		$csv  = "product,new_price,run_at\n";
		$csv .= "$ok,11.00,\n";
		$csv .= "NO-SUCH-SKU,11.00,\n";
		$csv .= "{$var['parent']},11.00,\n";
		$csv .= "$ok,abc,\n";
		$csv .= "$ok,11.00,2020-01-01 09:00\n";
		$csv .= "$ok,11.00,tomorrow\n";
		$res  = $this->read( $csv );
		$this->assertCount( 1, $res['items'] );
		$this->assertCount( 5, $res['refused'] );
		$this->assertSame( 'No product with this id or SKU.', $res['refused'][0]['reason'] );
		$this->assertSame( 3, $res['refused'][0]['line'] );
		$this->assertSame( 'NO-SUCH-SKU', $res['refused'][0]['product'] );
		$this->assertStringContainsString( 'variations', $res['refused'][1]['reason'] );
		$this->assertStringContainsString( 'number', $res['refused'][2]['reason'] );
		$this->assertSame( 'Choose a time in the future.', $res['refused'][3]['reason'] );
	}

	public function test_a_row_with_its_own_time_carries_date_and_time() {
		$id  = Products::simple();
		$res = $this->read( "product,new_price,run_at\n$id,11.00,2099-02-01 09:00\n" );
		$this->assertSame( '2099-02-01', $res['items'][0]['date'] );
		$this->assertSame( '09:00', $res['items'][0]['time'] );
	}

	public function test_formulas_are_never_evaluated() {
		$id  = Products::simple();
		$res = $this->read( "product,new_price\n$id,=HYPERLINK(\"http://example.com\")\n=1+1,5.00\n" );
		$this->assertSame( array(), $res['items'] );
		$this->assertCount( 2, $res['refused'] );
		$this->assertStringContainsString( 'number', $res['refused'][0]['reason'] );
		$this->assertSame( 'No product with this id or SKU.', $res['refused'][1]['reason'] );
	}

	public function test_whole_file_refusals() {
		$id = Products::simple();
		$this->refused( 'The file is larger than 1 MB.', "product,new_price\n$id,5\n", 1048577 );
		$rows = str_repeat( "$id,5\n", 201 );
		$this->refused( 'The file has more than 200 rows.', "product,new_price\n$rows" );
		$this->refused( 'The file needs the columns product and new_price.', "sku,price\n$id,5\n" );
		$this->refused( 'This doesn\'t look like a CSV file.', "product,new_price\n$id,5\0\n" );
		$this->refused( 'This doesn\'t look like a CSV file.', "product,new_price\n\xFF\xFE,5\n" );
	}

	public function test_exactly_two_hundred_rows_are_allowed() {
		$id  = Products::simple();
		$res = $this->read( "product,new_price\n" . str_repeat( "$id,5\n", 200 ) );
		$this->assertCount( 200, $res['items'] );
	}

	/**
	 * Assert a whole-file refusal.
	 *
	 * @param string $message Expected message.
	 * @param string $csv     File content.
	 * @param ?int   $size    Size to report, if not the real one.
	 */
	private function refused( string $message, string $csv, ?int $size = null ): void {
		$result = $this->read( $csv, $size );
		$this->assertWPError( $result );
		$this->assertSame( 'perfsp_import_refused', $result->get_error_code() );
		$this->assertSame( $message, $result->get_error_message() );
	}

	/**
	 * Read a CSV text.
	 *
	 * @param string $csv  Content.
	 * @param ?int   $size Size to report.
	 * @return array|\WP_Error
	 */
	private function read( string $csv, ?int $size = null ) {
		$path          = wp_tempnam( 'perfsp-csv' );
		$this->files[] = $path;
		file_put_contents( $path, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return Importer::read( $path, $size ?? strlen( $csv ) );
	}
}
