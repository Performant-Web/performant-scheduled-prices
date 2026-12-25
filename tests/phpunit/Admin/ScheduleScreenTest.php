<?php
/**
 * Tests for the Schedule view.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Admin;

use Performant\ScheduledPrices\Admin\ListScreen;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Admin\ScheduleScreen (SPEC §9 component 12).
 */
class ScheduleScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		$user = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		get_userdata( $user )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $user );
		update_option( 'timezone_string', 'America/Toronto' );
	}

	public function tear_down() {
		$_GET = array();
		wp_dequeue_script( 'perfsp-schedule-screen' );
		wp_deregister_script( 'perfsp-schedule-screen' );
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_the_view_shows_the_store_zone() {
		$_GET = array( 'view' => 'schedule' );
		ob_start();
		ListScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Store time (America/Toronto)', $html );
		$this->assertStringContainsString( 'id="perfsp-search"', $html );
	}

	public function test_the_script_loads_on_the_schedule_view_only() {
		ListScreen::register_menu();
		$hook = (string) get_plugin_page_hookname( ListScreen::SLUG, 'woocommerce' );

		$_GET = array();
		ListScreen::enqueue( $hook );
		$this->assertFalse( wp_script_is( 'perfsp-schedule-screen', 'enqueued' ) );

		$_GET = array( 'view' => 'schedule' );
		ListScreen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfsp-schedule-screen', 'enqueued' ) );
		ListScreen::enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfsp-schedule-screen', 'enqueued' ) );
	}
}
