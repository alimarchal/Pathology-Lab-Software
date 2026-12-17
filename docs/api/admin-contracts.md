# Admin / setup / back-office contracts

All JSON endpoints live under `/admin/api` (routes/admin.php), tenant-scoped, permission-gated, audited, Spatie QueryBuilder allow-lists (`filter[...]`, `sort`, `per_page`). Responses: `{message,data}` or paginated `{data,meta}`. Rule violations: 409/422.

Pages (routes/ui_admin.php): `/dashboard`, `/settings`, `/users[/{id}]`, `/roles[/{id}]`, `/branches[/{id}]`, `/branding`, `/catalog/{departments,categories,tests[/{id}],parameters,packages,narrative-templates,workflow,price-lists}`, `/masters/{slug}`, `/instruments[/{id}]`, `/inventory/{items,suppliers,purchase-orders,stock,movements,alerts}`, `/qc`, `/account/password`, `/account/two-factor`.

Groups (see `php artisan route:list --path=admin/api`):
- masters: 14 slugs via `/admin/api/masters/{master}` (referrers, collection centres, corporate clients, rejection reasons, units, sample types, containers, methods, qc materials, ...); referrer commission rules.
- catalog: tests, parameters (formula validation via FormulaEngine), reference ranges (overlap errors 422, `condition=needs_review` sign-off by pathologist), packages, narrative templates, department workflow, price lists + CSV import (`PriceImporter`).
- instruments: CRUD, key/secret rotation (secret shown once), analyzer test mapping, message log.
- inventory: items, suppliers, purchase orders + goods receipt, batches/expiry, movements ledger, reagent consumption per test, alerts.
- qc: materials, targets, runs (Westgard flags), Levey-Jennings data, review, maintenance log.
- dashboard: `GET /admin/api/dashboard?from&to&branch_id` (<= 5 queries, role-aware sections).
Access (users/roles/branches/branding) reuse `docs/api/access-contracts.md`.


## Reference-range provenance, units and offline check (addendum 18)

Everything is stored in the database and seeded offline; nothing is fetched at runtime. No citation is invented: `verified_from_primary_source` is `false` on every seeded range and stays so until a pathologist confirms the primary document.

**Range payload** (`GET /admin/api/catalog/tests/{id}` -> `parameters[].ranges[]`, the review queue, and the responses of `POST catalog/parameters/{id}/ranges` / `PATCH catalog/ranges/{id}`) now also carries:

| field | type | notes |
|---|---|---|
| `source_type` | string | `ifcc` `clsi` `who` `textbook` `manufacturer_insert_required` `lab_defined` `population_study` `unverified` (DB CHECK) |
| `citation` | string or null | free text, max 2000; shown as the badge tooltip |
| `source_year` | int or null | 1900-2100 |
| `verified_from_primary_source` | bool | only a user with `results.approve` may send `true` (403 otherwise); 422 unless `source_type != unverified` and `citation` is set (also a DB CHECK) |
| `source_badge` | string | ready-to-show text, e.g. `WHO 2021 (not verified)`, `IFCC 2020`, `Unverified`, `Manufacturer insert required (not verified)` |

`POST`/`PATCH` ranges accept `source_type`, `citation`, `source_year`, `verified_from_primary_source`. Omitted on create = `unverified`, no citation, not verified. A range created or edited through the API is still `needs_review` until signed off (sign-off and verification are separate: sign-off = the pathologist accepts the range for use, verification = a named primary source was checked).

Seed-time tagging (`App\Support\Lab\RangeProvenance::classify`): SEMEN test -> `who` (2021, WHO 6th ed. lower limits, page not recorded); endocrine, tumour-marker, immunology/serology and molecular departments plus troponin, NT-proBNP, CK-MB mass, ferritin, C-peptide, B12, vitamin D, folate -> `manufacturer_insert_required`; everything else -> `unverified` ("compiled from standard clinical-laboratory references; not traced to a specific publication"). `lab:seed-catalog --refresh` re-tags only ranges that are not verified and still `needs_review`.

**Printed report footnote.** Company/branch setting `reports.show_range_source` (default `false`). When on, the report builder appends the line returned by `App\Support\Lab\ReferenceRangeFootnote::forRanges($companyId, $rangeIds)` (one query over the `reference_range_id`s of the report's results), e.g. `Reference ranges: Manufacturer insert required (not verified); Unverified; WHO 2021 (not verified).` It returns `null` when the setting is off or no result has a range. Wiring it into the PDF view is a one-line call in the report builder (owned by the report-split work).

**Units.** `companies.unit_system` = `conventional` (default) or `si`. `units.unit_system` = `si` / `conventional` / `neutral`. Table `unit_conversions` (per analyte parameter code and conventional unit): `si_value = conventional_value * factor + offset_value`, `si_decimals` for rounding. `App\Support\Lab\UnitConverter::display($companyId, $analyteCode, $unit, $value)` returns `{value, unit}` in the company's system and passes unknown pairs through unchanged. Stored results and ranges are never rewritten; only display converts. About 40 analytes are seeded (glucose, lipids, creatinine, urea, uric acid, bilirubin, calcium, phosphate, magnesium, haemoglobin, albumin, protein, iron/TIBC, B12, vitamin D, folate, cortisol, testosterone, T3, T4, insulin, C-peptide, HbA1c % -> mmol/mol with an offset). Factors are plain textbook arithmetic and should be spot-checked at sign-off.

**Commands.**
- `php artisan lab:ranges:report [company_id] [--json]` - live ranges per `source_type` with verified / needs-review counts (pathologist sign-off aid).
- `php artisan lab:check-offline [--path=...]` - scans `resources/views`, `resources/js`, `resources/css`, `public` for CDN/font hosts and external `src`/`<link href>`/`url()`/`@import`/`fetch`/WebSocket loads; exit 1 on any hit. Plain `<a href>` links and XML namespaces are ignored. Also enforced by `tests/Feature/Platform/OfflineAssetsTest.php`.

**Verification reset.** Changing the numeric bounds, critical limits, sex/age band, text range, method, effective dates of a range with `verified_from_primary_source = true`, or the unit of its parameter, sets it back to `false` and `condition = needs_review` (reviewer cleared) in the same transaction, even if the request sends `verified_from_primary_source: true` or `sign_off: true`; an audit event `range_verification_reset` is written. Enforced by DB triggers (`reference_ranges_reset_verified`, `test_parameters_reset_verified_ranges`, migration `2026_12_24_030002`) and by `ReferenceRangeService`. Editing only citation/source fields does not reset it.
