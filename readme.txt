=== Performant Scheduled Prices for WooCommerce ===
Tags: schedule price change, woocommerce, price increase, future price, bulk price
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Load new WooCommerce regular prices ahead of time and have them go live on a date and time, with a preview and an undo.

== Description ==

Performant Scheduled Prices for WooCommerce is in development and not yet released.

== Frequently Asked Questions ==

= Will my page cache show the new price? =

The plugin saves each price through WooCommerce, so WooCommerce's own product caches are cleared and the hooks other plugins listen to on a product save run. The plugin does not purge page caches, a CDN or your host's cache. Purge those yourself, or from code: the `perfsp_price_applied` action runs after each price is written, with the product id, the old price and the new price.

`add_action( 'perfsp_price_applied', function ( $product_id, $old, $new ) {
	// Purge your page cache for $product_id here.
}, 10, 3 );`

== Changelog ==

= 0.1.0 =
* In development.
* Schedule screen: after a stale preview, the re-shown prices are kept, so the next Confirm can save them instead of being refused again.
* Copy diagnostics: a button on the Pending tab and a Site Health → Info section give support details (versions, settings, scheduler state, recent changes). Nothing personal is included and nothing is sent.
* After a scheduled price is written, WooCommerce's product transients are cleared for the product and its parent, and the perfsp_price_applied action fires.
* Activation creates the changes table and the nightly clean-up event, on every site of a network; deactivation removes the event and keeps all data.
* Deleting the plugin removes the changes table, its options, the nightly event and its scheduled actions on every site, unless that site's "keep" setting is on. Product prices are never changed.
* Privacy: Tools → Export Personal Data lists the price changes a user scheduled; Erase Personal Data removes their user id from those changes and keeps the log. The plugin suggests privacy-policy text.
* WooCommerce → Scheduled Prices: Pending and Log tabs with Cancel and Undo, a notice for changes skipped in the last 7 days, and the log retention and keep-data settings.
