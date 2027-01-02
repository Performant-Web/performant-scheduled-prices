<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\ScheduledPrices
 */

$perfsp_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perfsp_tests_dir ) {
	$perfsp_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perfsp_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perfsp_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perfsp_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/accessible.php';

// WooCommerce, when the site has it (bin/dev up with WOOCOMMERCE=on); its tests skip without it.
$perfsp_woocommerce = dirname( __DIR__, 3 ) . '/woocommerce/woocommerce.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $perfsp_woocommerce ) {
		if ( file_exists( $perfsp_woocommerce ) ) {
			require $perfsp_woocommerce;
		}
		require dirname( __DIR__, 2 ) . '/performant-scheduled-prices-for-woocommerce.php';
	}
);

// WooCommerce's tables in the test database, as its own test suite creates them.
tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			// Headers are already sent in a test run: no session cookie at logout.
			add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		}
	}
);

// Log every query, so ApplierTest can count the ones our code makes (SPEC §10). Set here, before the
// suite starts: it stays on for the whole PHPUnit process, and the log is cleared per run in the test.
if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own constant.
}

require $perfsp_tests_dir . '/includes/bootstrap.php';

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';

// The lab's product factory (SPEC §12).
require_once __DIR__ . '/Lab/Products.php';
