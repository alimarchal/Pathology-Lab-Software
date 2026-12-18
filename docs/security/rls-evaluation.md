# PostgreSQL Row Level Security (RLS) as a tenant backstop: evaluation

Decision: **not enabled in this release.** Measured cost is negligible, but enabling it safely needs a deployment change (two database
roles) and a per-connection tenant protocol that this release does not yet have. Recommendation and rollout plan below.

## What was evaluated

A policy `USING (company_id = app_company()) WITH CHECK (company_id = app_company())` on a table shaped like `orders`, where
`app_company()` reads the session variable `app.company_id` (`NULLIF(current_setting('app.company_id', true), '')::uuid`, so unset = NULL =
no rows: fail closed). Target tables: patients, orders, order_items, results, reports, invoices, payments.

## Measured (PostgreSQL 19, local, 2,000,000 rows over 40 companies, composite index (company_id, created_at DESC))

| Query (company filter written in SQL) | no RLS | RLS on |
|---|---|---|
| Latest 50 rows for one company | 0.29 ms | 0.27 ms |
| Group-by aggregate over one company's 50,000 rows | 236 ms (cold cache) | 181 ms (warm, same plan) |

The plan is identical with RLS on: the policy compiles to a one-time filter on `current_setting(...)`, and the company index is still used.
The aggregate numbers differ only because of cache state (the first run wrote hint bits); there is no measurable per-row cost.

Behaviour checks: with the variable set and **no** company filter in the SQL, a count returned only that company's 50,000 rows (the backstop
catches a forgotten filter); with the variable unset a count returned 0 (fail closed).

## Why it is not switched on

1. **Table owner bypasses RLS.** Migrations, the installer and the test-suite connect as the table owner. RLS only protects if the web/queue
   process uses a separate, non-owner role (or `FORCE ROW LEVEL SECURITY`, which then also hits the migrator and installer). Today a
   self-hosted install uses one database user created by the operator; introducing an app role changes the installer, backup/restore and the
   upgrade script, which are being reworked in parallel.
2. **Tenant protocol per connection.** The variable must be set on every request and every queue job, and cleared afterwards. Queue workers and
   Octane-style long-lived processes reuse connections; a missed reset would leak one company's context into the next job (worse than no RLS
   because the filter would silently pick the wrong tenant). It must be `SET LOCAL` inside a transaction or reset in a `finally`, in
   `CurrentTenant::runAs`/`withoutTenancy`, and tests must prove it for every entry point (HTTP, jobs, schedule, artisan, portal sign-in).
3. **Legitimate cross-company reads.** Login by e-mail, portal and doctor-portal session slots, platform admin, scheduled sweeps across
   companies and the partition/health jobs all run before or outside a tenant. They need an explicit bypass (a `BYPASSRLS` system role or a
   `app.bypass` flag checked in the policy), and every such path becomes security-critical.
4. **Partitioned tables.** Policies on a partitioned parent apply only to queries through the parent; direct queries on a partition are not
   covered. `audit_logs` and other partitioned tables would need the policy on each partition as well.
5. **Test suite.** `RefreshDatabase` runs in one transaction as the owner, so the existing tests would not exercise RLS at all. Meaningful
   coverage needs a second connection as the app role, which is a new test harness.

## What ships instead

- `tests/Feature/Security/RawQueryTenantGuardTest.php`: static guard over every raw `DB::` call on a table with `company_id`, with a reviewed
  allowlist (`tests/Support/raw-query-allowlist.php`).
- `Builder::forCompany()` (`App\Support\Tenancy\RawQueryScope`): a fail-closed company filter for raw queries (no tenant = no rows).
- About 190 raw queries were converted to it; one real leak was fixed (the reminder command read invoices, shifts, stock and notifications of
  every company inside each company's loop).

## Recommended rollout (when the ops tooling settles)

1. Installer creates two roles: `lab_owner` (migrations, installer, backup) and `lab_app` (web, queue, scheduler; no `BYPASSRLS`).
2. Add the policy plus `ENABLE ROW LEVEL SECURITY` on the seven tables above, in a migration run as `lab_owner`.
3. `CurrentTenant` sets `app.company_id` with `set_config('app.company_id', ?, true)` inside each request/job transaction and on `runAs`;
   `withoutTenancy` sets `app.bypass = 'on'`, which the policy honours only for `lab_app` calls made through that method.
4. Add a second-connection test harness and run the existing Tenancy/Portal/MultiBranch suites against `lab_app`.
5. Feature-flag it (`LAB_RLS=on`) for one release before it becomes the default.
