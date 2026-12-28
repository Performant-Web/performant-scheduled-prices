<?php
/**
 * Plugin Name:       Performant Scheduled Prices for WooCommerce
 * Description:       Load new WooCommerce regular prices ahead of time and have them go live on a date and time, with a preview and an undo.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.4.1
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-scheduled-prices-for-woocommerce
 *
 * @package Performant\ScheduledPrices
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFSP_VERSION', '0.1.0' );
define( 'PERFSP_FILE', __FILE__ );
define( 'PERFSP_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\ScheduledPrices\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\ScheduledPrices\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\ScheduledPrices\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( 'Performant\\ScheduledPrices\\Lifecycle\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Performant\\ScheduledPrices\\Lifecycle\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\ScheduledPrices\Plugin::class, 'boot' ) );
