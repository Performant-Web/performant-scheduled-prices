<?php
/**
 * Tests for the changes list, cancel and undo routes.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Rest;

use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Rest\ChangesController (SPEC §9, F5 to F8, §10).
 */
class ChangesRoutesTest extends WP_UnitTestCase {

	/**
	 * The shop manager.
	 *
	 * @var int
	 */
	private $manager = 0;

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		update_option( 'timezone_string', 'America/Toronto' );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$this->manager = self::factory()->user->create(
			array(
				'role'         => 'shop_manager',
				'display_name' => 'Sam Manager',
			)
		);
		get_userdata( $this->manager )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $this->manager );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_pending_is_in_due_order_with_overdue_and_needs_a_look() {
		$id = Products::simple();
		$c  = $this->row( $id, '+3 days' );
		$a  = $this->row( $id, '+1 day' );
		$b  = $this->row( $id, '+2 days' );
		$o  = $this->row( $id, '-1 day' );
		$s  = $this->row( $id, '-5 days', 'applying', array( 'applied_at_gmt' => gmdate( 'Y-m-d H:i:s', time() - 7200 ) ) );
		$d  = $this->get( array() )->get_data();
		$this->assertSame( array( $s, $o, $a, $b, $c ), wp_list_pluck( $d, 'id' ) );
		$this->assertTrue( $d[1]['overdue'] );
		$this->assertFalse( $d[2]['overdue'] );
		$this->assertTrue( $d[0]['needs_a_look'] );
		$this->assertTrue( $d[0]['can_cancel'] );
		$this->assertFalse( $d[0]['overdue'] );
	}

	public function test_log_is_newest_first_with_saved_name_and_scheduler() {
		$gone = Products::simple();
		$keep = Products::simple();
		$old  = $this->row( $gone, '-3 days', 'applied' );
		$new  = $this->row( $keep, '-1 day', 'cancelled' );
		wp_delete_post( $gone, true );
		$res  = $this->get( array( 'view' => 'log' ) );
		$data = $res->get_data();
		$this->assertSame( array( $new, $old ), wp_list_pluck( $data, 'id' ) );
		$this->assertNull( $data[1]['edit_url'] );
		$this->assertSame( 'Saved name', $data[1]['product_name'] );
		$this->assertNotNull( $data[0]['edit_url'] );
		$this->assertSame( 'Sam Manager', $data[0]['scheduled_by'] );
		$this->assertSame( '2', $res->get_headers()['X-WP-Total'] );
	}

	public function test_time_zone_change_changes_when_not_run_at() {
		$id = Products::simple();
		$this->row( $id, '+1 day' );
		$before = $this->get( array() )->get_data()[0];
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$after = $this->get( array() )->get_data()[0];
		$this->assertSame( $before['run_at_gmt'], $after['run_at_gmt'] );
		$this->assertNotSame( $before['when'], $after['when'] );
		$this->assertStringContainsString( '(UTC+09:00)', $after['when'] );
	}

	public function test_cancel_then_again_is_409() {
		$id  = $this->row( Products::simple(), '+1 day' );
		$res = $this->post( $id, 'cancel' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'cancelled', $res->get_data()['status'] );
		$this->assertSame( 409, $this->post( $id, 'cancel' )->get_status() );
	}

	public function test_undo_and_hand_edit() {
		$applied = array(
			'new_price'         => '12.00',
			'applied_old_price' => '10.00',
		);
		$product = Products::simple( '12.00' );
		$id      = $this->row( $product, '-1 day', 'applied', $applied );
		$res     = $this->post( $id, 'undo' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'undone', $res->get_data()['status'] );

		$edited = Products::simple( '12.50' );
		$id2    = $this->row( $edited, '-1 day', 'applied', $applied );
		$res    = $this->post( $id2, 'undo' );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'The price changed since (now 12.50).', $res->get_data()['message'] );
	}

	public function test_without_capability_or_nonce_every_route_is_403() {
		$id     = $this->row( Products::simple(), '+1 day' );
		$people = array(
			'customer'        => self::factory()->user->create( array( 'role' => 'customer' ) ),
			'logged out'      => 0,
			'admin, no nonce' => self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);
		get_userdata( $people['admin, no nonce'] )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		foreach ( $people as $name => $user ) {
			wp_set_current_user( $user );
			if ( 'admin, no nonce' === $name ) {
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
				$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's global.
				rest_cookie_check_errors( null );
				unset( $GLOBALS['wp_rest_auth_cookie'] );
			}
			$this->assertSame( 403, $this->get( array() )->get_status(), $name );
			$this->assertSame( 403, $this->post( $id, 'cancel' )->get_status(), $name );
			$this->assertSame( 403, $this->post( $id, 'undo' )->get_status(), $name );
		}
		$this->assertSame( 'pending', ChangeTable::get( $id )['status'] );
	}

	public function test_a_page_of_10000_rows_costs_6_queries_or_fewer() {
		global $wpdb;
		$ids   = array( Products::simple(), Products::simple() );
		$table = Installer::table();
		for ( $chunk = 0; $chunk < 10; $chunk++ ) {
			$values = array();
			for ( $i = 0; $i < 1000; $i++ ) {
				$n        = $chunk * 1000 + $i;
				$values[] = $wpdb->prepare(
					"(%d, 0, %s, '10.00', '12.00', %s, 'America/Toronto', 'pending', '', '', '', %d, %s)",
					$ids[ $n % 2 ],
					'Name ' . $n,
					gmdate( 'Y-m-d H:i:s', time() + 3600 + $n * 60 ),
					$this->manager,
					gmdate( 'Y-m-d H:i:s' )
				);
			}
			// phpcs:ignore WordPress.DB
			$wpdb->query( "INSERT INTO {$table} (product_id, parent_id, product_name, old_price, new_price, run_at_gmt, store_tz, status, reason, applied_old_price, batch_id, created_by, created_gmt) VALUES " . implode( ',', $values ) );
		}
		$this->assertSame( 10000, ChangeTable::count( array( 'pending' ) ) );
		wp_cache_flush();
		$wpdb->queries = array();
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's constant.
		}
		$res = $this->get( array( 'per_page' => 100 ) );
		$this->assertCount( 100, $res->get_data() );
		// Queries our code starts; the cache flush above makes core reload options and the user, which is not ours.
		$ours = array_filter(
			(array) $wpdb->queries,
			static function ( $query ) {
				return false !== strpos( $query[2], 'ChangesController::' );
			}
		);
		$this->assertLessThanOrEqual( 6, count( $ours ), implode( "\n", wp_list_pluck( $ours, 0 ) ) );
		$this->assertGreaterThanOrEqual( 3, count( $ours ) );
	}

	/**
	 * Insert a row.
	 *
	 * @param int                  $product_id Product.
	 * @param string               $due        strtotime relative time.
	 * @param string               $status     Status.
	 * @param array<string, mixed> $extra      More columns for the row.
	 */
	private function row( int $product_id, string $due, string $status = 'pending', array $extra = array() ): int {
		global $wpdb;
		$id  = ChangeTable::insert(
			array_merge(
				array(
					'product_id'   => $product_id,
					'product_name' => 'Saved name',
					'old_price'    => '10.00',
					'new_price'    => '12.00',
					'run_at_gmt'   => gmdate( 'Y-m-d H:i:s', strtotime( $due ) ),
					'store_tz'     => 'America/Toronto',
					'created_by'   => $this->manager,
				),
				$extra
			)
		);
		$set = array( 'status' => $status );
		if ( isset( $extra['applied_at_gmt'] ) ) {
			$set['applied_at_gmt'] = $extra['applied_at_gmt'];
		}
		$wpdb->update( Installer::table(), $set, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $id;
	}

	private function get( array $params ) {
		$req = new WP_REST_Request( 'GET', '/performant-scheduled-prices/v1/changes' );
		$req->set_query_params( $params );
		return rest_do_request( $req );
	}

	private function post( int $id, string $action ) {
		return rest_do_request( new WP_REST_Request( 'POST', "/performant-scheduled-prices/v1/changes/{$id}/{$action}" ) );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
