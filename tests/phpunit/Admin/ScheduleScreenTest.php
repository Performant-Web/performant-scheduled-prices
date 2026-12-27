<?php
/**
 * Tests for the Schedule view.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Admin;

use Performant\ScheduledPrices\Admin\ListScreen;
use Performant\ScheduledPrices\Admin\ScheduleScreen;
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

	public function test_the_term_search_field_and_its_label_render() {
		$_GET = array( 'view' => 'schedule' );
		ob_start();
		ListScreen::render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<label for="perfsp-term-search"[^>]*>Or choose a category or tag<\/label>/', $html );
		$this->assertStringContainsString( 'id="perfsp-term-search"', $html );
		$this->assertStringContainsString( 'id="perfsp-term-clear"', $html );
	}

	public function test_the_file_input_renders_with_label_accept_and_help() {
		$_GET = array( 'view' => 'schedule' );
		ob_start();
		ListScreen::render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<label for="perfsp-import-file"[^>]*>Or import a CSV file<\/label>/', $html );
		$this->assertMatchesRegularExpression( '/<input type="file" id="perfsp-import-file" accept="\.csv,text\/csv"/', $html );
		$this->assertStringContainsString( 'Columns: product (an id or a SKU), new_price, and run_at (YYYY-MM-DD HH:MM, store time) if a row has its own time. Up to 200 rows and 1 MB.', $html );
		$this->assertStringContainsString( 'id="perfsp-import-clear"', $html );
	}

	public function test_the_script_gets_the_import_messages() {
		ScheduleScreen::enqueue();
		$inline = implode( "\n", (array) wp_scripts()->get_data( 'perfsp-schedule-screen', 'before' ) );
		$this->assertStringContainsString( '%s, read when you press Preview', $inline );
		$this->assertStringContainsString( 'Not imported:', $inline );
		$this->assertStringContainsString( 'Line %1$s, %2$s: %3$s', $inline );
	}

	public function test_the_rule_select_offers_five_choices_with_labels() {
		$_GET = array( 'view' => 'schedule' );
		ob_start();
		ListScreen::render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<select id="perfsp-rule-type"[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<label for="perfsp-rule-type"[^>]*>/', $html );
		preg_match( '/<select id="perfsp-rule-type".*?<\/select>/s', $html, $select );
		$this->assertSame( 5, substr_count( $select[0] ?? '', '<option' ) );
		foreach ( array( 'raise_percent', 'lower_percent', 'raise_amount', 'lower_amount' ) as $type ) {
			$this->assertStringContainsString( 'value="' . $type . '"', $select[0] ?? '' );
		}
		$this->assertStringContainsString( 'id="perfsp-rule-value"', $html );
		$this->assertMatchesRegularExpression( '/<label for="perfsp-rule-value"[^>]*>By<\/label>/', $html );
	}

	public function test_the_script_gets_the_rule_labels() {
		ScheduleScreen::enqueue();
		$inline = implode( "\n", (array) wp_scripts()->get_data( 'perfsp-schedule-screen', 'before' ) );
		$this->assertStringContainsString( 'Raise by %s %', $inline );
		$this->assertStringContainsString( 'Lower by %s %', $inline );
		$this->assertStringContainsString( 'Raise by %s', $inline );
		$this->assertStringContainsString( 'Lower by %s', $inline );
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
