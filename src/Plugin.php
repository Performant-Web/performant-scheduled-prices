<?php
/**
 * Plugin entry point.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices;

use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Lifecycle\Installer;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		// Hooks only: nothing here reads an option or queries on a front-end page (Must never 6).
		add_action( 'admin_init', array( Installer::class, 'maybe_upgrade' ) );
		if ( is_multisite() ) {
			// After core has set the new site up.
			add_action( 'wp_initialize_site', array( Installer::class, 'initialize_site' ), 200 );
			add_filter( 'wpmu_drop_tables', array( Installer::class, 'drop_site_table' ), 10, 2 );
		}

		// Action Scheduler ignores the return value, which the tests use.
		// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar
		// @phpstan-ignore-next-line
		add_action( 'perfsp_apply_change', array( Applier::class, 'run' ), 10, 1 );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfsp_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFSP_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFSP_FILE, true );
		}
	}
}
