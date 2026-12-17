# Pathology Lab ERP — Design

Date: 2026-12-17 · Status: awaiting approval

## Intent
A complete pathology-lab management system (LIS + billing + inventory), sold
as SaaS: one company or many, each with branches. Built by one developer
(Ali) with specialist Claude agents. Reference products: drlogy plus (not
reachable from the build environment, so general lab workflow is used) and
the Apple-style look of ERP / Moon Trader dashboards.

Why rebuild: the current schema (20 migrations) has no orders, billing,
tenancy or result workflow, and has structural bugs (listed under "Gaps fixed").

## Goals
- Full lab flow: register patient → order tests/packages → collect sample →
  enter result → verify/approve → print/email/WhatsApp report → bill → pay.
- Multi-company, multi-branch, with data isolation per company and branch.
- Roles and permissions per company (Spatie), with API-side filtering via
  Spatie Query Builder.
- Everything a good lab product has (see Modules).
- Data integrity first: PostgreSQL constraints, transactions, audit trail.

## Non-goals (v1)
- Analyzer/HL7/ASTM live integration (tables are prepared; driver is phase 9).
- Patient mobile app (a patient portal page is optional, phase 9).
- Full general-ledger accounting (we keep cash book, receivables, commission payouts).
- Database-per-tenant.

## Anti-goals
- A UI that looks like a stock admin template. Must feel like Apple design:
  generous whitespace, SF-style type, soft surfaces, restrained colour.
- Business rules living only in React. Every rule is enforced server-side and, where possible, in the database.

## Constraints
- Laravel 13 (latest, PHP 8.3+), Inertia 3 + React + TypeScript, Tailwind.
- Spatie `laravel-permission` (teams = company) and `laravel-query-builder`.
- PostgreSQL 18/19 in production. The sandbox has 16, so migrations avoid
  18-only features (no native `uuidv7()`), and are verified on 16 here.
- Real transactions around every multi-table write; locked sequences for
  gapless document numbers.

## Approaches considered
1. **Single database, `company_id` + `branch_id` columns** (chosen). Simple to
   sell, back up and report on; isolation by global scope + composite FKs.
2. Database/schema per company. Strongest isolation, but migrations, backups
   and cross-company admin all multiply; overkill for first sales.
3. Row-level security only. Strong, but hard to debug and awkward with
   Laravel pooling; kept as a later hardening option.

Frontend: Inertia + React (chosen) over a separate SPA + API: one deploy,
Laravel auth/session, no duplicated routing. Existing Jetstream/Livewire
scaffold is dropped; a fresh Laravel 13 app replaces it in this repo.

## Tenancy and security
- `companies` → `branches`. Users belong to a company; `branch_user` limits
  which branches they can work in; a "current branch" is chosen at login.
- Every tenant table has `company_id`; operational tables also `branch_id`.
  Child tables carry `company_id` and use composite foreign keys
  `(company_id, id)` so a row can never point at another company's parent.
- A global Eloquent scope applies company/branch filters; tests assert that
  cross-company reads and writes fail.
- Roles/permissions are Spatie teams keyed by company, seeded with defaults:
  Owner, Branch Manager, Receptionist, Phlebotomist, Technician, Pathologist,
  Accountant, Store Keeper. Permissions are granular
  (`orders.create`, `results.verify`, `invoices.void`, …).
- Audit log for every create/update/delete on clinical and money tables
  (who, when, branch, old/new JSON). Results are never overwritten:
  corrections go to `result_amendments`.
- Soft deletes on masters and patients; clinical/financial rows are voided,
  not deleted. Sensitive fields encrypted at rest where practical.

## Modules and tables
All ids are `bigint generated always as identity`; orders, invoices and
reports also expose a public ULID. Money is `numeric(14,2)`.

**Platform:** companies, branches, users, branch_user, roles/permissions
(Spatie), settings, number_sequences (per branch + type + year, row-locked),
audit_logs, notifications_log, file attachments.

**Lab masters:** departments, categories, units, sample_types, containers,
methods, specimen_rejection_reasons, price_lists (+ price_list_items, for
walk-in, corporate and referrer-specific prices).

**Test catalog:** tests (code, department, sample type, container, TAT,
fasting/preparation, price), test_parameters (heading/group, unit, result
type numeric|text|option|formula, decimals, order), parameter_options,
reference_ranges (sex, age_min_days, age_max_days, low, high, critical_low,
critical_high, text range, effective dates), packages (profiles/panels) +
package_items, interpretations, comments, print_notes, report_templates.

**Parties:** patients (MRN per company, sex enum, dob as source of truth,
CNIC/phone/email, alert flags as booleans), referrers (doctors/hospitals)
with commission rules, collection_centres, corporate_clients.

**Orders and samples:** orders (walk-in | home collection | centre | corporate,
status), order_items (test or package, price snapshot, discount), samples
(barcode, collected/received/rejected, by whom), sample_items (which items
use which sample), home_collection_visits (address, phlebotomist, slot).

**Results and reports:** results (value, numeric value, flag H/L/critical,
reference-range snapshot, status entered → verified → approved, who/when),
result_amendments, reports (versioned PDF via mPDF, signed by pathologist),
report_deliveries (print/email/SMS/WhatsApp, status).

**Billing:** invoices, invoice_items, payments (cash/card/bank/wallet),
refunds, discounts with reason and approver, due balance per patient/client,
cashier_shifts and day closing, referrer_commissions + commission_payouts.

**Inventory and quality:** items, suppliers, purchase_orders (+ lines),
goods_receipts, stock_batches (expiry), stock_movements (append-only
ledger), test_consumables (reagent per test), low-stock/expiry alerts,
instruments + maintenance_logs, QC materials/runs (Levey-Jennings),
analyzer_test_maps (prepared for phase 9).

**Analytics:** dashboards for revenue, test volume, TAT, referrer
performance, outstanding dues, stock, critical results.

## Gaps fixed from the current migrations
- No link between patient, sample and result → orders/order_items/samples/results chain.
- Two overlapping catalogs (`tests` vs `test_titles/headings/parameters`) → one catalog.
- `unit_id … cascadeOnDelete` on parameters (deleting a unit deletes parameters) → restrict.
- Reference range: free-text age group, `M/F` vs patient `Male/Female`, no critical values → numeric age in days, one sex enum, critical limits.
- `age` stored with `dob`; `Yes/No` enums → derived age; booleans.
- Result as free string with no status/author → typed value, flags, status, audit.
- No price, discount, invoice, payment, commission, stock.
- Nullable foreign keys and names everywhere; no unique keys or indexes → NOT NULL where required, partial unique indexes (`WHERE deleted_at IS NULL`), CHECK constraints, indexes on every FK and common filter.
- `comments`/`interpretations`/`print_notes` unlinked → attached to tests/reports.

## UI direction
Apple-like: light and dark themes, large type, soft cards, sidebar with
branch switcher, command palette (⌘K), fast tables with Spatie-driven
filter/sort/include, print-ready report designer. Responsive for a
reception tablet. Urdu/English report text supported (RTL aware).

## Delivery phases
0. Fresh Laravel 13 + Inertia/React/TS scaffold, PostgreSQL, CI, agents.
1. Tenancy, auth, roles/permissions, audit.
2. All migrations, models, factories, seeders (this schema, transactional, tested on PG).
3. Masters and test catalog, price lists, packages.
4. Patients, referrers, orders, samples, home collection.
5. Result entry, verification, amendments, reports/PDF, delivery.
6. Billing, payments, shifts, commissions.
7. Inventory, instruments, QC.
8. Dashboards and analytics.
9. Analyzer integration and patient portal (optional).

## Specialist agents (`.claude/agents/`)
- **db-architect** — schema, constraints, indexes, migrations, PG behaviour.
- **laravel-backend** — models, services, policies, Spatie wiring, tests.
- **react-ui** — Inertia pages, Apple-style design system, accessibility.
- **lab-domain-reviewer** — clinical correctness (ranges, flags, critical values, workflow).
- **qa-tester** — Pest tests, tenant-isolation tests, transaction/concurrency tests.
- **security-reviewer** — authorisation, PHI exposure, audit coverage.
Each phase: db-architect/backend build, domain-reviewer and qa check, and
Ali is told after each phase. Blocking problems are sent to Ali's phone as a
push notification.

## Decisions left to the builder
Exact column names and index choices; Pest vs PHPUnit details; PDF layout;
which Spatie extras are needed (e.g. activity log vs own audit table: own
table chosen unless a package clearly saves work).
