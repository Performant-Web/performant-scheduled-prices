# Rollback

How to go back to the previous plugin zip, what the plugin leaves in the database, and what deactivating stops. Every claim here is checked against `uninstall.php`, `src/Lifecycle/Installer.php`, `src/Change/Scheduler.php`, `src/Admin/LogSettings.php` and `src/Plugin.php`.

No version has been released yet. Until 0.1.0 is published, "the previous zip" means the last build you kept.

## Before you roll back

1. **Back up the database** (per site on a multisite network), at least the table `{prefix}perfsp_changes` and the options listed below.
2. **Pending changes stop while the plugin is off.** A change due while the plugin is deactivated applies on the first scheduler run after you reactivate it, and the Pending tab marks it overdue. Cancel any you no longer want before you roll back.
3. **Deactivate, don't delete, unless you want the data gone.** Deleting the plugin runs `uninstall.php`, which removes the data (see "Deleting the plugin" below).

## Going back to the previous zip, keeping the data

1. Go to **Plugins**, and **deactivate** Performant Scheduled Prices for WooCommerce. Deactivation keeps all data.
2. Install the previous zip over the current one: **Plugins → Add New → Upload Plugin**, then **Replace current with uploaded**. (Or replace the plugin folder by FTP or SFTP.) This does not run `uninstall.php`.
3. **Activate** the plugin. Activation creates the table if it is missing, runs the database upgrade for the installed schema version, and re-creates the apply actions for each pending change.

Schema notes: every build so far has the same database version, `perfsp_db_version` = `1` (`Installer::DB_VERSION`). Upgrades use `dbDelta`, which adds and changes columns and does not remove them, so a rolled-back build keeps the table as it is.

## Deleting the plugin

Deleting the plugin runs `uninstall.php` on each site, unless that site's **Keep the log and settings when the plugin is deleted** box (on the Log tab) is ticked. When the box is not ticked, it removes:

- the table `{prefix}perfsp_changes` (every scheduled, applied, skipped and cancelled change, and the user ID of who scheduled each one);
- the options `perfsp_retention_days`, `perfsp_keep_data` and `perfsp_db_version`;
- the daily event `perfsp_cleanup`;
- the Action Scheduler actions with the hook `perfsp_apply_change`, their log lines, and the `perfsp` action group.

When the box is ticked, nothing is removed, including the box's own setting.

Uninstall never changes product prices. A price the plugin already applied stays as it is.

## What the plugin leaves in the database

Per site:

| Where | What | Removed by deactivation? | Removed by deleting (box not ticked)? |
| --- | --- | --- | --- |
| Table `{prefix}perfsp_changes` | One row per change: product and variation ID, name, old and new regular price, due time, status, reason, applied time and old price, batch ID, the ID of the user who scheduled it, creation time | No | Yes |
| Option `perfsp_db_version` | Schema version (`1`) | No | Yes |
| Option `perfsp_retention_days` | Days to keep settled log rows. Stored only once the Log tab's settings are saved | No | Yes |
| Option `perfsp_keep_data` | Set to `1` when the keep box is ticked. Absent otherwise | No | Yes |
| Cron event `perfsp_cleanup` | Daily clean-up of settled rows | Yes (cleared) | Yes |
| Action Scheduler actions, hook `perfsp_apply_change`, group `perfsp`, with their log lines | One action per pending change, due at its time | Yes (unscheduled; the pending rows stay) | Yes |

Not stored by the plugin: post meta, user meta, and transients. It clears WooCommerce's product transients for the changed product and its parent; it does not keep any.

The product prices that applied changes wrote are WooCommerce data. Neither deactivation nor deletion puts them back. To put an old price back, use **Undo** on the Log tab while the plugin is active.

## What deactivating stops

- Apply actions are unscheduled, so pending changes do not apply (`Scheduler::unschedule_all`). Rows stay `pending`. On reactivation, one action is created for each pending row that lacks one (`Scheduler::reschedule_pending`).
- The daily clean-up event is cleared, so settled log rows are not removed until you reactivate.
- The Scheduled Prices screens, the REST routes, the CSV export and Copy diagnostics are not loaded, so Cancel and Undo are not available until reactivation.
- The `perfsp_price_applied` action does not fire, because no change is applied.

Deactivation keeps every row, option and product price.
