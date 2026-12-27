<?php
/**
 * Plugin entry point.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices;

use Performant\ScheduledPrices\Admin\Diagnostics;
use Performant\ScheduledPrices\Admin\ExportAction;
use Performant\ScheduledPrices\Admin\ListScreen;
use Performant\ScheduledPrices\Admin\LogSettings;
use Performant\ScheduledPrices\Change\Applier;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Privacy\Tools;
use Performant\ScheduledPrices\Rest\Routes;
use Performant\ScheduledPrices\Store\Retention;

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

		self::wire( self::woocommerce_active() );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfsp_loaded' );
	}

	/**
	 * Whether WooCommerce is loaded. Every plugin is loaded by plugins_loaded, so the check is reliable here.
	 */
	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce', false );
	}

	/**
	 * Hook the components. Without WooCommerce only our own parts and the "changes are waiting" screen are wired:
	 * no REST route, no apply action, no wc_* or as_* call is reachable (SPEC §12, §14).
	 *
	 * @param bool $woocommerce Whether WooCommerce is loaded.
	 */
	public static function wire( bool $woocommerce ): void {
		if ( ! $woocommerce ) {
			add_action( 'admin_menu', array( ListScreen::class, 'register_unavailable_menu' ) );
			add_action( Installer::CLEANUP_HOOK, array( Retention::class, 'on_cleanup' ) );
			add_filter( 'wp_privacy_personal_data_exporters', array( Tools::class, 'register_exporter' ) );
			add_filter( 'wp_privacy_personal_data_erasers', array( Tools::class, 'register_eraser' ) );
			add_action( 'admin_init', array( Tools::class, 'add_policy_content' ) );
			return;
		}

		add_action( 'admin_menu', array( ListScreen::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( ListScreen::class, 'enqueue' ) );
		// Site Health → Info only; the filter runs in the admin, never on a front-end page (Must never 6).
		add_filter( 'debug_information', array( Diagnostics::class, 'site_health' ) );
		add_action( 'admin_post_' . LogSettings::ACTION, array( LogSettings::class, 'handle' ) );
		add_action( 'admin_post_' . ExportAction::ACTION, array( ExportAction::class, 'run' ) );

		add_action( 'perfsp_apply_change', array( Applier::class, 'on_action' ), 10, 1 );

		// Fires on REST requests only: no front-end cost (Must never 6).
		add_action( 'rest_api_init', array( Routes::class, 'register' ) );

		add_action( Installer::CLEANUP_HOOK, array( Retention::class, 'on_cleanup' ) );

		// The privacy tools run only from Tools → Export/Erase Personal Data and admin_init (Must never 6).
		add_filter( 'wp_privacy_personal_data_exporters', array( Tools::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Tools::class, 'register_eraser' ) );
		add_action( 'admin_init', array( Tools::class, 'add_policy_content' ) );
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
