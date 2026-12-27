<?php
/**
 * Tests for the CSV exporter.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Csv;

use InvalidArgumentException;
use Performant\ScheduledPrices\Csv\Exporter;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_UnitTestCase;

/**
 * Covers Csv\Exporter (SPEC §9 component 21; F14).
 */
class ExporterTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		update_option( 'timezone_string', 'America/Toronto' );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( Installer::table() ) ); // phpcs:ignore WordPress.DB
	}

	private function add( int $product, string $gmt, array $extra = array() ): int {
		return ChangeTable::insert(
			array_merge(
				array(
					'product_id'   => $product,
					'product_name' => 'Product ' . $product,
					'old_price'    => '10.00',
					'new_price'    => '12.50',
					'run_at_gmt'   => $gmt,
				),
				$extra
			)
		);
	}

	/**
	 * Run the export into memory.
	 *
	 * @param string $which pending or log.
	 * @return array{0: string, 1: int} The text and the row count.
	 */
	private function export( string $which ): array {
		$h     = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$count = Exporter::write( $h, $which );
		rewind( $h );
		$text = stream_get_contents( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array( $text, $count );
	}

	/**
	 * Parse the CSV text, without the byte order mark.
	 *
	 * @param string $text The file.
	 * @return array<int, array<int, string>>
	 */
	private function rows( string $text ): array {
		$h = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $h, substr( $text, 3 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $h );
		$rows = array();
		$r    = fgetcsv( $h, 0, ',', '"', '' );
		while ( false !== $r ) {
			$rows[] = $r;
			$r      = fgetcsv( $h, 0, ',', '"', '' );
		}
		return $rows;
	}

	public function test_pending_has_header_and_rows_in_ascending_order_in_store_time() {
		$this->add( 3, '2030-07-01 16:00:00' );
		$this->add( 1, '2030-01-01 15:30:00' );
		$this->add( 2, '2030-01-01 15:30:00' );

		list( $text, $count ) = $this->export( 'pending' );
		$rows                 = $this->rows( $text );

		$this->assertSame( "\xEF\xBB\xBF", substr( $text, 0, 3 ) );
		$this->assertSame( 3, $count );
		$this->assertSame( array( 'product_id', 'product', 'old_price', 'new_price', 'run_at', 'run_at_utc', 'status' ), $rows[0] );
		$this->assertSame( array( '1', '2', '3' ), array( $rows[1][0], $rows[2][0], $rows[3][0] ) );
		$this->assertSame( array( '1', 'Product 1', '10.00', '12.50', '2030-01-01 10:30', '2030-01-01 15:30:00', 'Scheduled' ), $rows[1] );
		$this->assertSame( '2030-07-01 12:00', $rows[3][4] );
	}

	public function test_log_adds_columns_and_runs_newest_first() {
		$a = $this->add( 1, '2030-01-01 15:00:00', array( 'created_by' => self::factory()->user->create( array( 'user_login' => 'secretlogin' ) ) ) );
		$b = $this->add( 2, '2030-01-02 15:00:00' );
		$c = $this->add( 3, '2030-01-03 15:00:00' );
		ChangeTable::transition( $a, 'pending', 'applied', array( 'applied_at_gmt' => '2030-01-01 15:00:05' ) );
		ChangeTable::transition( $b, 'pending', 'skipped', array( 'reason' => 'Price changed' ) );
		ChangeTable::transition( $c, 'pending', 'cancelled' );

		list( $text, $count ) = $this->export( 'log' );
		$rows                 = $this->rows( $text );

		$this->assertSame( 3, $count );
		$this->assertSame( array( 'ran_at', 'ran_at_utc', 'reason' ), array_slice( $rows[0], 7 ) );
		$this->assertSame( array( '3', '2', '1' ), array( $rows[1][0], $rows[2][0], $rows[3][0] ) );
		$this->assertSame( array( '2030-01-01 10:00', '2030-01-01 15:00:05', '' ), array_slice( $rows[3], 7 ) );
		$this->assertSame( 'Price changed', $rows[2][9] );
		$this->assertSame( '', $rows[2][7] );
		$this->assertStringNotContainsString( 'secretlogin', $text );
		$this->assertCount( 10, $rows[1] );
	}

	public function test_text_starting_with_a_formula_character_is_prefixed() {
		$names = array( '=SUM(1)', '+1', '-1', '@x' );
		foreach ( $names as $i => $name ) {
			$id = $this->add( $i + 1, '2030-01-01 15:00:00', array( 'product_name' => $name ) );
			ChangeTable::transition( $id, 'pending', 'skipped', array( 'reason' => '=HYPERLINK("x")' ) );
		}
		$rows = $this->rows( $this->export( 'log' )[0] );
		$got  = array_map( static fn( $r ) => $r[1], array_slice( $rows, 1 ) );
		sort( $got );
		$want = array( "'+1", "'-1", "'=SUM(1)", "'@x" );
		sort( $want );
		$this->assertSame( $want, $got );
		$this->assertSame( "'=HYPERLINK(\"x\")", $rows[1][9] );
	}

	public function test_no_rows_gives_the_header_only() {
		list( $text, $count ) = $this->export( 'pending' );
		$this->assertSame( 0, $count );
		$this->assertCount( 1, $this->rows( $text ) );
	}

	public function test_filename_names_the_list() {
		$this->assertMatchesRegularExpression( '/^scheduled-prices-log-\d{4}-\d{2}-\d{2}\.csv$/', Exporter::filename( 'log' ) );
		$this->assertMatchesRegularExpression( '/^scheduled-prices-pending-\d{4}-\d{2}-\d{2}\.csv$/', Exporter::filename( 'pending' ) );
	}

	public function test_unknown_list_throws() {
		$this->expectException( InvalidArgumentException::class );
		$this->export( 'nope' );
	}

	public function test_ten_thousand_log_rows_take_one_query_a_page_and_one_more() {
		global $wpdb;
		$table = Installer::table();
		for ( $b = 0; $b < 10; $b++ ) {
			$values = array();
			for ( $i = 1; $i <= 1000; $i++ ) {
				$n        = $b * 1000 + $i;
				$values[] = $wpdb->prepare( '(%d, %s, %s, %s)', $n, 'applied', '1', gmdate( 'Y-m-d H:i:s', 1900000000 + $n ) );
			}
			$wpdb->query( "INSERT INTO {$table} (product_id, status, new_price, run_at_gmt) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->save_queries = true;
		$wpdb->queries      = array();
		$h                  = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$count              = Exporter::write( $h, 'log' );
		$selects            = array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( $q[0], $table ) );

		// The page size is pinned here, not read from ChangeTable: a budget that follows the constant would move with a halved page size and never fail.
		$this->assertSame( 500, ChangeTable::EXPORT_PAGE_SIZE, 'The page size changed; check the query budget below still means what it says.' );
		// One query per page, plus the empty page that ends the loop.
		$budget = (int) ceil( 10000 / 500 ) + 1;
		$this->assertSame( 10000, $count );
		$this->assertGreaterThanOrEqual( 1, count( $selects ), 'The counter saw no queries on our table.' );
		$this->assertLessThanOrEqual( $budget, count( $selects ), count( $selects ) . ' queries; the budget is ' . $budget . '.' );
	}
}
