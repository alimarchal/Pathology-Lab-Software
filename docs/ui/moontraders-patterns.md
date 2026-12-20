# Moon Traders patterns worth porting

Source studied read-only: `erp-moontraders` (Laravel + Blade + Alpine + Spatie permission). Target: this repo (Inertia 3, React 19, Tailwind 4).
Paths without a prefix are in Moon Traders (MT). "Ours" paths are in this repo. No code was copied; snippets below are generic.

Short verdict: our role/permission screens are already ahead of MT in several ways (clone, per-user grant/deny with reason, review sheet, plan-aware disabled areas). The real gaps are (1) report print quality on a mono laser, (2) a settings/report index that reads like iOS Settings rather than a tile grid, (3) a few matrix ergonomics (module tabs, role-vs-extra display, section-level select-all, "Granted only" on both pages), (4) permission naming/ordering catalogue discipline.

---

## 1. Roles and permissions

### 1.1 What MT does

Data model (Spatie): `roles`, `permissions`, `role_has_permissions`, `model_has_roles`, `model_has_permissions` (direct per-user permissions). `Role`/`Permission` extend Spatie models with `LogsActivity`. Users also carry a legacy `is_super_admin` Yes/No column in addition to the `super-admin` role.

Naming convention: `{group}-{action}` kebab case, for example `journal-entry-post`, `goods-issue-view-own`. Reports are `report-{area}-{name}`. A group with no action suffix means "view". Actions are a closed vocabulary: list, create, edit, delete, post, reverse, revert, cancel, close, open, import, approve, print, view-own, view-all, bulk-update, sync, manage-mapping, carton-entry.

Super admin: `Gate::before` in `app/Providers/AppServiceProvider.php` returns true for the role `super-admin` or `is_super_admin === 'Yes'`. `RolePolicy` refuses edit of the super-admin role to non-super-admins and refuses delete of it to everyone. `RoleController` also blocks renaming it.

Catalogue (the best idea): `app/Services/PermissionCatalog.php`.
- `SETTINGS_SECTIONS` and `REPORT_SECTIONS` map a UI heading (identical to the heading on the Settings and Reports index pages) to permission groups.
- `GROUP_LABELS` gives each group a friendly name; `ACTIONS` gives each action a label, help sentence and display order (view/list first, then create/edit/delete, then post/reverse, etc.).
- `build()` splits each permission name into `[group, action]` using the longest known group prefix first, falls back to peeling a known action suffix, and drops anything unmapped into an "Other" module so nothing is hidden.
- Output shape: `module -> sections -> groups(rows) -> permissions(pills)`.

Matrix UX (`resources/views/settings/partials/permission-matrix.blade.php` plus `-script.blade.php`, Alpine `permissionMatrix()`):
- Toolbar: search box (multi-word AND over module, section, row label, permission name), "All / Granted only" segmented switch, legend (Given / From role / Not given).
- Module tabs (Settings, Reports, Other), each with `granted / total` counter. While a search is active, tabs hide and all modules show with a "Module ›" prefix on section titles.
- Per module: "Give all / Clear all". Per section: "x of y given", "Give all / Clear". Per row (screen): `all/none` toggle button.
- Row = screen name on the left, action pills on the right. Danger actions (delete, reverse, revert, cancel, bulk-update) get a danger tint. Pill tooltip = help text plus raw permission name.
- User form only (`withRoles`): pills granted by a selected role render green with a tick and "role" tag, are not posted, and only the extras are saved. `setMany(ids, true)` skips ids already inherited.
- Users form (`resources/views/settings/users/edit.blade.php`): account, roles (with one-line role help), extra permissions matrix, live "Access summary" aside, sticky action bar, review modal before save.
- Role form: same matrix, with `guard_name` text field, protected name for super-admin.
- Revoke: `syncPermissions` / `syncRoles` inside a DB transaction; Spatie flushes its cache on sync, so the change is live on the user's next request (no session invalidation).
- Seeding: `database/seeders/RoleAndPermissionSeeder.php` builds `group => [actions]` arrays, expands to names, then `firstOrCreate` roles (company-user, accountant, inventory-manager, sales-manager, user) with `syncPermissions`.
- Audit: every role create/update/delete is written with `activity()`.

### 1.2 What ours does now

- `resources/js/pages/Access/Roles/Index.tsx`: role cards plus clone (`clone_from`), locked badge.
- `resources/js/pages/Access/Roles/Show.tsx`: details (name, landing page, description), grouped matrix (a row per area, toggle pills as `role="switch"`), search, All/On/Off filter, per-area All/Clear, plan/feature-off areas shown disabled with reason, sticky bar, review sheet listing added and removed permissions with the affected user count, delete only when the role has no users.
- `resources/js/pages/Access/Users/Show.tsx`: ONE matrix per person with default / grant / deny per permission plus a reason, effective result, filters (all, allowed, blocked, overridden, plan-off). This already exceeds MT (MT has grants only, no deny).
- `resources/js/components/admin/PermissionChecklist.tsx` (42 lines) only provides `humanise()`.

### 1.3 Port recommendations

1. Module tabs on the role matrix (P2). Group the server `catalogue` into 4 to 6 modules (Front desk, Lab, Money and Books, Inventory, Access and Settings, Portal). Tabs show `granted / total`. Hide tabs while searching and show a `Module › Area` prefix in results, as MT does. Keeps the page short for roles with 150+ permissions.
2. Section-level and module-level "Give all / Clear" with a live `n of m given` counter (P2). Today we only have per-area buttons. Implement as `toggle(names, on)` over the flattened names of the section.
3. Action vocabulary with fixed order (P1). Add `ACTION_ORDER` and `ACTION_HELP` to the server catalogue (not just `humanise(action)`): view/list, create, edit, delete, then clinical actions (collect, enter-result, verify, release, amend, print), then finance (refund, discount, close-day). The pill title should read `help - raw.permission.name`. Render danger actions (delete, refund, amend-released, void, reverse) with `text-danger ring-danger` tint so they stand out.
4. Row-level toggle "all/none" for rows with more than one action (P3). Cheap win, same helper.
5. "Granted only" shown as a segmented control with counts (P3). We have All/On/Off already; add counts in the labels.
6. Pill semantics on the user page (P2). MT's legend (Given, From role, Not given) is clearer than a three-state cycle for non-technical admins. Keep our grant/deny model, but show a visible legend and a "via role: Receptionist" tooltip on inherited pills.
7. Sticky "Access summary" aside on the user page (P3): counts per module, list of roles, list of overrides. Reuse MT's idea of a live summary beside the form.
8. Permission naming: keep our `area.action` dotted names, but enforce the closed action list in a test (`PermissionCatalogTest`: every seeded permission maps to a known area and action; unmapped ones fail CI instead of landing in "Other"). MT's "Other" bucket is a safety net, not a design.
9. Seed roles as `area => [actions]` arrays plus a `grantsFor(role)` map (as MT's `BankRegisterPermissions::grantsFor`) so each module's seeder owns its role grants and `migrate:fresh --seed` always produces a coherent super-admin plus Admin, Receptionist, Phlebotomist, Technologist, Pathologist, Accountant roles (P1 with the seeder agents).
10. Super admin (P1 check): confirm ours is a single mechanism (role flag or Gate::before) and not both. MT keeps two (role and `is_super_admin` column), which is a drift risk (see 5).

### 1.4 Risks

- Showing plan-disabled areas disabled (ours) must stay. Do not copy MT's "show everything, silently ineffective" behaviour.
- Role edits take effect on the next request; if we cache effective permissions in the shared Inertia `auth.permissions`, a revoked user keeps UI affordances until the next visit. API remains authoritative. Document it, and bust cache on role save.
- Large matrices: MT embeds the id list in the DOM many times (heavy). In React keep one `Set<string>` and derive counts with `useMemo`.

---

## 2. Print and report tables

### 2.1 What MT does

Two techniques coexist:

A. Screen page with `@media print` overrides (`resources/views/reports/investment-summary.blade.php`, controller `app/Http/Controllers/Reports/InvestmentSummaryController.php`, math in `app/Services/InvestmentSummaryService.php`). Header block, one wide table, a two-column grid of small tables, totals in `<tfoot>`.

B. Dedicated print sheet loaded in a hidden iframe (`reports/cash-detail.blade.php` JS `cdPrintSheet`, sheet partials `reports/cash-detail/_sheet.blade.php`, `_sheet-styles.blade.php`, `_pair-table.blade.php`). `?layout=print` returns a bare sheet page; a button creates an off-screen iframe, waits for `onload`, then `contentWindow.print()`. Ctrl/Cmd+P is intercepted to use the same sheet. The same partial feeds a PDF route. This is the version that "prints perfectly".

Rules that make B print well on a monochrome laser:
- Only black on white. Borders `0.75pt solid #000`, outer border heavier. No colour, no shadows. Header cells light grey `#e6e6e6`, totals rows `#e6e6e6` with `1.5px` black top border, zebra only `#f6f6f6`.
- Small fixed fonts in px/pt: body 9.5px, header cells 8.5px uppercase, title 18px bold, KPIs 12.5px bold. Tabular rows `line-height: 1.25`, padding `3px 5px`.
- `thead { display: table-header-group }` so headers repeat on every page. `tr { break-inside: avoid }` so no row splits. Blocks that must stay together (KPI strip, note, signature table) use `page-break-inside: avoid`.
- Two side-by-side lists are ONE table with a thin spacer column (`td.sp {width:4px;border:0}`), not two floats, so long lists still break row by row and stay aligned. Pad the shorter side with blank cells.
- Numbers: `text-align:right; white-space:nowrap`, two decimals with thousands separators, zero shown as `-` in source columns. Index column centred. Text columns left.
- Header: company title left (bold, large) and the report date plus weekday right, with a 2.5px rule under. Below it a one-row meta table with dotted bottom borders (Company, Designation, Salesmen filters). Then a KPI strip (5 boxes, highlighted total).
- Footer: explanatory note in a bordered box, `Printed dd-Mon-yyyy hh:mm AM by <user>`, then a three-cell signature row (Prepared By, Checked By, Authorized Signature) built as `border-top: 1px solid #000` cells with `border-spacing: 28px 0`.
- Page chrome: `@page { margin: 15mm 10mm 20mm 10mm; @bottom-center { content: "Page " counter(page) " of " counter(pages) } }`.
- Screen vs paper: screen sheet is set larger (14px) than paper (9.5px) via a wrapper class; print-only elements (`.print-only`, signature) are `display:none` on screen.

Investment Summary specifics: one table of per-salesman credit (`#`, Name, Opening, Credit, Recovery, Total) with a `<tfoot>` "Total:" row (`colspan=2` right aligned label, then four money cells, each with `border-top: black`). Below it a 2-up grid: an "INVESTMENT" ledger table (numbered rows 1..n: label left, amount right; the bold row for the key result has a heavy top border) and an expense table. A "show bank summary" toggle adds `no-print-section` so optional blocks vanish from paper.

### 2.2 What ours does now

- `resources/css/app.css` (print kit, lines ~190-250): `@page { size: A4; margin: 12mm; @bottom-center "Page X of Y" }`, `.print-table` (thead repeat, tfoot, row avoid-break, `.num` right/tabular), `.print-head`, `printing-scoped` trick, `.no-print`/`.print-only`.
- `components/print/usePrint.ts`: adopts an `@page { size: A4 portrait|landscape }` sheet at print time (CSP safe), auto-landscape above 7 columns.
- `components/print/PrintHeader.tsx`: title, lab and branch, "generated by/on", filter summary line. `PrintPreviewSheet.tsx`: invoice/receipt PDF in iframe with thermal/A5/A4 and colour/mono. `PrintButton`, `ReportPrintMenu`.
- `pages/Mis/Report.tsx` already uses `.print-table`, `PrintHeader`, `<tfoot>` totals.

Gaps versus MT's quality bar: borders are `0.25pt #8a8a8e` grey hairlines (fade on laser), no zebra, no highlighted totals row styling, font 8.5pt with `print:text-[10px/11px]` ad-hoc overrides inside the page, no signature block, no "printed by" footer (only in header), no KPI strip, no keep-together helpers, no two-up table helper.

### 2.3 Port recommendations

Replace/extend `.print-table` in `resources/css/app.css` `@media print` with a "mono laser" variant (apply to every `.print-table`; keep existing class names):

```css
@media print {
  .print-table { border: 0.75pt solid #000; font-size: 9pt; line-height: 1.25; }
  .print-table th, .print-table td { border: 0.5pt solid #000; padding: 1mm 1.6mm; }
  .print-table thead { display: table-header-group; }
  .print-table tfoot { display: table-footer-group; }
  .print-table tr { break-inside: avoid; }
  .print-table thead th { background: #e6e6e6 !important; font-size: 8pt; text-transform: uppercase; letter-spacing: .02em; }
  .print-table tbody tr:nth-child(even) td { background: #f6f6f6 !important; }
  .print-table tfoot td, .print-table tr.tot td { background: #e6e6e6 !important; font-weight: 700; border-top: 1.5pt solid #000; }
  .print-table td.num, .print-table th.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .print-table td.idx { text-align: center; width: 8mm; }
  .print-keep { break-inside: avoid; }
  .print-sign { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10mm; margin-top: 14mm; break-inside: avoid; }
  .print-sign > div { border-top: 0.75pt solid #000; padding-top: 1mm; text-align: center; font-weight: 700; font-size: 9pt; }
  .print-note { border: 0.75pt solid #000; padding: 1.5mm 2mm; font-size: 8pt; break-inside: avoid; }
  .print-foot { font-size: 8pt; margin-top: 2mm; }
  * { color: #000 !important; box-shadow: none !important; text-shadow: none !important; }
}
```

(P1 for the first block; keep the `#000` rule scoped to `.print-scope` or the report root if it affects other print kits such as invoices.)

Component specs:
- `components/print/PrintSheet.tsx` (new, P1): wraps `PrintHeader`, an optional `kpis` strip, children, `note`, `PrintFooter` and `SignatureRow`. Props: `title`, `subtitle` (date range), `meta: {label,value}[]` (rendered as a 3-column dotted-border meta table), `signatures?: string[]` (default `['Prepared By','Checked By','Authorized Signature']`; for lab use `Technologist`, `Pathologist`).
- `PrintHeader` v2: left lab name (bold, 14 to 18pt), right date plus weekday, 2.5px bottom rule; second row meta table (branch, filters, range); both print-only. Lab name, address, phone, NTN come from branding settings (MT hard-codes its company name, see 5).
- `PrintFooter`: `Printed 20-Dec-2026 09:14 AM by <user>` always, because the page-numbers margin box is not supported in every browser (see risks).
- Table column rules, enforced by a `<ReportTable>` helper, not by each page: `#` centred and narrow, text left, money/count right with `num`, zero in source columns rendered `-`, totals always in `<tfoot>` with a right aligned "Total:" label spanning the leading text columns, 2 decimals with thousands separators (`Intl.NumberFormat('en-PK',{minimumFractionDigits:2})`).
- `TwinTable` (P3): two lists in one table with a 4px spacer column, for compact daily sheets (for example Cash/Card/Online/Cheque by cashier).
- Iframe sheet printing (P2): for reports with long lists, add a `?layout=print` Inertia route or Blade-free HTML endpoint and a `printViaFrame(url)` helper (hidden iframe, `onload` then `contentWindow.print()`), plus Ctrl/Cmd+P interception on report pages. This is what makes the printed sheet differ from the screen. Where we already have PDF endpoints (invoice/receipt), reuse them for reports (dompdf/snappy), with the same CSS.
- Orientation: our `usePrint` auto-landscape above 7 columns is good; keep it. Margins: use `15mm 10mm 18mm` for portrait to leave footer room for laser printers' unprintable edge (about 4mm).
- Dropdown "Print / PDF / CSV" next to the filter bar uses existing `ReportPrintMenu`.
- Lab specific: result reports (patient report) should keep colour options (flags H/L bold plus arrow, not colour only), so a mono laser still distinguishes abnormal values: render `H`/`L` letters and bold, never rely on red text.

Investment-Summary-style blocks to reuse in our Mis/Finance reports (P2):
- Per-user/branch/cashier detail table with `#`, Name, Opening, Billed, Collected, Balance and a `Total:` tfoot.
- "Summary ledger" table: numbered rows (1 Total billed, 2 Discounts, 3 Net, 4 Collected, 5 Outstanding), key row bold with heavy top rule.
- A "show optional section" toggle that adds `no-print` when off.
- A KPI strip of 4 to 5 bordered boxes with the grand total shaded.

### 2.4 Risks

- `@page` margin boxes (`@bottom-center`, `counter(pages)`) work in Chromium 131+ and Edge, not Firefox/Safari; print `Printed ... by` text in the body footer as the fallback. MT nests `@page` inside `@media print`, which Chrome accepts but is non-standard; keep `@page` at top level as ours does.
- Forcing `* { color:#000 }` can hit status badges; scope to report sheets.
- `print-color-adjust: exact` is needed for the grey fills; some printers and "toner save" modes drop fills, so structure (borders, bold, uppercase) must carry meaning without shading.
- Urdu content: keep `bdi`/dir handling and the larger `--ur-lh-table` line height in print; Nastaliq at 8pt clips; use 9.5pt minimum for Urdu cells.

---

## 3. Settings views

### 3.1 What MT does

- `resources/views/settings/index.blade.php` (and identical pattern in `reports/index.blade.php`): an iOS Settings style index. Page background `#F2F1F5`; a centred search box (`/` focuses it, Esc clears, "n results" caption); 1 to 3 CSS columns (`columns-1 md:columns-2 lg:columns-3`) of sections. Each section = tiny uppercase grey caption (11px, tracking-widest) above ONE white rounded-2xl grouped list with hairline separators between rows.
- Row component `resources/views/components/settings-row.blade.php`: 30px rounded-7px coloured icon chip (white glyph), 15px label, 11px grey one-line description, optional count at right, thin chevron. Hover grey, active `#D1D0D4`. No card per item.
- Search is client side: each row has `data-search` text that includes label, description and section heading; Alpine `matches()` ANDs the words; sections with no visible row hide themselves.
- Sections and rows are wrapped in `@can`/`@canany`, so users see only what they may open.
- Detail forms (users edit): one page with numbered sections, sticky action bar, live summary aside, review modal (`resources/views/settings/users/edit.blade.php`, `settings/partials/ui-style.blade.php`). Livewire "settings" components for day-end and export.

### 3.2 What ours does now

- `resources/js/pages/Admin/Settings.tsx`: grouped hub of tiles (grid, bordered card per item with icon, title, one line description, chevron) and a filter box. This is the "ugly cards" look the owner dislikes.
- `components/settings/SettingsShell.tsx`: two-column frame, left sub-nav with groups, current page highlighted via longest-href match. Good, keep.
- Individual settings pages in `pages/Settings/*.tsx` (Backups, Features, SampleNumbering, ReportExtras...) use `SettingsSection`.

### 3.3 Port recommendations

1. Replace the tile grid with a grouped list (P1). New `components/settings/GroupedList.tsx` and `SettingsRow.tsx`:
   - `GroupedList`: section caption `text-[11px] font-semibold uppercase tracking-widest text-ink-3 px-4 mb-1` over `<ul class="overflow-hidden rounded-2xl bg-surface shadow-sm divide-y divide-line">`.
   - `SettingsRow`: `<Link class="flex items-center gap-3 px-4 py-3 hover:bg-hover active:bg-active">`, icon chip `size-[30px] rounded-[7px]` with a per-group colour (blue, green, orange, purple, teal, red, grey, indigo; map by group key, not per row), label 15px, description 12px `text-ink-3 truncate`, optional right-hand count or status text (`On`, `Off`, `3 machines`), `ChevronRight size-4` (flip in RTL).
   - Layout: `columns-1 md:columns-2 xl:columns-3 gap-6` with `break-inside-avoid` per section; page background one step darker than surface.
2. Settings rows show current value (P2): for toggles and numbers show the live value on the right (for example "Sample numbering: `YYMMDD-0001`", "Urdu font: Nastaliq", "Backups: last 02:10"). That is what makes it feel like real settings. Needs the server to ship a `summary` string per hub item.
3. Detail pages use form rows, not cards (P1): inside `SettingsSection` render a grouped list where each row is `label + hint on the left, control on the right` (Switch, Select, short Input), separated by hairlines; long inputs go full-width under the label. Section footer text (12px grey) explains consequences. A single sticky save bar appears only when dirty (reuse `StickyBar`). This is MT's `settings-row` idea applied to forms.
4. Search (P1): reuse the Ctrl+K `CommandPalette` data and also keep the in-page filter. Index text for each row = label + description + group name + synonyms (for example "sms" matches "WhatsApp", "token" matches "API keys"). `/` focuses the filter, Esc clears, show "n results", hide empty groups.
5. Permission-gate rows the way MT uses `@can` (we already receive `nav.hub` filtered server side, keep).
6. Active location: SettingsShell already highlights the current item; also auto-scroll the active sub-nav item into view on mobile pill row (P3).

### 3.4 Risks

- Per-row colour chips must meet contrast and stay in the dataviz/token palette in dark mode (`--viz-*`); do not hard-code Tailwind hues.
- Right-hand value text needs truncation and RTL alignment (`text-end`) so Urdu does not collide with chevrons.
- Showing live values means extra queries on the hub; keep them cheap or cached per request.

---

## 4. Home page and navigation

### 4.1 What MT does

- Top navigation (`resources/views/navigation-menu.blade.php`): horizontal bar of a few top-level modules (Dashboard, GRN, Inventory, Goods Issue, Sales Settlement, Bank Register, Settings, Tickets, Reports), each wrapped in `@can`. Active state is computed from route patterns: a `$settingsRoutePatterns` list keeps "Settings" highlighted for every page reachable from Settings (users, roles, products...), and similar flags for Bank and Reports sections. Count badges (pending bank approvals, pending tickets) in amber pills.
- The "Apple-like categorised home" is really the Settings and Reports index pages above (grouped lists with icon chips plus search), reached from those two nav items. `resources/views/dashboard.blade.php` is a Livewire dashboard (`app/Livewire/Dashboard.php`): KPI tiles filtered by what the user may see, period filter (`?from&to`, default month to date, compared with the previous period), charts, 2-minute cache per user/supplier/period, `?refresh=1`.
- There is no global command palette in MT; search exists only per index page.

### 4.2 What ours does now

- `components/shell/Sidebar.tsx`: groups (Overview, Front desk, Lab, Money, Insurance, Books, Store, Settings, Portal) with collapsible sections, current group auto-opened and remembered per user in localStorage, rail mode with tooltips, search box that filters items by label and group, badges, `aria-current`.
- `components/CommandPalette.tsx` (Ctrl/Cmd+K): "Go to" entries from permission-filtered nav, actions, global patient search by phone/MRN/name/CNIC, recent patients, theme and language toggles. Better than MT.
- `lib/nav.ts`: icon map and group order, server sends keys only.

### 4.3 Port recommendations

1. Active-section highlighting (P1): ours highlights by href; add a `matches: string[]` list per nav item server-side (like MT's route patterns) so sub-pages (for example `/catalog/tests/12/edit`, `/access/roles/3`, `/settings/*`) keep their parent item and group open and highlighted. Group header gets a subtle tinted background when it holds the current page; current item gets `bg-active` plus a 3px start-edge accent bar.
2. Home hub page (P2): a `/home` (or Dashboard bottom section) "All apps" screen using the same GroupedList as Settings: sections = nav groups, rows = nav items with icon chip, description, live count (pending orders, samples to collect, results to verify), plus a large search box on top that searches nav items, settings rows, report names and patients (reuse the palette's data). Focus with `/`. This is the closest equivalent of the Apple-like home the owner means.
3. Count badges (P2): MT shows amber pills for pending work. Add to Lab items: samples awaiting collection, results awaiting verification, unpaid invoices today. Cap at `99+`; the Sidebar already supports `badge`.
4. Role landing page (ours exists: `landing` on roles) keep; make logging in as Receptionist or Technologist land on their worklist.
5. Dashboard (P2): MT's per-user visibility rule ("sections appear only for modules the user can open") is what we want for the lab dashboard too; compare each KPI with the previous period and cache per user and period.

### 4.4 Risks

- Two menus (sidebar and hub) must be generated from the same server list, or they drift. Do not hand-write the hub.
- Badge counts add queries on every Inertia visit; compute lazily (`Inertia::lazy`/deferred props) and cache for 30-60 seconds.

---

## 5. Bugs and gaps noticed in Moon Traders (list only, not fixed)

1. `reports/investment-summary.blade.php` hard-codes the company name in the report header (a literal trading name and city), and cash-detail sheet hard-codes "MOON TRADERS". Should come from company settings.
2. Stray extra `</tr>` in the investment table (invalid HTML, can break table layout in some browsers).
3. `@page` with `@bottom-center` is nested inside `@media print` and uses `counter-reset: page 1` on body; non-standard, works only in recent Chromium.
4. Print CSS relies on global Tailwind class overrides (`.bg-white`, `.max-w-7xl`, `.overflow-x-auto`) inside a report-specific `<style>`; duplicated across reports. Cash-detail has both the old `.report-table` block and the newer `p2` sheet.
5. RoleController does not call `$this->authorize()`; `RolePolicy` exists but the controller depends only on route middleware (`role-edit` plus `role-sync`), so the super-admin protections in the policy are not the ones enforced (the controller re-implements by name check). Names differ (`super-admin` in policy and `Super Admin` in edit view).
6. `guard_name` is an editable text field posted from the form; `permissions.*` validated with `exists:permissions,id` without checking guard.
7. Role delete is allowed while users still have the role (only super-admin is protected).
8. Two super-admin mechanisms (`is_super_admin` column and `super-admin` role) can disagree; the user list has a "no access" scope that depends on both.
9. Permission create/edit screens let anyone with `permission-edit` rename a permission, which silently breaks `PermissionCatalog` mapping and every `@can`/middleware that uses the old name.
10. Catalogue maps are hard-coded constants that must be kept in sync by hand with `settings/index` and `reports/index` (documented in comments); unmapped permissions fall into "Other".
11. Role index pagination is fixed at 10 and permissions are eager-loaded for every role only to count them.
12. The matrix embeds the id list many times in the DOM (rows, sections, tabs); heavy on large permission sets.
13. Dashboard cache per user/supplier/period (2 minutes) can show stale figures right after posting; there is only a `?refresh=1` escape.
14. Revoked permissions take effect on the next request only; a user with an open page keeps working UI until the server rejects an action.

---

## 6. Our current state, comparison table

| Area | Moon Traders | Ours | Gap |
| --- | --- | --- | --- |
| Roles matrix | Module tabs, search, give/clear at module, section, row; role-granted pills | Rows by area, pills, search, All/On/Off, per-area all/clear, review sheet, plan-aware | Tabs, section/module bulk, action order and help, danger tint |
| User overrides | Extra grants only | Grant and deny with reason, effective view | None (ours better) |
| Role clone | No | Yes | None |
| Catalogue | Server `PermissionCatalog` with labels, order, help | `catalogue` from server, `humanise()` fallback | Fixed action vocabulary and test |
| Print table | Black borders 0.75pt, zebra, shaded totals, tfoot, signature row, iframe sheet | `.print-table` grey 0.25pt hairlines, no signature, no zebra | Adopt mono laser block, PrintSheet, signatures, footer |
| Print header | Title, date plus weekday, meta table, printed by | Title, lab, filters, generated by | Add meta table, right-hand date, footer stamp |
| Settings index | Grouped iOS list, icon chips, search, `/` | Tile grid, filter | Grouped list, live values |
| Settings detail | Numbered sections, sticky bar, review | SettingsShell, SettingsSection | Row-style form layout |
| Nav | Top bar, route-pattern active, badges | Sidebar groups, auto-open, rail, palette | Sub-page patterns, badges, home hub |

---

## 7. Prioritised port list

P1 (do first, high visible value, low risk)
1. Mono-laser print block in `resources/css/app.css` (black 0.5 to 0.75pt borders, zebra, shaded `<tfoot>`, `.num`/`.idx` rules, keep-together) and apply to `Mis/Report.tsx` and every `.print-table`.
2. `PrintSheet` + `PrintHeader v2` + `PrintFooter` (printed on/by) + `SignatureRow` (Prepared / Checked / Pathologist or Authorized), lab name and address from branding settings.
3. Settings hub as a grouped list (`GroupedList`, `SettingsRow`, icon chips by group colour, search with `/`, empty groups hidden); settings detail pages as form rows with sticky save bar.
4. Sidebar/Settings active-state by `matches[]` patterns so the current location is always expanded and highlighted, including sub-pages.
5. Seeded roles and permissions as `area => actions` arrays with a catalogue test (every permission mapped to a known area and action); `migrate:fresh --seed` creates super-admin plus the standard lab roles.

P2
6. Module tabs and section/module bulk toggles in the role matrix; action order, help text and danger tint.
7. Print via hidden iframe sheet and Ctrl/Cmd+P override for long reports; Investment-Summary style blocks (detail table with total, numbered summary ledger, KPI strip, optional section toggle).
8. Home hub (all apps grouped list with live counts and global search) and nav count badges.
9. Settings rows with live value summaries.
10. User permission matrix legend and inherited-from-role tooltip.

P3
11. TwinTable two-up print helper.
12. Row-level all/none, counts in filter segments, sticky access summary aside.
13. Active sub-nav auto-scroll on mobile; per-user dashboard section visibility and period comparison cache.
