<?php
/**
 * SPEC §10 v0.2 budgets: a 200-row file preview and a 200-row tag preview stay within 10 queries beyond the product reads.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use Performant\ScheduledPrices\Tests\Support\Dates;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the v0.2 rows of SPEC §10 (preview budget, timings for SPEC §15 item 12).
 */
class V02BudgetTest extends WP_UnitTestCase {

	/**
	 * Counter for unique term names.
	 *
	 * @var int
	 */
	private static $campaigns = 0;

	/**
	 * A number no earlier term in this run used.
	 */
	private static function next_name(): int {
		++self::$campaigns;
		return self::$campaigns;
	}

	/**
	 * Most queries our code may run beyond the product reads, for one preview.
	 */
	private const QUERY_BUDGET = 10;

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		$GLOBALS['wpdb']->save_queries = true;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		update_option( 'timezone_string', 'America/Toronto' );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $manager );
		add_filter( 'perfsp_is_uploaded_file', '__return_true' );
	}

	public function tear_down() {
		remove_filter( 'perfsp_is_uploaded_file', '__return_true' );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_a_200_row_file_preview_stays_within_10_queries_beyond_the_product_reads() {
		$ids  = Products::batch( 200 );
		$path = $this->csv_of_200( $ids );

		$started  = microtime( true );
		$response = $this->upload( $path );
		$seconds  = microtime( true ) - $started;
		wp_delete_file( $path );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 200, $response->get_data()['rows'] );
		$this->report( 'a 200-row file preview', $seconds );
		$this->assertBudget( $this->queries_beyond_product_reads(), 'a 200-row file preview' );
	}

	public function test_a_200_row_tag_preview_stays_within_10_queries_beyond_the_product_reads() {
		$ids = Products::batch( 200 );
		$tag = $this->attach_to( $ids, 'product_tag' );

		$started  = microtime( true );
		$response = $this->post( '/preview', $this->term_body( 'product_tag', $tag ) );
		$seconds  = microtime( true ) - $started;

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 200, $response->get_data()['rows'] );
		$this->report( 'a 200-row tag preview', $seconds );
		$this->assertBudget( $this->queries_beyond_product_reads(), 'a 200-row tag preview' );
	}

	public function test_the_query_counter_sees_one_known_query_made_by_our_code() {
		global $wpdb;
		$wpdb->queries = array();
		ChangeTable::count_by_status();
		$this->assertSame( 1, $this->queries_beyond_product_reads() );
	}

	public function test_a_200_row_category_preview_is_timed_for_spec_15_item_12() {
		$ids = Products::batch( 200 );
		$cat = $this->attach_to( $ids, 'product_cat' );

		$started  = microtime( true );
		$response = $this->post( '/preview', $this->term_body( 'product_cat', $cat ) );
		$seconds  = microtime( true ) - $started;

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 200, $response->get_data()['rows'] );
		$this->report( 'a 200-row category preview', $seconds );
	}

	/**
	 * Our queries that do not run inside WooCommerce's product data layer. A product read is one WooCommerce makes.
	 *
	 * @return int
	 */
	private function queries_beyond_product_reads(): int {
		global $wpdb;
		$count = 0;
		foreach ( (array) $wpdb->queries as $query ) {
			$frames = explode( ', ', (string) $query[2] );
			if ( $this->in_our_code( $frames ) && ! $this->in_woocommerce_data( $frames ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Whether a query's call stack has one of our frames.
	 *
	 * @param string[] $frames Call stack frames of one query.
	 */
	private function in_our_code( array $frames ): bool {
		foreach ( $frames as $frame ) {
			if ( str_starts_with( $frame, 'Performant\\ScheduledPrices\\' ) && ! str_starts_with( $frame, 'Performant\\ScheduledPrices\\Tests\\' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a query's call stack has one of WooCommerce's product data frames.
	 *
	 * @param string[] $frames Call stack frames of one query.
	 */
	private function in_woocommerce_data( array $frames ): bool {
		foreach ( $frames as $frame ) {
			if ( str_starts_with( $frame, 'WC_Product' ) || str_starts_with( $frame, 'WC_Data_Store' ) || str_starts_with( $frame, 'wc_get_product' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fail with both figures when a preview runs over the budget.
	 *
	 * @param int    $queries Queries beyond the product reads.
	 * @param string $what    The preview, for the message.
	 */
	private function assertBudget( int $queries, string $what ): void {
		fwrite( STDERR, sprintf( "\nV02 queries: %s ran %d beyond the product reads\n", $what, $queries ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		// A preview always reads our settings or table; zero means the counter saw nothing and the budget check would pass vacuously.
		$this->assertGreaterThanOrEqual( 1, $queries, sprintf( 'The counter saw no queries for %s; it cannot be checking the budget.', $what ) );
		$this->assertLessThanOrEqual(
			self::QUERY_BUDGET,
			$queries,
			sprintf( '%s ran %d queries beyond the product reads; the budget is %d.', $what, $queries, self::QUERY_BUDGET )
		);
	}

	/**
	 * Print a timing for the PR and SPEC §15 item 12.
	 *
	 * @param string $what    The preview.
	 * @param float  $seconds Seconds taken.
	 */
	private function report( string $what, float $seconds ): void {
		// The lab's figure for SPEC §15 item 12; printed so the PR can paste it.
		fwrite( STDERR, sprintf( "\nV02 timing: %s in %.2f s\n", $what, $seconds ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/**
	 * Half the products by id and half by SKU, one row each, 200 rows.
	 *
	 * @param int[] $ids Product ids.
	 * @return string Path of a temporary CSV file.
	 */
	private function csv_of_200( array $ids ): string {
		$lines = array( 'product,new_price' );
		foreach ( $ids as $i => $id ) {
			$product = $i < 100 ? (string) $id : (string) wc_get_product( $id )->get_sku();
			$lines[] = $product . ',12.00';
		}
		$path = wp_tempnam( 'perfsp-csv' );
		file_put_contents( $path, implode( "\n", $lines ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	/**
	 * Attach products to a new term.
	 *
	 * @param int[]  $ids      Product ids.
	 * @param string $taxonomy Taxonomy.
	 * @return int Term id.
	 */
	private function attach_to( array $ids, string $taxonomy ): int {
		$term = (int) wp_insert_term( 'V02 budget ' . self::next_name(), $taxonomy )['term_id'];
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, array( $term ), $taxonomy, true );
		}
		return $term;
	}

	/**
	 * The body of a term preview at 12.00, dated 30 days ahead, 09:00.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term     Term id.
	 * @return array<string,mixed>
	 */
	private function term_body( string $taxonomy, int $term ): array {
		return array(
			'term'      => array(
				'taxonomy' => $taxonomy,
				'id'       => $term,
			),
			'new_price' => '12.00',
			'date'      => Dates::date( 30 ),
			'time'      => '09:00',
		);
	}

	/**
	 * Clear the query log, then POST a JSON body to a route.
	 *
	 * @param string              $route The route, after the namespace.
	 * @param array<string,mixed> $body  The body.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function post( string $route, array $body ) {
		global $wpdb;
		$req = new WP_REST_Request( 'POST', '/performant-scheduled-prices/v1' . $route );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
		$wpdb->queries = array();
		return rest_do_request( $req );
	}

	/**
	 * POST /preview as multipart with a CSV file.
	 *
	 * @param string $path The temporary file.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function upload( string $path ) {
		global $wpdb;
		$req = new WP_REST_Request( 'POST', '/performant-scheduled-prices/v1/preview' );
		$req->set_header( 'content-type', 'multipart/form-data; boundary=x' );
		$req->set_body_params(
			array(
				'date' => Dates::date( 30 ),
				'time' => '09:00',
			)
		);
		$req->set_file_params(
			array(
				'file' => array(
					'name'     => 'prices.csv',
					'tmp_name' => $path,
					'size'     => (int) filesize( $path ),
					'error'    => 0,
				),
			)
		);
		$wpdb->queries = array();
		return rest_do_request( $req );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
