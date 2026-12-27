<?php
/**
 * The Must never rules (SPEC §6: 2, 3, 8) with every v0.2 way in: rules, terms and files.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Change\Undoer;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use Performant\ScheduledPrices\Tests\Support\Dates;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Must never 2, 3 and 8 hold for rule, term and file batches (v0.2, PHPUnit v02-never).
 */
class V02NeverTest extends WP_UnitTestCase {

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
		as_unschedule_all_actions( Scheduler::HOOK );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $manager );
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

	public function test_a_rule_batch_with_no_signed_preview_is_refused_and_stores_nothing() {
		$a     = Products::simple( '10.00' );
		$input = $this->forged( $this->rule_body( $a ), array( $a => '10.00' ) );
		$res   = $this->post( '/batches', $input );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'perfsp_not_previewed', $res->get_data()['code'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_rule_batch_whose_rule_changed_after_the_preview_is_refused() {
		$a     = Products::simple( '10.00' );
		$body  = $this->rule_body( $a );
		$p     = $this->post( '/preview', $body )->get_data();
		$input = $body + array(
			'batch_id' => $p['batch_id'],
			'token'    => $p['token'],
			'shown'    => array( $a => '10.00' ),
		);

		$input['items'][0]['rule'] = array(
			'type'  => 'raise_percent',
			'value' => '50',
		);

		$res = $this->post( '/batches', $input );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'perfsp_not_previewed', $res->get_data()['code'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_term_batch_with_no_signed_preview_is_refused_and_stores_nothing() {
		$ids  = Products::batch( 3 );
		$term = $this->campaign( $ids );
		$body = $this->term_body( $term );
		$rows = $this->post( '/preview', $body )->get_data()['rows'];
		$this->assertSame( 0, $this->stored() );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'product_id' => $row['product_id'],
				'new_price'  => '50.00',
			);
		}
		$input = $this->forged( $this->items_body( $items ), $this->shown_from( $rows ) );
		$res   = $this->post( '/batches', $input );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'perfsp_not_previewed', $res->get_data()['code'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_file_batch_with_no_signed_preview_is_refused_and_stores_nothing() {
		$a     = Products::simple( '10.00' );
		$items = array(
			array(
				'product_id' => $a,
				'new_price'  => '12.00',
				'date'       => Dates::date( 59 ),
				'time'       => '09:00',
			),
		);
		$input = $this->forged( $this->items_body( $items ), array( $a => '10.00' ) );
		$res   = $this->post( '/batches', $input );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'perfsp_not_previewed', $res->get_data()['code'] );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_previews_of_a_rule_a_term_and_a_file_store_no_row_and_change_no_option() {
		$a    = Products::simple( '10.00' );
		$ids  = Products::batch( 2 );
		$term = $this->campaign( $ids );
		$path = wp_tempnam( 'perfsp-csv' );
		file_put_contents( $path, "product,new_price\n$a,12.00\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		add_filter( 'perfsp_is_uploaded_file', '__return_true' );
		$options = $this->perfsp_options();

		$this->assertSame( 200, $this->post( '/preview', $this->rule_body( $a ) )->get_status() );
		$this->assertSame( 200, $this->post( '/preview', $this->term_body( $term ) )->get_status() );
		$this->assertSame( 200, $this->upload( $path )->get_status() );

		$this->assertSame( 0, $this->stored() );
		$this->assertSame( $options, $this->perfsp_options() );
		wp_delete_file( $path );
	}

	public function test_a_hand_edit_after_the_first_applied_skips_the_second_with_its_reason() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id );
		$a   = $ids[0];
		$b   = $ids[1];

		$this->assertSame( 'applied', Applier::run( $a ) );
		$product = wc_get_product( $id );
		$product->set_regular_price( '11.00' );
		$product->save();

		$this->assertSame( 'skipped', Applier::run( $b ) );
		$this->assertSame(
			'Price was edited after scheduling (now 11.00, expected 12.00)',
			ChangeTable::get( $b )['reason']
		);
		$this->assertSame( '11.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_undo_of_the_first_is_refused_after_the_second_applied_and_the_price_stays() {
		$id  = Products::simple( '10.00' );
		$ids = $this->chain( $id );
		$a   = $ids[0];
		Applier::run( $a );
		Applier::run( $ids[1] );

		$result = Undoer::undo( $a );

		$this->assertWPError( $result );
		$this->assertSame( 'The price changed since (now 14.00).', $result->get_error_message() );
		$this->assertSame( 'applied', ChangeTable::get( $a )['status'] );
		$this->assertSame( '14.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_a_200_row_term_preview_with_one_product_deleted_is_409_and_stores_nothing() {
		$ids     = Products::batch( 200 );
		$term    = $this->campaign( $ids );
		$preview = $this->post( '/preview', $this->term_body( $term ) )->get_data();
		$this->assertCount( 200, $preview['rows'] );

		// The owner sees and signs this preview; only then does a product go.
		$gone = $ids[100];
		wc_get_product( $gone )->delete( true );

		$items = array();
		foreach ( $preview['rows'] as $row ) {
			$items[] = array(
				'product_id' => $row['product_id'],
				'new_price'  => '50.00',
			);
		}
		$input = $this->items_body( $items ) + array(
			'batch_id' => $preview['batch_id'],
			'token'    => $preview['token'],
			'shown'    => $this->shown_from( $preview['rows'] ),
		);
		$res   = $this->post( '/batches', $input );

		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfsp_stale_preview', $res->get_data()['code'] );
		$marked = array_values(
			array_filter(
				$res->get_data()['data']['preview']['rows'],
				static function ( array $row ) use ( $gone ): bool {
					return (int) $row['product_id'] === $gone;
				}
			)
		);
		$this->assertTrue( $marked[0]['changed'] );
		$this->assertSame( 0, $this->stored() );
	}

	/**
	 * A rule item for one product, dated 30 days ahead, 09:00.
	 *
	 * @param int $id Product id.
	 * @return array<string,mixed>
	 */
	private function rule_body( int $id ): array {
		return $this->items_body(
			array(
				array(
					'product_id' => $id,
					'rule'       => array(
						'type'  => 'raise_percent',
						'value' => '10',
					),
				),
			)
		);
	}

	/**
	 * A term and one new price, dated 30 days ahead, 09:00.
	 *
	 * @param int $term Term id.
	 * @return array<string,mixed>
	 */
	private function term_body( int $term ): array {
		return array(
			'term'      => array(
				'taxonomy' => 'product_cat',
				'id'       => $term,
			),
			'new_price' => '50.00',
			'date'      => Dates::date( 30 ),
			'time'      => '09:00',
		);
	}

	/**
	 * Items with the batch's date and time.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @return array<string,mixed>
	 */
	private function items_body( array $items ): array {
		return array(
			'items' => $items,
			'date'  => Dates::date( 30 ),
			'time'  => '09:00',
		);
	}

	/**
	 * A confirm body with a token no preview ever made.
	 *
	 * @param array<string,mixed> $body  Items, date and time.
	 * @param array<int,string>   $shown Old price by product id.
	 * @return array<string,mixed>
	 */
	private function forged( array $body, array $shown ): array {
		return $body + array(
			'batch_id' => str_repeat( 'a', 32 ),
			'token'    => str_repeat( 'a', 64 ),
			'shown'    => $shown,
		);
	}

	/**
	 * Old price by product id, from preview rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Preview rows.
	 * @return array<int,string>
	 */
	private function shown_from( array $rows ): array {
		$shown = array();
		foreach ( $rows as $row ) {
			$shown[ (int) $row['product_id'] ] = (string) $row['old_price'];
		}
		return $shown;
	}

	/**
	 * A category holding the products.
	 *
	 * @param int[] $ids Product ids.
	 * @return int Term id.
	 */
	private function campaign( array $ids ): int {
		$term = (int) wp_insert_term( 'V02 campaign ' . self::next_name(), 'product_cat' )['term_id'];
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, array( $term ), 'product_cat' );
		}
		return $term;
	}

	/**
	 * Two chained rows 10 → 12 → 14, each with an action.
	 *
	 * @param int $id Product id.
	 * @return int[]
	 */
	private function chain( int $id ): array {
		$steps = array(
			array( '10.00', '12.00', Dates::gmt( Dates::date( 59 ) ) ),
			array( '12.00', '14.00', Dates::gmt( Dates::date( 88 ) ) ),
		);
		$ids   = array();
		foreach ( $steps as $i => $step ) {
			$row   = ChangeTable::insert(
				array(
					'product_id'  => $id,
					'old_price'   => $step[0],
					'new_price'   => $step[1],
					'run_at_gmt'  => $step[2],
					'created_gmt' => gmdate( 'Y-m-d H:i:s', 1000000 + $i ),
				)
			);
			$ids[] = $row;
			as_schedule_single_action( strtotime( $step[2] . ' UTC' ), Scheduler::HOOK, array( $row ), Scheduler::GROUP, true );
		}
		return $ids;
	}

	/**
	 * The perfsp_ options, to see that a preview changes none.
	 *
	 * @return array<string,mixed>
	 */
	private function perfsp_options(): array {
		return array_filter(
			wp_load_alloptions(),
			static function ( string $name ): bool {
				return 0 === strpos( $name, 'perfsp' );
			},
			ARRAY_FILTER_USE_KEY
		);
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

	private function stored(): int {
		return array_sum( ChangeTable::count_by_status() );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
