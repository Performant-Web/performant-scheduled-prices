=== Performant Scheduled Prices for WooCommerce ===
Contributors: performantweb
Tags: schedule price change, woocommerce, price increase, future price, bulk price
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Requires Plugins: woocommerce
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Load new WooCommerce regular prices ahead of time and have them go live on a date and time, with a preview and an undo.

== Description ==

Performant Scheduled Prices for WooCommerce is in development and not yet released.

Schedule price change for WooCommerce products ahead of time. Pick the products, enter each new regular price and choose the date and time, in your store's time zone. Use it for a supplier price increase, or to load a future price before it is due.

Simple, external and variation products are supported. Before anything is saved, a preview lists each product with its old and new price and the date and time. Nothing is stored until you confirm.

WooCommerce's scheduler applies each change once, when it is due. If the scheduler runs late, the change applies on its next run. If the regular price was edited by hand after you scheduled a change, that change is skipped and you are told why.

Undo, from the log, puts back the old regular price, as long as the applied price is still the one the plugin wrote.

WooCommerce → Scheduled Prices has two tabs. Pending lists the changes waiting to apply, in due-time order, with Cancel for each. Log has one row per change: the old and new price, when it was due and when it ran, who scheduled it and the outcome. Settled log rows are removed after the number of days you set on the Log tab (365 by default). The log also keeps at most 10,000 settled rows, so the oldest go first when there are more. Pending changes are never removed.

Several changes can be scheduled for one product, each later than the one before it. Raise or lower a price by a percentage or an amount, shown as old → new before anything is saved. Pick a whole category or tag, up to 200 rows. Import a CSV file into the same preview, or export the Pending list or the Log as CSV.

What it does not do:

* It does not touch sale prices or schedule sales. WooCommerce runs those.
* It changes only the regular price. It does not change a product's type, stock, title or any other field.
* It does not save a change that is not later than the one before it for the same product.
* It sends no email when a change is applied.
* It does not keep an EU Omnibus price history.

== External services ==

This plugin makes no outside requests. It sends nothing off your site, and it has no telemetry. The Copy diagnostics text is shown on your screen and is sent only if you paste it yourself.

== Privacy ==

When a store manager schedules a price change, the plugin stores their WordPress user ID with the change so the Log can show who scheduled it. It stores nothing about shoppers. Tools → Export Personal Data lists the changes a user scheduled. Tools → Erase Personal Data removes the user ID from those changes; the Log keeps the rows and shows "Deleted user". The plugin suggests privacy-policy text for this under Settings → Privacy.

== Frequently Asked Questions ==

= Will my page cache show the new price? =

The plugin saves each price through WooCommerce, so WooCommerce's own product caches are cleared and the hooks other plugins listen to on a product save run. The plugin does not purge page caches, a CDN or your host's cache. Purge those yourself, or from code: the `perfsp_price_applied` action runs after each price is written, with the product id, the old price and the new price.

`add_action( 'perfsp_price_applied', function ( $product_id, $old, $new ) {
	// Purge your page cache for $product_id here.
}, 10, 3 );`

= Does it change my sale prices? =

No. The plugin changes only the regular price. A sale price stays as it is, and WooCommerce still ends the sale on its own dates. The preview marks a product that is on sale with "On sale: the sale price stays as it is." If the new regular price is not higher than the sale price, the change is not saved and the Schedule screen shows "The sale price would be higher than this price". If that happens when the change is due, the change is skipped with the same message. Enter a higher price, or change the sale price in WooCommerce first.

= What happens if I deactivate the plugin? =

Deactivating keeps all data and removes the nightly clean-up event. Pending changes do not apply while the plugin is off. When you reactivate it, changes that came due in the meantime apply on the next scheduler run, unless you cancel them first, and the Pending tab marks them as overdue. Deleting the plugin removes the changes table, its settings and the scheduled actions, unless you ticked "Keep the log and settings when the plugin is deleted".

= Price was edited after scheduling (now 11.00, expected 10.00) =

The regular price was changed by someone else, such as by hand or with a bulk editor, after you confirmed the change. The change was skipped and nothing was written. Check the product's price. If you still want the change, schedule it again.

= Product no longer exists =

The product or variation was deleted or moved to the trash before its change was due, so there was nothing to write. The change was skipped. Restore the product if you need it, and schedule the change again.

= Choose a time after the change already waiting (1 Feb 2027, 09:00). =

The product or variation already has a change waiting, and a later change must come after it. Pick a time after the one named, or cancel the waiting change on the Pending tab.

= Choose a time in the future. =

The date and time you chose, in your store's time zone, is now or in the past. Choose a later time.

= The price changed since (now 12.50). =

You pressed Undo, but the regular price is no longer the price the plugin applied. Undo is refused and nothing is written. Leave the price as it is, or edit it in WooCommerce if you want a different one.

= Can I schedule several price changes for one product? =

Yes. Each later change must be due after the one before it. A later change is skipped if the one before it did not apply, and the Log says "The change before it did not apply". To cancel a change in the middle of a chain, cancel the later ones first.

= What does the CSV import read? =

The file needs the columns `product` and `new_price`, and may have `run_at`. `product` is a product or variation id or a SKU. `new_price` is the new regular price. `run_at` is the due time as `YYYY-MM-DD HH:MM`, in your store's time zone, and may be left blank. Columns can be separated by commas or semicolons. A file can be up to 1 MB and up to 200 rows. The file is read once, to build the preview, and is not kept.

= What is in the CSV export? =

The Pending export has the columns `product_id`, `product`, `old_price`, `new_price`, `run_at`, `run_at_utc` and `status`. The Log export adds `ran_at`, `ran_at_utc` and `reason`. The export never includes who scheduled a change. A cell that starts with `=`, `+`, `-` or `@` gets a leading `'`, so a spreadsheet shows it as text and does not run it as a formula.

= Overdue: runs on the next scheduler tick. =

The change is due, but the scheduler has not run since then. It applies on the next run. WP-Cron runs when someone visits the site, so a quiet site can run late. A server cron job that runs WP-Cron keeps changes on time. Check that one of these runs.

= Needs a look =

A change was left in the middle of being applied, for example because the server stopped during the run. The plugin never applies such a change again on its own. Check the product's regular price and its row in the Log. If the price is not what you expect, edit it in WooCommerce, then schedule a change if you still want one.

= WooCommerce's scheduler isn't available, so nothing was saved. Check that WooCommerce is active. =

The scheduler comes with WooCommerce, and the plugin cannot save a change without it. Activate WooCommerce, then try again.

= Another batch is being saved. Try again in a moment. =

Another save of a schedule is running at the same time, so this one was not saved. Wait a moment, then press Confirm again.

== Changelog ==

= 0.2.0 =
* In development.
* Several price changes for one product, each due later than the one before; a later change is skipped if the one before it did not apply.
* Schedule screen: change prices by a percentage or an amount, shown as old → new in the preview.
* Schedule screen: choose a whole category or tag, up to 200 rows, and untick any row before confirming.
* CSV import into the same preview, with an optional due time per row; files up to 1 MB and 200 rows.
* CSV export of the Pending list and the Log, with a leading apostrophe on cells a spreadsheet could read as a formula.

= 0.1.0 =
* In development.
* Scheduling: a product that already has a change waiting can take a later one; the later change must come after it, and its old price is the earlier change's new price.
* Schedule screen: after a stale preview, the re-shown prices are kept, so the next Confirm can save them instead of being refused again.
* Copy diagnostics: a button on the Pending tab and a Site Health → Info section give support details (versions, settings, scheduler state, recent changes). Nothing personal is included and nothing is sent.
* After a scheduled price is written, WooCommerce's product transients are cleared for the product and its parent, and the perfsp_price_applied action fires.
* Activation creates the changes table and the nightly clean-up event, on every site of a network; deactivation removes the event and keeps all data.
* Deleting the plugin removes the changes table, its options, the nightly event and its scheduled actions on every site, unless that site's "keep" setting is on. Product prices are never changed.
* Privacy: Tools → Export Personal Data lists the price changes a user scheduled; Erase Personal Data removes their user id from those changes and keeps the log. The plugin suggests privacy-policy text.
* WooCommerce → Scheduled Prices: Pending and Log tabs with Cancel and Undo, a notice for changes skipped in the last 7 days, and the log retention and keep-data settings.
