<?php
/**
 * Tests for the CSV download action.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Admin;

use Performant\ScheduledPrices\Admin\ExportAction;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WPDieException;
use WP_UnitTestCase;

/**
 * Covers Admin\ExportAction (SPEC §9 component 22; F14).
 */
class ExportActionTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		ChangeTable::insert(
			array(
				'product_id'   => Products::simple(),
				'product_name' => 'Pending one',
				'old_price'    => '10.00',
				'new_price'    => '12.00',
				'run_at_gmt'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'store_tz'     => 'UTC',
				'created_by'   => 1,
			)
		);
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		$_REQUEST = array();
		$_GET     = array();
		parent::tear_down();
	}

	public function test_a_shop_manager_with_a_nonce_gets_the_pending_csv() {
		$this->act_as( 'shop_manager' );
		$this->with_nonce();
		$this->assertStringContainsString( 'Pending one', $this->download( 'pending' ) );
	}

	public function test_the_log_list_gets_the_log_header() {
		$this->act_as( 'shop_manager' );
		$this->with_nonce();
		$this->assertStringContainsString( 'ran_at', $this->download( 'log' ) );
	}

	public function test_a_subscriber_with_their_own_nonce_gets_403_and_nothing() {
		$this->act_as( 'subscriber' );
		$this->with_nonce();
		$this->assert_refused( 'pending', 403 );
	}

	public function test_a_shop_manager_without_a_nonce_gets_nothing() {
		$this->act_as( 'shop_manager' );
		$_REQUEST = array();
		$this->assert_refused( 'pending', 403 );
	}

	public function test_a_wrong_nonce_gets_nothing() {
		$this->act_as( 'shop_manager' );
		$_REQUEST['_wpnonce'] = 'wrong';
		$this->assert_refused( 'pending', 403 );
	}

	public function test_an_unknown_list_gets_400() {
		$this->act_as( 'shop_manager' );
		$this->with_nonce();
		$this->assert_refused( 'other', 400 );
	}

	/**
	 * Run the action against a memory stream.
	 *
	 * @param string $which The list.
	 */
	private function download( string $which ): string {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		ExportAction::handle( $which, $stream );
		rewind( $stream );
		return (string) stream_get_contents( $stream );
	}

	/**
	 * Expect a refusal with a status and an empty stream.
	 *
	 * @param string $which   The list.
	 * @param int    $status The expected status.
	 */
	private function assert_refused( string $which, int $status ): void {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message, $title, $args ) {
					throw new WPDieException( (string) (int) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				};
			}
		);
		try {
			ExportAction::handle( $which, $stream );
			$this->fail( 'Expected the request to be refused.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( (string) $status, $e->getMessage() );
		}
		rewind( $stream );
		$this->assertSame( '', stream_get_contents( $stream ) );
	}

	private function with_nonce(): void {
		$_REQUEST['_wpnonce'] = wp_create_nonce( ExportAction::ACTION );
	}

	/**
	 * Become a user with a role.
	 *
	 * @param string $role The role.
	 */
	private function act_as( string $role ): void {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		if ( 'shop_manager' === $role ) {
			get_userdata( $user )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		}
		wp_set_current_user( $user );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
