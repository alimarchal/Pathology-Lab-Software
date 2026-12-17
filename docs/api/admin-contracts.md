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
