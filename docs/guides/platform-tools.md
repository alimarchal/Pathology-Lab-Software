# Guide: platform tools, audit viewer and MIS reports

## Platform console (platform administrators, `/platform`)

- **Create company**: Platform > New company, or on the server:
  `php artisan lab:company:create --name="Al-Shifa Lab" --owner-name="Dr Ali" --owner-email=ali@alshifa.pk --max-users=20 --max-branches=3 --modules=billing,lab,inventory`
  (`--list-modules` lists modules, `--json` prints machine-readable output, `--no-catalog` skips the standard test catalog). One database transaction creates the company, first branch, roles and permissions, accounting, catalog, and the owner login. A one-time password is generated and shown **once**; the owner must change it at first sign-in. Audited.
- **Plan and caps**: open a company, Plan: modules, user cap, branch cap. A cap below current usage is refused. Audited (before/after).
- **Suspend / reactivate**: a suspended company cannot sign in; its users see a clear message and all data stays. Takes effect within 30 seconds (cache). Audited.
- **Usage**: Platform > Usage: users, branches, orders in the last 30 days, attachment storage per company. Read only.

## Audit log (Settings > Audit log, permission `audit.view`)

Owner, Branch Manager and a platform administrator who has entered a company. Strictly the current company. Filters (hidden until you click Filters): date range, user, branch, entity type, action, entity id. Keyset paging (no counts on the partitioned table). Click a row for the before/after diff; passwords, tokens, secrets and encrypted or personal blobs are masked and never leave the server. CSV export (same filters, 20,000 row cap, formula-safe) and A4 print.

## MIS reports (Reports hub, `/mis`)

Permission `reports.view` or `analytics.view`; money reports also need `analytics.financial`; stock also needs `stock.view`. Branch users see only their branches. 20 reports in five groups: money (daily collection, shift reconciliation, refunds, discounts and waivers, outstanding dues), sales (revenue by branch, department, test, doctor, collection centre; referral commission), lab (volume trend, TAT by department, TAT breaches, pending work, pending samples), quality (rejected samples, repeat tests, abnormal and critical), store (stock low/expiring).

Date presets, filters hidden by default, totals row, CSV export (audited), A4 print. Days already summarised in `daily_branch_stats` / `daily_department_stats` are read from there; today and un-summarised days use the live tables; the screen says which ("summary", "mixed", "live") and can force live. Run `php artisan lab:refresh-stats` (see the scheduler) to keep summaries current. Weighted average TAT from summaries is approximate; breach lists are always live.
