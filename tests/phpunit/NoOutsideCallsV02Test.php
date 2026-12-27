<?php
/**
 * SPEC §12 v0.2 "no-outside-calls": an import and an export make no HTTP request.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use Performant\ScheduledPrices\Csv\Exporter;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Tests\Lab\Products;
use Performant\ScheduledPrices\Tests\Support\Dates;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Must never 7 for v0.2 (SPEC §7, §12): a file preview, its confirm and both exports send nothing off the site.
 */
class NoOutsideCallsV02Test extends WP_UnitTestCase {

	/**
	 * Outside requests seen.
	 *
	 * @var int
	 */
	private $http_calls = 0;

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not available.' );
		}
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
		$this->http_calls = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
	}

	public function tear_down() {
		remove_filter( 'perfsp_is_uploaded_file', '__return_true' );
		$this->assertSame( 0, $this->http_calls );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_a_file_import_confirm_and_both_exports_make_no_outside_request() {
		$a    = Products::simple( '10.00' );
		$b    = Products::simple( '20.00' );
		$path = wp_tempnam( 'perfsp-csv' );
		file_put_contents( $path, "product,new_price\n$a,12.00\n$b,22.00\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$preview = $this->upload( $path )->get_data();
		wp_delete_file( $path );
		$this->assertNotEmpty( $preview['batch_id'] );

		$items = array();
		foreach ( $preview['rows'] as $row ) {
			$items[] = array(
				'product_id' => $row['product_id'],
				'new_price'  => $row['new_price'],
				'date'       => Dates::date( 30 ),
				'time'       => '09:00',
			);
		}
		$shown = array();
		foreach ( $preview['rows'] as $row ) {
			$shown[ (int) $row['product_id'] ] = (string) $row['old_price'];
		}
		$confirm = $this->post(
			'/batches',
			array(
				'items'    => $items,
				'date'     => Dates::date( 30 ),
				'time'     => '09:00',
				'batch_id' => $preview['batch_id'],
				'token'    => $preview['token'],
				'shown'    => $shown,
			)
		);
		$this->assertSame( 201, $confirm->get_status() );

		$this->export( Exporter::PENDING );
		$this->export( Exporter::LOG );
	}

	public function test_the_request_spy_counts_and_blocks_a_direct_outside_request() {
		try {
			$result = wp_remote_get( 'https://example.org/' );
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 1, $this->http_calls );
		} finally {
			// tear_down expects zero; this test made one on purpose.
			$this->http_calls = 0;
		}
	}

	/**
	 * Write one export to a memory stream, as ExportAction does for the download.
	 *
	 * @param string $which pending or log.
	 */
	private function export( string $which ): void {
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		Exporter::write( $handle, $which );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * POST /preview as multipart with a CSV file.
	 *
	 * @param string $path The temporary file.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function upload( string $path ) {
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
		return rest_do_request( $req );
	}

	/**
	 * POST a JSON body to a route.
	 *
	 * @param string              $route The route, after the namespace.
	 * @param array<string,mixed> $body  The body.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function post( string $route, array $body ) {
		$req = new WP_REST_Request( 'POST', '/performant-scheduled-prices/v1' . $route );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
		return rest_do_request( $req );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
