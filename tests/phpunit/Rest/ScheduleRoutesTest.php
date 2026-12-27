<?php
/**
 * Tests for the search, preview and confirm routes.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Rest;

use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use Performant\ScheduledPrices\Tests\Support\Dates;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Rest\Routes and Rest\ScheduleController (SPEC §9, F1, F2, F5.5).
 */
class ScheduleRoutesTest extends WP_UnitTestCase {

	/**
	 * Outside requests seen.
	 *
	 * @var int
	 */
	private $http_calls = 0;

	/**
	 * The shop manager.
	 *
	 * @var int
	 */
	private $manager = 0;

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
		as_unschedule_all_actions( Scheduler::HOOK );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$this->manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$this->grant( $this->manager );
		wp_set_current_user( $this->manager );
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
		$this->assertSame( 0, $this->http_calls );
		as_unschedule_all_actions( Scheduler::HOOK );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_search_returns_variations_not_the_parent_and_never_grouped() {
		$var    = Products::variable();
		$simple = Products::simple();
		Products::grouped( array( $simple ) );
		$res = $this->get( array( 'search' => 'LAB-' ) );
		$this->assertSame( 200, $res->get_status() );
		$ids = wp_list_pluck( $res->get_data(), 'id' );
		$this->assertContains( $var['variations']['S'], $ids );
		$this->assertNotContains( $var['parent'], $ids );
		foreach ( $res->get_data() as $row ) {
			$this->assertNotSame( 'grouped', wc_get_product( $row['id'] )->get_type() );
		}
		$this->assertLessThanOrEqual( 20, count( $ids ) );
	}

	public function test_search_flags_a_waiting_product() {
		$id = Products::simple();
		Scheduler::confirm( $this->confirm_input( array( $id => '12.00' ) ), 1 );
		$res = $this->get( array( 'search' => wc_get_product( $id )->get_sku() ) );
		$this->assertTrue( $res->get_data()[0]['waiting'] );
	}

	public function test_short_search_is_400() {
		$res = $this->get( array( 'search' => 'a' ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'perfsp_search_short', $res->get_data()['code'] );
	}

	public function test_preview_stores_nothing() {
		$a   = Products::simple( '10.00' );
		$b   = Products::simple( '11.00' );
		$res = $this->post( '/preview', $this->body( $this->prices( $a, '12.00', $b, '13.00' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertCount( 2, $data['rows'] );
		$this->assertNotSame( '', $data['summary'] );
		$this->assertNotSame( '', $data['token'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_preview_error_is_400() {
		$a   = Products::simple();
		$res = $this->post( '/preview', array_merge( $this->body( array( $a => '12.00' ) ), array( 'date' => '2000-01-01' ) ) );
		$this->assertSame( 400, $res->get_status() );
	}

	public function test_confirm_stores_rows() {
		$a   = Products::simple( '10.00' );
		$b   = Products::simple( '11.00' );
		$res = $this->post( '/batches', $this->confirm_input( $this->prices( $a, '12.00', $b, '13.00' ) ) );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 2, $res->get_data()['saved'] );
		$this->assertSame( 2, $this->stored() );
	}

	public function test_forged_token_is_400_and_stores_nothing() {
		$a              = Products::simple();
		$input          = $this->confirm_input( array( $a => '12.00' ) );
		$input['token'] = str_repeat( 'a', 64 );
		$res            = $this->post( '/batches', $input );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'perfsp_not_previewed', $res->get_data()['code'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_stale_preview_is_409() {
		$a     = Products::simple( '10.00' );
		$input = $this->confirm_input( array( $a => '12.00' ) );
		$p     = wc_get_product( $a );
		$p->set_regular_price( '11.00' );
		$p->save();
		$res = $this->post( '/batches', $input );
		$this->assertSame( 409, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 'perfsp_stale_preview', $data['code'] );
		$this->assertTrue( $data['data']['preview']['rows'][0]['changed'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_rule_item_previews_and_an_unknown_rule_type_is_400() {
		$a    = Products::simple( '10.00' );
		$body = $this->body( array() );
		$rule = array(
			'type'  => 'raise_percent',
			'value' => '10',
		);

		$body['items'] = array(
			array(
				'product_id' => $a,
				'rule'       => $rule,
			),
		);
		$res           = $this->post( '/preview', $body );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '11.00', $res->get_data()['rows'][0]['new_price'] );
		$this->assertSame( $rule, $res->get_data()['rows'][0]['rule'] );

		$rule['type']             = 'double';
		$body['items'][0]['rule'] = $rule;
		$this->assertSame( 400, $this->post( '/preview', $body )->get_status() );
		$confirm = $body + array(
			'batch_id' => str_repeat( 'a', 32 ),
			'token'    => 'x',
			'shown'    => (object) array(),
		);
		$this->assertSame( 400, $this->post( '/batches', $confirm )->get_status() );
	}

	public function test_without_capability_or_nonce_every_route_is_403() {
		$a              = Products::simple();
		$input          = $this->confirm_input( array( $a => '12.00' ) );
		$input['items'] = array(
			array(
				'product_id' => $a,
				'rule'       => array(
					'type'  => 'raise_percent',
					'value' => '10',
				),
			),
		);
		$people         = array(
			'customer'        => self::factory()->user->create( array( 'role' => 'customer' ) ),
			'logged out'      => 0,
			'admin, no nonce' => self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);
		$this->grant( $people['admin, no nonce'] );
		foreach ( $people as $name => $user ) {
			wp_set_current_user( $user );
			if ( 'admin, no nonce' === $name ) {
				// What core does to a cookie request without a valid nonce: the user becomes anonymous.
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
				$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's global. As if the request came with a valid login cookie.
				rest_cookie_check_errors( null );
				unset( $GLOBALS['wp_rest_auth_cookie'] );
			}
			$this->assertSame( 403, $this->get( array( 'search' => 'LAB' ) )->get_status(), $name );
			$this->assertSame( 403, $this->post( '/preview', $input )->get_status(), $name );
			$this->assertSame( 403, $this->post( '/batches', $input )->get_status(), $name );
		}
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * Body for /preview.
	 *
	 * @param array<int,string> $prices New price by product id.
	 * @return array<string,mixed>
	 */
	private function body( array $prices ): array {
		$items = array();
		foreach ( $prices as $id => $price ) {
			$items[] = array(
				'product_id' => $id,
				'new_price'  => $price,
			);
		}
		return array(
			'items' => $items,
			'date'  => Dates::date( 30 ),
			'time'  => '09:00',
		);
	}

	/**
	 * Body for /batches, from a real preview call.
	 *
	 * @param array<int,string> $prices New price by product id.
	 * @return array<string,mixed>
	 */
	private function confirm_input( array $prices ): array {
		$body  = $this->body( $prices );
		$p     = $this->post( '/preview', $body )->get_data();
		$shown = array();
		foreach ( $p['rows'] as $row ) {
			$shown[ (string) $row['product_id'] ] = $row['old_price'];
		}
		return $body + array(
			'batch_id' => $p['batch_id'],
			'token'    => $p['token'],
			'shown'    => $shown,
		);
	}

	public function test_terms_finds_a_category_and_a_tag_and_returns_at_most_20() {
		$cat = wp_insert_term( 'Zebra winter', 'product_cat' );
		$tag = wp_insert_term( 'Zebra clearance', 'product_tag' );
		$res = $this->get_route( '/terms', array( 'search' => 'Zebra' ) );
		$this->assertSame( 200, $res->get_status() );
		$found = wp_list_pluck( $res->get_data(), 'taxonomy', 'id' );
		$this->assertSame( 'product_cat', $found[ $cat['term_id'] ] );
		$this->assertSame( 'product_tag', $found[ $tag['term_id'] ] );
		for ( $i = 0; $i < 25; $i++ ) {
			wp_insert_term( 'Many ' . $i, 'product_tag' );
		}
		$this->assertCount( 20, $this->get_route( '/terms', array( 'search' => 'Many' ) )->get_data() );
		$this->assertSame( 400, $this->get_route( '/terms', array( 'search' => '' ) )->get_status() );
	}

	public function test_a_term_with_a_rule_previews_its_rows_and_stores_nothing() {
		$ids  = Products::batch( 3 );
		$grp  = Products::grouped( array( $ids[0] ) );
		$term = wp_insert_term( 'Campaign', 'product_cat' )['term_id'];
		foreach ( array_merge( $ids, array( $grp ) ) as $id ) {
			wp_set_object_terms( $id, array( $term ), 'product_cat' );
		}
		$body         = $this->body( array() );
		$body['term'] = array(
			'taxonomy' => 'product_cat',
			'id'       => $term,
		);
		$body['rule'] = array(
			'type'  => 'raise_percent',
			'value' => '10',
		);
		unset( $body['items'] );
		$res = $this->post( '/preview', $body );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		$this->assertSame( $ids, wp_list_pluck( $data['rows'], 'product_id' ) );
		$this->assertSame( 1, $data['left_out'][0]['count'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_re_previewing_under_the_same_batch_id_and_confirming_again_never_schedules_twice() {
		$ids  = Products::batch( 3 );
		$term = wp_insert_term( 'Batch twice', 'product_cat' )['term_id'];
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, array( $term ), 'product_cat' );
		}
		$body         = $this->body( array() );
		$body['term'] = array(
			'taxonomy' => 'product_cat',
			'id'       => $term,
		);
		$body['rule'] = array(
			'type'  => 'raise_percent',
			'value' => '10',
		);
		unset( $body['items'] );
		$all   = $this->post( '/preview', $body )->get_data();
		$batch = $all['batch_id'];
		$this->assertCount( 3, $all['rows'] );

		// Untick the third row: re-preview the other two under the same batch id, then confirm them.
		$two = $this->post( '/preview', $this->items_body( array_slice( $all['rows'], 0, 2 ), $batch ) );
		$this->assertSame( 200, $two->get_status() );
		$two = $two->get_data();
		$this->assertSame( $batch, $two['batch_id'] );
		$first = $this->post( '/batches', $this->confirm_body( $two, $two['rows'] ) );
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 2, $first->get_data()['saved'] );
		$this->assertSame( 2, $this->stored() );

		// The same confirm sent again must not add rows. Whatever it answers, nothing new is stored.
		$again = $this->post( '/batches', $this->confirm_body( $two, $two['rows'] ) );
		$this->assertContains( $again->get_status(), array( 400, 409 ) );
		$this->assertSame( 2, $this->stored() );

		// Confirm with the token of the full three-row preview: refused, and still two rows.
		$stale = $this->post( '/batches', $this->confirm_body( $all, $all['rows'] ) );
		$this->assertContains( $stale->get_status(), array( 400, 409 ) );
		$this->assertSame( 2, $this->stored() );

		$rows    = ChangeTable::query( array( 'statuses' => array( ChangeTable::PENDING ) ) );
		$pending = array_map( 'intval', wp_list_pluck( $rows, 'product_id' ) );
		sort( $pending );
		$this->assertSame( array( $ids[0], $ids[1] ), $pending, 'One pending row per product, for the two confirmed products only.' );
	}

	/**
	 * Body for /preview with rows from an earlier preview, under an existing batch id.
	 *
	 * @param array<int, array<string, mixed>> $rows     Rows to include.
	 * @param string                           $batch_id The batch id to reuse.
	 * @return array<string, mixed>
	 */
	private function items_body( array $rows, string $batch_id ): array {
		$body             = $this->body( array() );
		$body['items']    = array_map(
			static fn( array $row ): array => array(
				'product_id' => $row['product_id'],
				'new_price'  => $row['new_price'],
			),
			$rows
		);
		$body['batch_id'] = $batch_id;
		return $body;
	}

	/**
	 * Body for /batches from a preview and the rows to confirm.
	 *
	 * @param array<string, mixed>             $preview The preview the token came from.
	 * @param array<int, array<string, mixed>> $rows    Rows to confirm.
	 * @return array<string, mixed>
	 */
	private function confirm_body( array $preview, array $rows ): array {
		$body  = $this->items_body( $rows, $preview['batch_id'] );
		$shown = array();
		foreach ( $rows as $row ) {
			$shown[ (string) $row['product_id'] ] = $row['old_price'];
		}
		return $body + array(
			'token' => $preview['token'],
			'shown' => $shown,
		);
	}

	public function test_a_200_row_term_preview_stays_within_the_query_budget() {
		$term = wp_insert_term( 'Big', 'product_cat' )['term_id'];
		foreach ( Products::batch( 200 ) as $id ) {
			wp_set_object_terms( $id, array( $term ), 'product_cat' );
		}
		$body  = array(
			'term'      => array(
				'taxonomy' => 'product_cat',
				'id'       => $term,
			),
			'new_price' => '50.00',
			'date'      => gmdate( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ),
			'time'      => '09:00',
		);
		$other = 0;
		$count = function ( $query ) use ( &$other ) {
			if ( ! preg_match( '/\b(posts|postmeta|wc_product_meta_lookup)\b|tr\.object_id/', $query ) ) {
				++$other;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$res = $this->post( '/preview', $body );
		remove_filter( 'query', $count );
		$this->assertSame( 200, $res->get_status() );
		$this->assertCount( 200, $res->get_data()['rows'] );
		$this->assertLessThanOrEqual( 10, $other, "Queries beyond the product reads: $other" );
	}

	public function test_a_subscriber_gets_403_on_terms_and_a_term_preview() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->get_route( '/terms', array( 'search' => 'a' ) )->get_status() );
		$body = array(
			'term'      => array(
				'taxonomy' => 'product_cat',
				'id'       => 1,
			),
			'new_price' => '5',
			'date'      => '2099-01-01',
			'time'      => '09:00',
		);
		$this->assertSame( 403, $this->post( '/preview', $body )->get_status() );
	}

	public function test_confirm_stores_each_rows_own_time() {
		$a                         = Products::simple( '10.00' );
		$b                         = Products::simple( '11.00' );
		$input                     = $this->body( $this->prices( $a, '12.00', $b, '13.00' ) );
		$input['items'][1]['date'] = Dates::date( 59 );
		$input['items'][1]['time'] = '09:00';
		$preview                   = $this->post( '/preview', $input )->get_data();
		$input                    += array(
			'batch_id' => $preview['batch_id'],
			'token'    => $preview['token'],
			'shown'    => array(
				$a => '10.00',
				$b => '11.00',
			),
		);
		$res                       = $this->post( '/batches', $input );
		$this->assertSame( 201, $res->get_status() );
		$rows = ChangeTable::query(
			array(
				'statuses' => array( ChangeTable::PENDING ),
				'orderby'  => 'run_at_gmt',
				'order'    => 'ASC',
			)
		);
		$this->assertSame( array( Dates::gmt( Dates::date( 30 ) ), Dates::gmt( Dates::date( 59 ) ) ), wp_list_pluck( $rows, 'run_at_gmt' ) );
	}

	public function test_multipart_preview_lists_rows_and_stores_nothing() {
		$a    = Products::simple( '10.00' );
		$b    = Products::simple( '11.00' );
		$path = wp_tempnam( 'perfsp-csv' );
		file_put_contents( $path, "product,new_price\n$a,12.00\n$b,abc\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		add_filter( 'perfsp_is_uploaded_file', '__return_true' );
		$uploads = wp_get_upload_dir()['basedir'];
		$files   = is_dir( $uploads ) ? count( (array) glob( $uploads . '/*' ) ) : 0;
		$options = wp_load_alloptions();
		$res     = $this->upload( $path );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertCount( 1, $data['rows'] );
		$this->assertCount( 1, $data['refused'] );
		$this->assertSame( 0, $this->stored() );
		$this->assertSame( array_keys( $options ), array_keys( wp_load_alloptions() ) );
		$this->assertSame( $files, is_dir( $uploads ) ? count( (array) glob( $uploads . '/*' ) ) : 0 );
		$this->assertFileExists( $path );
		wp_delete_file( $path );
	}

	public function test_a_path_that_was_not_uploaded_is_refused_and_a_subscriber_gets_403() {
		$a    = Products::simple();
		$path = wp_tempnam( 'perfsp-csv' );
		file_put_contents( $path, "product,new_price\n$a,12.00\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 400, $this->upload( $path )->get_status() );
		add_filter( 'perfsp_is_uploaded_file', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->upload( $path )->get_status() );
		wp_delete_file( $path );
	}

	/**
	 * POST /preview as multipart with a file.
	 *
	 * @param string $path The temporary file.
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

	private function get_route( string $route, array $params ) {
		$req = new WP_REST_Request( 'GET', '/performant-scheduled-prices/v1' . $route );
		$req->set_query_params( $params );
		return rest_do_request( $req );
	}

	private function get( array $params ) {
		$req = new WP_REST_Request( 'GET', '/performant-scheduled-prices/v1/products' );
		$req->set_query_params( $params );
		return rest_do_request( $req );
	}

	private function post( string $route, array $body ) {
		$req = new WP_REST_Request( 'POST', '/performant-scheduled-prices/v1' . $route );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
		return rest_do_request( $req );
	}

	/**
	 * Two products and their new prices.
	 *
	 * @param int    $a  First id.
	 * @param string $pa Its price.
	 * @param int    $b  Second id.
	 * @param string $pb Its price.
	 * @return array<int,string>
	 */
	private function prices( int $a, string $pa, int $b, string $pb ): array {
		return array(
			$a => $pa,
			$b => $pb,
		);
	}

	/**
	 * Give a user WooCommerce's capability (the test database may not have it on the role).
	 *
	 * @param int $user_id The user.
	 */
	private function grant( int $user_id ): void {
		get_userdata( $user_id )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
	}

	private function stored(): int {
		return array_sum( ChangeTable::count_by_status() );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
