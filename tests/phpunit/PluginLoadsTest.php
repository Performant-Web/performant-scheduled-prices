<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use Performant\ScheduledPrices\Admin\ListScreen;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFSP_VERSION' ) );
		$this->assertTrue( defined( 'PERFSP_FILE' ) );
		$this->assertTrue( defined( 'PERFSP_DIR' ) );
		$this->assertFileExists( PERFSP_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFSP_FILE, false, false );
		$this->assertSame( $data['Version'], PERFSP_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFSP_VERSION . "\n", (string) file_get_contents( PERFSP_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfsp_loaded' ) );
	}

	public function test_without_woocommerce_only_our_own_parts_are_wired() {
		global $wp_filter;
		unset( $wp_filter['rest_api_init'], $wp_filter['perfsp_apply_change'], $wp_filter['admin_menu'] );

		Plugin::wire( false );

		$this->assertFalse( has_action( 'rest_api_init' ) );
		$this->assertFalse( has_action( 'perfsp_apply_change' ) );
		$this->assertNotFalse( has_action( 'admin_menu', array( ListScreen::class, 'register_unavailable_menu' ) ) );
		$this->assertFalse( has_action( 'admin_menu', array( ListScreen::class, 'register_menu' ) ) );
		$this->assertNotFalse( has_action( Installer::CLEANUP_HOOK ) );
	}
}
