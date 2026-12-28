# SPEC: Performant Scheduled Prices for WooCommerce

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-scheduled-prices-for-woocommerce` (free on WordPress.org when checked 2026-12-25; `performant-scheduled-prices` also free; recheck before submission) |
| Status | approved 2026-12-25 |
| Category | store-operations |
| Last updated | 2026-12-28 (release gate: readme, rollback note; v0.2 added 2026-12-26) |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`); WooCommerce: the floor in that file |
| Research | factory `research/performant-scheduled-prices.md` (figures of 2026-12-25) |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfsp_` (options, hooks, table); REST `performant-scheduled-prices/v1`; namespace `Performant\ScheduledPrices` |

## 1. One-liner

Load new WooCommerce regular prices ahead of time and have them go live on a date and time, with a preview and an undo.

## 2. The problem and who has it

A store owner gets a supplier price increase that starts on a set date. WooCommerce schedules only sale prices (from and to dates), so the owner either edits every product at midnight or keeps a spreadsheet and risks a wrong price for a day.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Shop owner or manager of a store with supplier price lists | Enter next month's prices now and have them apply on the day | The price changes once, at the right time, and a list shows what is waiting |
| Owner who made a mistake | Put the old prices back | One press from the log restores them, or says why it can't |

## 3. Evidence: the pains we fix

Demand is not measured (§15, 1): no forum threads were counted. The pains below come from how WooCommerce works and from the research file, not from quoted complaints.

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | WooCommerce core schedules sale prices only, not a change to the regular price | WooCommerce product data docs (§16); to verify in the current version (§15, 2) | A new regular price per product or variation with a start date and time (F1) |
| P2 | A price change for many products is applied blind | Research file | A preview of old → new before anything is saved (F2) |
| P3 | A scheduled price can overwrite a price someone edited by hand later | Research file | The old value is checked at apply time; a changed price is skipped with a notice (F4) |
| P4 | A mistake is slow to put right | Research file | An undo from each log row (F6) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Scheduled Sales, Discounts and Omnibus Price History](https://wordpress.org/plugins/multiple-sale-prices-scheduler/) | 100+ | 2026-12-12 | 5.0/5 (9) | Several scheduled sale prices per product with live preview, price increases, campaigns by category, CSV import and export, activity log, Omnibus history | Built around sale prices; its page does not say it changes the regular price, previews a batch of old → new, checks for a hand edit, or has an undo (page read 2026-12-25; its plugin was not installed) |
| [WC Price History](https://wordpress.org/plugins/wc-price-history/) | 5,000+ | 2026-10-30 | 5.0/5 (27) | Records price history | Records; does not schedule |
| [BEAR Bulk Editor](https://wordpress.org/plugins/woo-bulk-editor/) | 30,000+ | 2026-12-04 | 4.7/5 (228) | Edits prices now in bulk | Whether it schedules was not read |
| [ELEX Bulk Edit Products, Prices](https://wordpress.org/plugins/elex-bulk-edit-products-prices-attributes-for-woocommerce-basic/) | 4,000+ | 2026-12-09 | 3.7/5 (25) | Edits prices now in bulk | Whether it schedules was not read |

**Our angle in one sentence:** a scheduled change to the regular price that is previewed before it is saved, never applied twice, never overwrites a hand edit, and can be undone.

**Parity with the closest competitor's free version** (page read 2026-12-25):

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Scheduled price per product, to the minute | v0.1, for the regular price | F1 |
| Simple and variable products, per variation | v0.1 | F1 |
| Live price preview | v0.1, as an old → new list | F2 |
| Price increases as well as discounts | v0.1 (a change goes up or down) | F1 |
| Several scheduled prices per product | later; v0.1 allows one pending change per product | F1 |
| Fixed price, percentage or fixed-amount rules | later; v0.1 enters a fixed new price | §7 |
| Minimum and maximum final price | not doing | §7 |
| Campaigns by category or tag | later | §7 |
| CSV import and export | later | §7 |
| EU Omnibus prior price and 13-month history | not doing in v0.1 (a legal question, §15, 3) | §7 |
| Overlap priority settings | not doing (one pending change per product) | §7 |
| Activity log with retention | v0.1 | F5, F7 |
| Automatic start and end of sales | not doing: we change the regular price, not sales | §7 |
| Expiry and activation notifications | later | §7 |
| Dashboard widget | not doing (design-guidance 6) | §7 |
| Command Palette integration | not doing | §7 |
| HPOS compatibility | v0.1 | §11 |

**Parity, v0.2.** Each row marked *later* above becomes a feature in v0.2, except where noted:

| Their free version | Ours in **v0.2** | Where |
| --- | --- | --- |
| Several scheduled prices per product | **v0.2**, as a chain in time order | F10 |
| Fixed price, percentage or fixed-amount rules | **v0.2**: percentage and fixed amount, up or down, turned into a fixed new price in the preview | F11 |
| Campaigns by category or tag | **v0.2**, for the regular price | F12 |
| CSV import and export | **v0.2**: import a file into the same preview; export the pending list and the log | F13, F14 |
| Expiry and activation notifications | **not written in v0.2**: an email leaves the site; Mike decides (see the pull request) | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | scheduled prices for WooCommerce |
| Tags (up to 5) | schedule price change, woocommerce, price increase, future price, bulk price |
| Other phrases for the readme | schedule price change woocommerce; future price; supplier price increase |

How these were chosen: the phrases the research file expects people to search. Search volumes were not measured (§15, 4).

## 6. Must never

1. Apply one change twice, however often cron runs, however late, and however many processes run at once.
2. Save a bulk batch without showing its preview first and receiving the owner's confirmation.
3. Overwrite a regular price that differs from the price the owner saw when scheduling it. The change is skipped and the owner is told.
4. Touch a sale price, or change a product's type, stock, title or any field other than the regular price.
5. Write prices by raw SQL or direct meta writes. All writes go through WooCommerce's product objects.
6. Add queries or code to a front-end page load.
7. Send data anywhere or make an outside request.
8. Undo a change whose applied price has since been edited.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Schedule a new regular price for simple, external and variation products, with a date and time in store time | yes |
| One pending change per product or variation | yes |
| A batch: several products with the same date and time, one preview, one confirmation | yes |
| Pending-changes list (product, old → new, when, cancel) | yes |
| Preview of old → new, with warnings (§8 F2) | yes |
| Apply through Action Scheduler; a late run applies on the next tick | yes |
| Skip with a notice when the price was edited by hand, the product is gone or the type changed | yes |
| Log with one row per change and an undo | yes |
| Retention of old log rows | yes |
| Privacy: an exporter and eraser for the scheduler's user id, and suggested policy text, §13 | yes |

**Not doing (v1), and why:** sale prices and sale schedules (core does them); percentage or rule-based changes; CSV import; category batches; email on apply; EU Omnibus price history (a legal question, not a feature of v0.1); price fields on the product edit screen (one screen is smaller); several pending changes per product; a dashboard widget or any notice outside our screen.

**Scope, v0.2** (every line is marked **v0.2**; the v0.1 table and text above stand as written):

| Capability | In v0.2 |
| --- | --- |
| **v0.2** Several pending changes per product or variation, each later than the one before (F10) | yes |
| **v0.2** Percentage and fixed-amount rules, up or down, previewed as old → new (F11) | yes |
| **v0.2** A batch chosen by product category or tag (F12) | yes |
| **v0.2** CSV import of a batch into the same preview (F13) | yes |
| **v0.2** CSV export of the pending list and of the log, without user ids (F14) | yes |
| **v0.2** Notifications by email on apply or skip | no: off-site data; a decision for Mike |
| **v0.2** Minimum and maximum final price; overlap priority; EU Omnibus history; sales; dashboard widget | still not doing, for the reasons above |

Everything in v0.2 follows §6 Must never. Rules, campaigns and imports only fill the rows of the preview; the preview, the confirmation and the apply path are the ones of F2 and F3.

## 8. User flows and acceptance criteria

1. **F1. Schedule a change.** Scheduling screen → add products and a new price for each → choose a date and time → Preview.
   - [ ] Given a simple product with regular price 10.00, when the owner enters 12.00 and a time in the future, then the preview lists it and nothing is saved yet.
   - [ ] Given a variable product, when the owner searches it, then only its variations are offered, each with its own price.
   - [ ] Given a time in the past, when the owner previews, then it is refused: "Choose a time in the future."
   - [ ] Given a price that is empty, negative or not a number, then it is refused with the reason and the row is not saved.
   - [ ] Given a product or variation that already has a pending change, then it is refused: "Already has a change waiting. Cancel it first."
   - [ ] Given a grouped product or a variable parent, then it is not offered.
   - [ ] Given a price lower than the current one, then it is accepted (a change goes up or down).

2. **F2. Preview and confirm.**
   - [ ] Given a batch of 14 products, when the owner presses Preview, then the list shows each product, old price, new price and the date and time in store time with its UTC offset, and a count ("14 products change on 3 Jan 2027, 09:00").
   - [ ] Given any batch, including a batch of one, then nothing is stored until the owner presses Confirm.
   - [ ] Given a product with a sale price, then its row carries a warning "On sale: the sale price stays as it is."
   - [ ] Given a new regular price that is not higher than the product's sale price, then its row shows "The sale price would be higher than this price" and the row is not saved on Confirm.
   - [ ] Given a time that does not exist (the hour skipped when clocks go forward), then the preview refuses it and names the nearest valid time. Given a time that occurs twice (clocks go back), then the preview uses the first and shows the UTC offset.
   - [ ] Given a stale preview (the price changed between Preview and Confirm), then Confirm re-reads the prices and shows the preview again, with the change marked.

3. **F3. Apply.** At the time, the change is applied by Action Scheduler.
   - [ ] Given a pending change at its time, when the action runs, then the regular price becomes the new price through the product object, the row becomes `applied`, and the old and new prices are in the log row.
   - [ ] Given the action runs one hour late, then it applies once on that run, and the log row records both the due and the actual time.
   - [ ] Given two runs at the same moment (two processes), then one applies and the other finds the row already claimed and does nothing.
   - [ ] Given the action is run a second time for an applied row, then nothing changes.
   - [ ] Given a variation, then the parent's price range is refreshed by WooCommerce's own product save.
   - [ ] Given a simple product without a sale price, then the product's active price equals the new regular price after the run.
   - [ ] Given a product with a sale price that stays lower than the new regular price, then the sale price and the active price are unchanged and the regular price is the new one.

4. **F4. Skip with a notice.**
   - [ ] Given the regular price at apply time differs from the old price recorded when the change was confirmed, then nothing is written, the row becomes `skipped` with the reason "Price was edited after scheduling (now 11.00, expected 10.00)", and the notice shows on our screen.
   - [ ] Given the product was deleted or trashed, then the row is `skipped` with "Product no longer exists".
   - [ ] Given the product's type changed to one we don't support, then the row is `skipped` with that reason.
   - [ ] Given the new regular price is not above an existing sale price at apply time, then the row is `skipped` with that reason.
   - [ ] Given a skipped row, then the owner can schedule a new change for the product.

5. **F5. Pending list and cancel.**
   - [ ] Given pending changes, then the list shows product, old → new, due time in store time, and Cancel; sorted by due time.
   - [ ] Given Cancel, then the row becomes `cancelled`, its action is unscheduled, and nothing is applied.
   - [ ] Given no pending changes, then the screen says so and offers Schedule.
   - [ ] Given a change whose due time has passed and has not run, then the list marks it "Overdue: runs on the next scheduler tick."
   - [ ] Given a user without `manage_woocommerce`, or a request without a nonce, then every action is refused with 403.

6. **F6. Undo.**
   - [ ] Given an applied row whose product price still equals the applied new price, when the owner presses Undo and confirms, then the old regular price is restored through the product object and the row becomes `undone`.
   - [ ] Given the price differs from the applied price, then Undo is refused: "The price changed since (now 12.50)." and nothing is written.
   - [ ] Given an `undone` row, then Undo is not offered again.
   - [ ] Given a skipped or cancelled row, then Undo is not offered.

7. **F7. Log and retention.**
   - [ ] Given any outcome, then the log shows one row per change: product, old, new, due time, run time, who scheduled it, status and reason.
   - [ ] Given the log holds more than the cap or rows older than the retention, then the nightly clean-up removes the oldest settled rows (applied, skipped, cancelled, undone) and never a pending row.
   - [ ] Given a deleted product, then its rows stay and show the saved product name.

8. **F8. Time zone change.**
   - [ ] Given the store's time zone setting changes after scheduling, then each pending change keeps its stored UTC time and the list shows it in the new zone.

9. **F9. Uninstall.**
   - [ ] Given "Keep the log and settings when the plugin is deleted" unticked, when the plugin is deleted, then pending actions, the table and options are removed; ticked, they stay. Deactivating removes nothing; pending changes wait (§14).

### v0.2 features

10. **F10. Several pending changes per product (v0.2).** From v0.2 this replaces the single refusal "Already has a change waiting. Cancel it first." of F1; every other F1 line stands. The changes of one product form a chain in time order. The old price recorded for a later change is the new price of the one before it.
   - [ ] Given a product with a pending change to 12.00 on 1 Feb, when the owner schedules 14.00 on 1 Mar, then the preview shows 12.00 → 14.00 and Confirm stores it.
   - [ ] Given a time equal to or before the product's last pending change, then it is refused: "Choose a time after the change already waiting (1 Feb 2027, 09:00)."
   - [ ] Given the earlier change is applied, then the later one applies when due, because the price now equals its recorded old price.
   - [ ] Given the earlier change was skipped (a hand edit, a deleted product), then the later one is skipped with "The change before it did not apply" and the owner is told on our screen.
   - [ ] Given Cancel on a change that has later pending changes, then it is refused: "Cancel the later changes first." and nothing changes.
   - [ ] Given Undo on an applied change while a later one is applied, then Undo is refused as in F6 (the price differs).
   - [ ] Given a user without `manage_woocommerce`, or no nonce, then it is refused with 403 as in F5. Empty and error states are those of F1 and F5.

11. **F11. Rules: percentage and fixed amount (v0.2).** On the schedule screen, a row may take a rule instead of a typed price: "raise by %", "lower by %", "raise by amount", "lower by amount".
   - [ ] Given a regular price of 10.00 and "raise by 10 %", then the preview shows 10.00 → 11.00; the stored change holds the fixed new price 11.00 and the rule is not stored.
   - [ ] Given a result with more decimals than the store's price decimals, then it is rounded to the store's price decimals with WooCommerce's rounding, and the preview shows the rounded price.
   - [ ] Given one rule applied to a batch, then each row is calculated from its own price (for a product with a pending change, from the price that change leaves), and each row can be edited by hand in the preview.
   - [ ] Given a result of zero or less, or a rule value that is empty, negative or not a number, then the row is refused with the reason and not saved.
   - [ ] Given a result not above the sale price, then the row carries the warning of F2 and is not saved on Confirm.
   - [ ] Given a stale preview, then Confirm recalculates from the current prices and shows the preview again, as in F2.
   - [ ] Given no permission or no nonce, then 403. Error state: the REST error text and a retry (§9).

12. **F12. Batch by category or tag (v0.2).** The owner picks a product category or tag, a rule or a price, and a date and time; the plugin fills the preview with the matching products.
   - [ ] Given a category of 14 simple products, then the preview lists the 14 with old → new; products can be unticked before Confirm; nothing is stored until Confirm.
   - [ ] Given a category that holds a variable product, then its variations are listed (a variable parent is not offered, as in F1).
   - [ ] Given a category that holds grouped products, drafts, trashed products, or types we don't support, then they are left out and the preview says how many and why.
   - [ ] Given a product that already has a pending change later than the chosen time, then its row is refused as in F10.
   - [ ] Given more than 200 matching rows, then none are listed and the screen says "This category has 340 products. Choose a smaller group or tag (limit 200)."
   - [ ] Given a category with no products, then the screen says so and nothing is previewed.
   - [ ] Given no permission or no nonce, then 403.

13. **F13. CSV import (v0.2).** The owner uploads a `.csv` file; its rows fill the same preview. Columns: `product` (an id or a SKU), `new_price`, and an optional `run_at` (store time, `YYYY-MM-DD HH:MM`); the screen's date and time apply to a row without `run_at`.
   - [ ] Given a file of 14 valid rows, then the preview lists them as in F2 and nothing is stored until Confirm; the file itself is not kept.
   - [ ] Given a row whose product is not found, whose price is invalid or whose time is in the past or does not exist, then that row is listed as refused with the reason and the others stay.
   - [ ] Given a SKU that matches no product or an id of a variable parent, then it is refused (F1).
   - [ ] Given a file over 1 MB, over 200 rows, without the `product` or `new_price` column, or that is not text, then the whole file is refused with the reason and nothing is previewed.
   - [ ] Given a comma or a semicolon as the separator, a byte order mark, or quoted fields, then the file reads correctly.
   - [ ] Given no permission or no nonce, then 403.

14. **F14. CSV export (v0.2).** Buttons on the Pending and Log tabs download the list as it is filtered.
   - [ ] Given pending changes, then the Pending export has one row each: product id, name, old, new, due time (store time and UTC), status.
   - [ ] Given the log, then the Log export adds run time and reason; it never holds `created_by` or any user.
   - [ ] Given a name or reason that starts with `=`, `+`, `-` or `@`, then the export prefixes it so a spreadsheet does not run it.
   - [ ] Given no rows, then the button is disabled and the screen says there is nothing to export.
   - [ ] Given no permission or no nonce, then 403 and no file.

## 9. Design

**Components** (thin plugin, fat core: C5 job runner, C6 event log and C3 admin UI kit come from the core and are not listed):

| # | Component | Job | Depends on |
| --- | --- | --- | --- |
| 1 | `Time\StoreTime` | Turns a store-time input into UTC; detects a skipped or repeated hour | none |
| 2 | `Change\Validator` | Checks a price, product type and one-pending-per-product | ChangeTable |
| 3 | `Change\Planner` | Builds the preview rows and warnings | Validator, StoreTime |
| 4 | `Change\Scheduler` | On Confirm: stores rows and schedules one Action Scheduler action per change | ChangeTable, C5 |
| 5 | `Change\Applier` | Claims a row, checks the old price, writes the new price through the product object | ChangeTable, WooCommerce |
| 6 | `Change\Claim` | Atomic `pending → applying` update so only one run applies | ChangeTable |
| 7 | `Change\Undoer` | Checks the price and restores the old one | ChangeTable, WooCommerce |
| 8 | `Change\Canceller` | Cancels a pending row and its action | ChangeTable, C5 |
| 9 | `Store\ChangeTable` | The table: insert, query, update by status | C6 conventions |
| 10 | `Store\Retention` | Nightly clean-up of settled rows by age and cap | ChangeTable, C5 |
| 11 | `Cache\Refresher` | After a write, clears WooCommerce's product transients and fires `perfsp_price_applied` | WooCommerce |
| 12 | `Admin\ScheduleScreen` | Product search, price entry, date and time, preview, confirm | Planner, Scheduler |
| 13 | `Admin\ListScreen` (and `Admin\LogSettings`, the retention and keep-data form) | Pending and log tabs, cancel, undo, notices for skipped rows | ChangeTable |
| 14 | `Rest\Routes` | Search, preview, confirm, cancel, undo, list, diagnostics (`Routes` registers and checks permission; `ScheduleController` does search, preview, confirm; `DiagnosticsController` serves `GET /diagnostics`, the text for Copy diagnostics) | all services |
| 15 | `Lifecycle\Installer` | Creates and upgrades the table; uninstall | ChangeTable |
| 16 | `Privacy\Tools` | Personal-data exporter and eraser for `created_by`, and the suggested privacy-policy text (§13) | ChangeTable |
| 17 | `Admin\Diagnostics` | The Copy diagnostics text: a button on the Pending tab that fetches it from the REST route on click, and a Site Health → Info section; no personal data, nothing sent | ChangeTable, Retention |

**Components added in v0.2** (numbering continues; none of the above is reworded):

| # | Component | Job | Depends on |
| --- | --- | --- | --- |
| 18 | `Change\RuleCalculator` (**v0.2**) | Turns a percentage or amount rule and a price into a fixed new price, rounded to the store's price decimals (F11) | none |
| 19 | `Change\CampaignResolver` (**v0.2**) | Lists the products and variations of a category or tag, leaves out unsupported ones, stops over 200 rows (F12) | WooCommerce |
| 20 | `Csv\Importer` (**v0.2**) | Reads an uploaded file with PHP's own CSV functions, validates it, returns preview rows; stores nothing and keeps no file (F13) | Planner |
| 21 | `Csv\Exporter` (**v0.2**) | Writes the pending list or the log as CSV with formula-safe cells and no user id (F14) | ChangeTable |
| 22 | `Admin\ExportAction` (**v0.2**) | The download route for F14: capability and nonce, then streams the file | Exporter |

Changed in v0.2 (behaviour only, in the existing components): `Change\Validator` allows a chain and checks its order (F10); `Change\Planner` takes a rule, a category or tag and an import, and bases a row on the price the product's last pending change leaves; `Change\Canceller` refuses a change that has later pending ones; `Change\Applier` skips a change whose predecessor did not apply (F10). `Admin\ScheduleScreen` gains the rule, category and file inputs; `Admin\ListScreen` gains the export buttons.

**v0.2 data.** No new table, column or option. A rule, category or import is turned into fixed new prices in the preview, so the stored row is the same as in v0.1. The chain is read from `old_price` and `run_at_gmt`; no new index is needed (the existing `product_id`, `status` index serves it).

**v0.2 routes.** Under the same namespace, all `manage_woocommerce` and a REST nonce: `GET /terms?search=` (up to 20 categories and tags), `POST /preview` accepts a rule, a term (`term: {taxonomy, id}` with `new_price` or `rule`; answers also `left_out: [{reason, count}]`) or a file (multipart) as well as typed rows. The export is one `admin-post.php` action, `perfsp_export`, with capability and nonce; it is listed in the security spec with the v0.1 routes.

**Data.** Table `{prefix}perfsp_changes`:

| Column | Notes |
| --- | --- |
| `id` | bigint, primary key |
| `product_id` | bigint (a variation's own id); indexed with `status` |
| `parent_id` | bigint, 0 for a simple product |
| `product_name` | varchar(200), copy kept for deleted products |
| `old_price` | varchar(32), the regular price when confirmed (empty string if none) |
| `new_price` | varchar(32) |
| `run_at_gmt` | datetime, due time; indexed |
| `store_tz` | varchar(64), the zone the owner typed it in (for display) |
| `status` | pending, applying, applied, skipped, cancelled, undone |
| `reason` | varchar(200), for a skip or a refusal |
| `applied_at_gmt` | datetime, null until run |
| `applied_old_price` | varchar(32), the price actually replaced |
| `batch_id` | varchar(32), the preview batch |
| `created_by` | bigint, the user |
| `created_gmt` | datetime |

Prices are stored and compared as the strings WooCommerce stores; we never round or reformat them. The number format of the owner's entry follows the store's decimal separator and goes through `wc_format_decimal`. A tax-inclusive store enters the price the way it enters it in the product edit field: this plugin changes the stored regular price and nothing else.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Changes and log | the table above | none | yes, unless "keep" ticked |
| `perfsp_retention_days` | option | 365 (a starting point; §15, 5) | yes, unless "keep" |
| `perfsp_keep_data` | option | off | yes, unless "keep" (provisional, #31) |
| `perfsp_db_version` | option | current | yes, unless "keep" |
| One action per pending change (group `perfsp`) | Action Scheduler | on confirm | yes, unless "keep": our actions of any status, their log lines and the group |
| Nightly clean-up | one scheduled event | on activation | yes, unless "keep" |

**How the apply stays safe.** A change is applied only when its row is moved from `pending` to `applying` by one `UPDATE … WHERE status = 'pending'` that reports one affected row. A run that gets zero rows does nothing. Then the Applier re-reads the product, compares the regular price with `old_price`, and writes with `set_regular_price` and `save`. The row ends `applied` or `skipped`. A row left in `applying` for more than a limit (a crash mid-run; §15, 6) is shown in the list as "Needs a look" and is never applied again automatically.

**Late cron.** The action is due at `run_at_gmt`. Action Scheduler runs overdue actions on its next tick, so a late run applies the change at that point. We do not backdate anything and do not run our own cron loop.

**Caches: what we clear and what is the host's job.** We write through the product object, so WooCommerce's own save runs, including its product transient clearing and the hooks other plugins listen to; we also call WooCommerce's product transient clear for the product and its parent. We do not purge page caches, CDNs, object caches of other plugins or a host's cache. We fire `perfsp_price_applied( $product_id, $old, $new )` so a site can purge its own cache. The readme says this plainly. Whether common cache plugins purge on a product save is not verified (§15, 7).

**Hooks and REST.** Action `perfsp_price_applied`; filter `perfsp_can_schedule` (a developer may block a product). Routes under `performant-scheduled-prices/v1`, all `manage_woocommerce` and a REST nonce: `GET /products`, `POST /preview`, `POST /batches`, `GET /changes`, `POST /changes/<id>/cancel`, `POST /changes/<id>/undo`.

**Admin UI.** One submenu, WooCommerce → Scheduled Prices, with two tabs: Pending and Log, and a Schedule button that opens the schedule screen. Native tables and WordPress components. Empty, loading and error states as in F5; a REST failure shows the error text and a retry. No settings page except the retention and keep-data boxes in a section of the Log tab. **WooCommerce missing:** only the Scheduled Prices page stays, at its usual URL with no parent menu, saying how many changes are waiting and that they apply after WooCommerce is active again; no REST route or apply action is wired.

**Component → flows map** (approved with the spec):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Time/*` | F1, F2, F8 | shop_manager, administrator |
| `src/Change/Validator*`, `src/Change/Planner*` | F1, F2 | shop_manager, administrator |
| `src/Change/Scheduler*`, `src/Change/Canceller*` | F2, F5 | shop_manager, administrator |
| `src/Change/Applier*`, `src/Change/Claim*`, `src/Cache/*` | F3, F4 | administrator (the run itself has no user) |
| `src/Change/Undoer*` | F6 | shop_manager, administrator |
| `src/Store/*`, `src/Lifecycle/*` | F7, F9 | administrator |
| `src/Admin/*`, `src/Rest/*` | F1, F2, F5, F6, F7 | shop_manager, administrator, customer (refused) |
| **v0.2** `src/Change/RuleCalculator*`, `src/Change/CampaignResolver*` | F11, F12 | shop_manager, administrator |
| **v0.2** `src/Csv/*`, `src/Admin/ExportAction*` | F13, F14 | shop_manager, administrator, customer (refused) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page and other admin pages (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| One apply (a background action) | at most 6 queries beyond WooCommerce's own product save (starting point to confirm) | a test on the action |
| Our list screen | at most 6 queries and 300 ms on 10,000 rows | PHPUnit and the nightly fixture |
| A batch confirm | 200 rows per request (starting point to confirm) | a test with 200 rows |
| Clean-up | 500 rows per batch, 20 seconds per batch | a test with 10,000 rows |
| **v0.2** Preview of a category, tag or file | 200 rows per request and at most 10 queries beyond the product reads (starting point to confirm) | a test with 200 rows |
| **v0.2** Import file | 1 MB and 200 rows; read once, never stored | a test at the limits |
| **v0.2** Export | streamed in pages of 500 rows; at most 2 queries per page | a test with 10,000 rows |
| **v0.2** Front-end page and other admin pages | still +0 queries and 0 bytes: nothing in v0.2 runs on a page load | the `zero-queries` test |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix; `Requires Plugins: woocommerce`.
- Runs alongside: Action Scheduler (ships with WooCommerce), bulk price editors (a hand or bulk edit after scheduling is caught by F4), caching plugins and a CDN (§9 Caches).
- Multisite: each site has its own table, actions and settings; no network screen.
- Block editor, classic editor, shortcodes, widgets: not used.
- WooCommerce: HPOS and block checkout do not matter (we change product prices); declare HPOS compatible. A cart that held 10.00 showed 12.00 after a scheduled apply, once reloaded from its session (WooCommerce 11.4.1; `Change\CartAcrossApplyTest`). Checkout was not tested. An order placed at 10.00 before the apply kept its line total of 10.00 (same test).
- A nightly job runs the suite against the newest WooCommerce.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F1 | PHPUnit `schedule` | a regular price change stores and applies at its time |
| P2, F2 | PHPUnit + Playwright `preview` | nothing is stored before Confirm; list matches |
| P3, F4 | PHPUnit `hand-edit` | a changed price is skipped with the reason |
| P4, F6 | PHPUnit + Playwright `undo` | restore, refuse after edit, once only |
| Must never 1, F3 | PHPUnit `apply-once` | a second and a concurrent run write nothing |
| Must never 2 | PHPUnit `no-save-without-confirm` | the batch route refuses a request without a confirmed preview |
| Must never 4 | PHPUnit `only-regular-price` | sale price, stock and type unchanged after apply |
| Must never 5 | PHPUnit `product-object` | no direct meta write (a spy on `update_post_meta`) |
| Must never 6 | PHPUnit `zero-queries` | +0 queries on a front-end page and another admin page |
| Must never 7 | PHPUnit `no-outside-calls` | no HTTP request |
| F2, F8 | PHPUnit `time-zones` | a skipped hour, a repeated hour, a zone change, a half-hour offset zone |
| F3 | PHPUnit `late-run` | an overdue action applies once on the next run |
| F5 | Playwright `pending-list` | list, cancel, overdue, empty, no-permission |
| F7 | PHPUnit `retention` | cap and age respected; pending never deleted |
| F9 | PHPUnit `uninstall` | removed or kept per box |
| Nightly | CI `woocommerce-latest` | schedule, apply and undo pass on the newest WooCommerce |
| **v0.2** F10 | PHPUnit `chain` | order enforced; later applies after earlier; later skipped when the earlier is skipped; cancel in the middle refused; the second run of either writes nothing |
| **v0.2** F11 | PHPUnit `rules` | percentage and amount, up and down; rounding to store decimals; zero or negative refused; nothing stored but the fixed price |
| **v0.2** F12 | PHPUnit + Playwright `campaign` | category and tag expansion, variations, left-out types, the 200 limit, nothing stored before Confirm |
| **v0.2** F13 | PHPUnit + Playwright `csv-import` | valid and refused rows, both separators, byte order mark, size and row limits, no file kept, nothing stored before Confirm |
| **v0.2** F14 | PHPUnit `csv-export` | columns, no user id, formula prefix, 403 without capability or nonce |
| **v0.2** Must never 2, 3, 8 | PHPUnit `v02-never` | a batch from a rule, term or file is refused without Confirm; a hand edit still skips a chained change; Undo after a later apply is refused |
| **v0.2** Must never 7 | PHPUnit `no-outside-calls` | still no HTTP request, with an import and an export run |

**v0.2 edge cases:** a chain of three where the middle is cancelled last; two changes for one product with the same time; a rule on a product with no regular price (refused); a category with a product in two categories (listed once); a file with duplicate products (the second row is refused as the same time, or chained if later); a file with formulas in a cell; a 200-row batch where one product was deleted after the preview.

Edge cases: a variation of a deleted parent; a variation whose parent is trashed; a product with no regular price; a price with a thousands separator or a comma decimal; a zero price; a very large batch; two administrators scheduling the same product at once; Action Scheduler tables missing; WooCommerce deactivated while rows are pending (the screen says so; nothing runs; §14); multisite.

## 13. Privacy, security and outside connections

- **External requests:** none. Never telemetry. Readme "External services": "This plugin makes no outside requests."
- **Personal data stored:** none apart from the id of the user who scheduled a change. The Log shows it to administrators and shop managers. It is a user id, not a name or an email. Provisionally (#40, reviewed at the release gate) it is treated as personal data: the exporter lists the changes a user scheduled (100 per page); the eraser sets `created_by` to 0 on their rows, 500 per call, and keeps the rows and prices so the log stays whole (the Log shows "Deleted user"). The plugin suggests privacy-policy text saying so.
- **Capability and nonce:** every screen and route needs `manage_woocommerce`; every write needs a nonce. Output escaped. Routes accept ids and numbers, never URLs or code.
- **v0.2:** no new personal data and no outside request. An uploaded file is read from PHP's temporary upload and discarded in the same request. The export has no user id. The export action and the import route need `manage_woocommerce` and a nonce; imported cells are treated as text, escaped on output and never run.

## 14. Install, upgrade, deactivate, uninstall

Install creates the table and the nightly event. Upgrade runs `dbDelta` by `perfsp_db_version`; no released version exists. **Deactivate** keeps all data and removes the nightly event. Pending changes do not apply while the plugin is off. On reactivation, overdue changes apply on the next tick, as for a late run, unless the owner cancels them first; the list marks them overdue. **Uninstall** removes the table, options, actions and events unless "keep" is ticked. The rollback steps and the full list of what the plugin leaves in the database are in `docs/ROLLBACK.md`.

## 15. Open questions

1. Demand is unmeasured: forum thread counts were not collected, and the plugin API's thread count looked wrong. The maintainers measure after release.
2. Confirm in the current WooCommerce version that core schedules only sale prices, and whether any 10.x change added regular-price scheduling. The developer checks first.
3. EU Omnibus (the lowest price in the 30 days before a discount): not in v0.1; whether the readme says anything about it is a legal question for the maintainers.
4. Search volumes for §5: measured after release.
5. The retention figure (365 days) and the budgets in §10 are starting points; the developer measures before release.
6. How long a row may stay in `applying` before it is marked "Needs a look" (§9): the developer picks from Action Scheduler's own timeout and tests it.
7. Whether common cache plugins purge a product's pages when its price is saved through the product object. The developer checks the top few and the readme says only what was seen.
8. Answered: carts show the new price after an apply (test `Change\CartAcrossApplyTest`, WooCommerce 11.4.1); placed orders keep their price. Checkout is not covered by the test.
9. Whether the stored user id of whoever scheduled a change needs a privacy exporter and eraser row: provisionally yes (#40, `Privacy\Tools`); Mike reviews at the release gate.
10. **v0.2.** Whether the closest competitor's chain of prices handles a skipped earlier change the way F10 does: its page does not say; unknown, not copied.
11. **v0.2.** Rounding of percentage results: WooCommerce's rounding to the store's price decimals is the starting point; whether owners want price endings such as `.99` is not measured and is not in v0.2.
12. **v0.2.** The 200-row and 1 MB limits for a category, a file and a preview are starting points; the developer measures them (§10). Measured: a 200-row file preview in 0.10 s and a 200-row category preview in 0.14 s on the dev stack (`V02BudgetTest` timings, PHPUnit run of 2026-12-27). Both are far under PHP's 30 s limit, so no limit changes.
13. **v0.2.** Whether Action Scheduler handles many actions for one product in one minute without delay: the developer tests with the `chain` test.
14. **v0.2.** Whether spreadsheet programs on the owners' side open the export with the right encoding; the file is UTF-8 with a byte order mark as a starting point, to verify.

## 16. Sources

- Plugin figures and the closest competitor's page: `api.wordpress.org` plugin information and https://wordpress.org/plugins/multiple-sale-prices-scheduler/ (read 2026-12-25).
- WooCommerce sale price dates in the product data panel: WooCommerce documentation, per the research file (to verify, §15, 2).
- Action Scheduler runs overdue actions on its next queue run: its documentation, per the research file (to verify by test, F3).
