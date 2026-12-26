# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**Then: v0.2** (the **v0.2** rows of SPEC §4 and §7, features F10 to F14). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25).

**Build order, v0.2:** after the v0.1 milestones, because each step changes a v0.1 component.
1. F10, several pending changes per product: `Validator`, `Planner`, `Canceller`, `Applier` and the `chain` test. Everything after this builds on it.
2. F11, rules: `Change\RuleCalculator` and its test, then the rule input on `Admin\ScheduleScreen`.
3. F12, category and tag batches: `Change\CampaignResolver`, the `GET /terms` route, the screen input.
4. F13, CSV import: `Csv\Importer`, the file input on the schedule screen.
5. F14, CSV export: `Csv\Exporter`, `Admin\ExportAction`, the buttons on the Pending and Log tabs.
6. Last: the `v02-never` test, the v0.2 budgets (SPEC §10), the security spec update for the new route and action, and readme.txt with its changelog.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once the free plugin ships). Email notifications wait for Mike's decision.
