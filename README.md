# Pathology Lab Software

**A multi-company, multi-branch laboratory information system for pathology labs: from the reception counter to the signed report, the patient's WhatsApp and the books.**

![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)
![React 19](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)
![Inertia 3](https://img.shields.io/badge/Inertia-3-9553E9)
![PostgreSQL 19](https://img.shields.io/badge/PostgreSQL-19-4169E1?logo=postgresql&logoColor=white)

Registration, orders and billing, sample tracking, result entry with verification and approval, laboratory and imaging reporting, printed and online reports, appointments, analyzers, inventory, double-entry accounting and an optional AI decision-support block, in English and Urdu (right-to-left), on one small server.

> Status: pre-release, built for a client demonstration. Read [Status and known limitations](#status-and-known-limitations) before using it with real patients.

## Screenshots

All captured from the running application on synthetic data. More in [docs/screenshots/README.md](docs/screenshots/README.md) (many of those still show the look before this redesign).

| | |
|---|---|
| ![Owner dashboard](docs/screenshots/persona/owner-dashboard-1440.png)<br>**Dashboard**: what needs attention, front-desk numbers, revenue by day | ![New order](docs/screenshots/counter/new-order-basket-1440.png)<br>**New order**: patient, tests, basket, split payment in one screen |
| ![Result sheet](docs/screenshots/lab/sheet-filled-1440.png)<br>**Result sheet**: one grid per order, section progress, keyboard first | ![Ultrasound editor](docs/screenshots/lab/narrative-1440.png)<br>**Imaging reports**: normal text proposed, the reporter edits what differs |
| ![CBC report](docs/screenshots/reports/sample-cbc.png)<br>**Printed report**: flags, ranges, QR verification, signers | ![AI block](docs/screenshots/reports/sample-cbc-ai-page2.png)<br>**AI interpretation block**: bilingual, doctor-accepted, fixed warning |
| ![Users](docs/screenshots/readme/users-1440.png)<br>**Users**: roles and branches of every person, one list | ![Money in and out](docs/screenshots/finance-simple/10-accountant-money-home.png)<br>**Money in / out**: books updated without debits and credits |

## What it does

**Front desk**
- Patient search by phone, MRN, CNIC or name from anywhere (`/` or Ctrl+K); duplicate warnings and merge.
- Households: one phone number shows the whole family; repeat-test badges warn when the same test was done recently.
- Three-step order (patient, tests, pay) with packages, coupons, discounts with approval limits, split payments and refunds.
- Cashier shifts and day close; referrer commissions and payouts.
- Appointments: phone quick-book, calendar, home-collection route sheet, public signed booking links, reminders, optional advance payment.
- Unpriced tests are never invented: a Missing prices screen and a permission-gated price override at the counter.

**Laboratory**
- Samples with barcode labels, collection, receipt, rejection, and branch-to-branch transfers with an A4 manifest.
- One result sheet per order: reference range per age and sex, live flags, delta against the previous value, defaults that stay draft until confirmed, "not performed" with a reason, draft, entered, verified, approved and amended with the reason kept.
- Quality control, inventory, purchase orders and goods receipts.

**Imaging and narrative reports**
- Ultrasound, X-ray, ECG, echo, histopathology and cytology templates with normal text per section, measurements, images and an impression that is never prefilled.
- Department-scoped permissions: imaging is signed with `imaging.*`, laboratory results with `results.*`.

**Reports and delivery**
- A4 PDF through mPDF with branding profiles, three layout presets (Classic, Modern, Compact), letterhead or pre-printed paper mode, split or combined reports, QR verification (date-of-birth or PIN proof for details), patient portal.
- Delivery by WhatsApp (click-to-chat by default, Cloud API from `.env`), patient portal with a single-session login.
- A4 invoices, 80 mm receipts and tube labels.

**Accounting**
- Double-entry books created with every company: chart of accounts (PKR), periods, journal, ledger, trial balance, income statement, balance sheet, cash flow, ageing, branch and department P&L, bank reconciliation, SHA-256 hash chain (optional HMAC).
- Invoices, payments, refunds, shifts, commissions, goods receipts and stock movements post automatically.
- Money in / Money out for receptionists and managers: expenses, other income, supplier and client payments, drawer and bank transfers, with an optional approval limit and undo with a reason.

**Operations**
- Encrypted backups (database, files, `.env`, APP_KEY) with retention, scheduled runs, a restore drill and a restore command; Settings > Backups for single-company installs.
- `lab:upgrade` with a pre-flight and a backup check; versioned releases (`bin/make-release.sh`, `CHANGELOG.md`).
- Move-in tools: CSV import of patients, referrers and opening balances, plus read-only legacy report files; Settings > Import.

**Admin and multi-tenant**
- Many companies on one installation; each with branches, numbering, price lists, letterhead and staff.
- Eleven default roles (two are for portal users), editable per company, plus per-user grant and deny and an "effective permissions" explanation.
- Platform console for administrators with no company: company list, plan, usage, audited "Enter company".
- Reference ranges the lab imports from CSV with a named source; pathologist sign-off screen.

**Integrations**
- WhatsApp Business Cloud API from `.env`; analyzer machine library with flow diagrams, HL7 / ASTM TCP listener, built-in RS-232 serial bridge and file-drop reader; S3 or local storage from `.env`; optional Reverb push notifications. Runs offline: no CDN fonts, scripts or icons (`php artisan lab:check-offline`).

**AI (off by default)**
- Decision support only: never changes a result, flag or status. Three switches (platform, company consent, a provider key), de-identified payload with PHI scrubbing, an ensemble of up to three models, a computed confidence score with its parts, English and Urdu output with a quality guard, and a mandatory doctor Accept / Edit / Reject before anything prints.

**Security**
- See [Security](#security).

## Architecture

- **Stack**: Laravel 13, PHP 8.3+, Inertia 3, React 19 and TypeScript, Tailwind 4, Vite, Spatie Permission and Query Builder, mPDF, Sanctum for the REST API (`/api/v1`).
- **PostgreSQL**, 19 as the primary target (16 and 18 supported), or **MariaDB** 10.11 and newer ([docs/database-mariadb.md](docs/database-mariadb.md)). Schema: 179 tables (189 with the yearly partitions) from 73 raw-SQL migrations with CHECK constraints, partial unique indexes, triggers, `jsonb`, and yearly partitions for `audit_logs` and `stock_movements`.
- **UUID v7 primary keys** generated by the application, so nothing can be enumerated; document numbers (orders, MRN, reports) come from a locked `number_sequences` table.
- **Tenant isolation**: every table carries `company_id` (and `branch_id` on operational tables). Children use composite foreign keys `(company_id, parent_id)`, so a row can never reference another company's row; a global scope fails closed.
- **Access control**: Spatie Permission with teams = company; 177 permissions; per-user denies checked first; menus, buttons and routes derive from the same effective permissions.
- **Code layout**: thin controllers, service and action classes, FormRequests, policies bound to permissions, explicit allow-lists on every index endpoint (Spatie QueryBuilder), multi-table writes in a transaction, append-only audit log protected by a database trigger.
- **Small server**: queue and cache on the database, no Redis needed; a 2 vCPU / 2 GB server is a starting point for **one small lab**, not a many-company host. What was and was not measured is in [docs/deploy.md](docs/deploy.md#1-sizing-what-was-measured-and-what-was-not) and [docs/database.md](docs/database.md).

## Quick start (development)

Requirements: PHP 8.3+ with `pdo_pgsql`, Composer, Node 22, PostgreSQL 19 (or 16 or later). For MariaDB see [docs/database-mariadb.md](docs/database-mariadb.md).

```bash
git clone <this repository> && cd Pathology-Lab-Software
cp .env.example .env                  # DB_* defaults: database pathlab, user lab, password lab
composer install && npm ci
php artisan key:generate

# PostgreSQL: a UTF8 database owned by the role in .env
sudo -u postgres psql -c "CREATE ROLE lab LOGIN PASSWORD 'lab'"
sudo -u postgres psql -c "CREATE DATABASE pathlab OWNER lab ENCODING 'UTF8' TEMPLATE template0"

php artisan migrate:fresh --seed      # schema, permissions, demo company, full test catalog, machine library
npm run dev &                         # or: npm run build
php artisan serve                     # http://localhost:8000
php artisan queue:work                # optional locally; needed for WhatsApp, AI and reminders
```

### Demo logins

`php artisan migrate:fresh --seed` takes one to three minutes. It builds "Demo Lab" with three branches (`MAIN`, `JHR` Johar Town Branch, `DHA` DHA Collection Centre) and three months of invented work: 40 patients, about 100 orders, reports, payments, stock, insurance claims and balanced books. It refuses to run outside the `local` and `testing` environments. If it is interrupted, run it again from the start.

Every login uses the password `demo-password-123`, except the platform super admin.

| Role | E-mail | Sign in at | What to try |
|---|---|---|---|
| Owner | `owner@demo-lab.test` | `/login` | Dashboard, all three branches, roles and settings |
| Branch Manager | `manager@demo-lab.test` | `/login` | Approvals: a discount and a waiver are waiting; day close; cancelled orders |
| Receptionist (MAIN, DHA) | `reception@demo-lab.test` | `/login` | New order, take a payment, today's appointments, open cash shift |
| Receptionist (JHR only) | `reception2@demo-lab.test` | `/login` | Same counter, limited to the second branch |
| Phlebotomist | `phlebotomist@demo-lab.test` | `/login` | Samples waiting for collection, a rejected tube to collect again, home visits |
| Technician (MAIN) | `technician@demo-lab.test` | `/login` | Receive tubes and the transfers from DHA, finish a draft sheet, QC charts |
| Technician (JHR only) | `technician2@demo-lab.test` | `/login` | Worklist of the second branch |
| Verifier | `verifier@demo-lab.test` | `/login` | Verify entered results; approving is not offered |
| Pathologist | `pathologist@demo-lab.test` | `/login` | Approval queue, log the call for a critical value, release a report, own signature |
| Radiologist | `radiologist@demo-lab.test` | `/login` | Ultrasound waiting for verification, X-ray waiting for approval |
| Accountant | `accountant@demo-lab.test` | `/login` | Ledger and reports, expenses, insurance claims at every stage, commissions |
| Store Keeper | `store@demo-lab.test` | `/login` | Low stock, a batch about to expire, purchase orders to receive |
| Patient | `patient@demo-lab.test` | `/portal/login` | Own reports over several visits |
| Referring Doctor | `doctor@demo-lab.test` | `/doctor/login` | Reports of referred patients |
| Platform super admin | `superadmin@lab.test` | `/login` | Platform console, audited "Enter company". Its password is `super-admin-demo-123`, changed at the first sign-in |

Set `APP_URL` to the address you really open: the QR codes and links printed on reports use it.

To use your own super admin instead of the demo one, set `SEED_SUPERADMIN_EMAIL`, `SEED_SUPERADMIN_PASSWORD` (min 12 chars) and optionally `SEED_SUPERADMIN_NAME` in `.env` before seeding. In production there is no default: with the keys empty no super admin is created; run `php artisan lab:superadmin` (prompts for e-mail and password, idempotent, never prints the password). Create other staff at Settings > Users. For a 10-branch, many-role scenario on a throw-away database: `php artisan db:seed --class=Database\\Seeders\\MultiBranchScenarioSeeder` (prints its accounts and password). To see the platform console, create a platform administrator as shown in [docs/guides/going-live.md](docs/guides/going-live.md).

A fresh demo seed contains 1,170 tests (761 laboratory, 341 imaging, 68 narrative), 1,745 parameters, 1,368 reference-range rows, 69 packages, 57 narrative templates and 447 machine models. 783 of the 1,170 tests carry a reference price (462 laboratory, 291 imaging, 30 narrative; no package has one); the other 387 tests and all packages show on the Missing prices screen by design.

## Testing

```bash
createdb -E UTF8 -T template0 pathlab_test       # empty; the tests migrate it
php artisan test
vendor/bin/pint --dirty                           # code style (CI runs `pint --test`)
npm run typecheck
```

**Running the suite on PostgreSQL 19.** `phpunit.xml` forces only `DB_CONNECTION=pgsql`; host, port, database, user and password default to `127.0.0.1`, `5432`, `pathlab_test`, `lab`, `lab` and are overridden by real environment variables. Several PostgreSQL versions can run side by side, so name the one you mean:

```bash
psql -h 127.0.0.1 -p 5433 -U lab -d postgres -c "CREATE DATABASE pathlab19_test ENCODING 'UTF8' TEMPLATE template0"
DB_PORT=5433 DB_DATABASE=pathlab19_test CACHE_STORE=array php artisan test
DB_PORT=5433 DB_DATABASE=pathlab19_test php artisan test tests/Feature/Ops    # one folder
```

Use a throw-away database: the test traits run `migrate:fresh` on it. Tests that need committed data (the backup round trip) create and drop their own scratch databases, so the role needs `CREATEDB`; they skip with a reason when `pg_dump` / `pg_restore` are not installed. The maintainers ran the suite on PostgreSQL 19 and 16, not on 18. There are about 1,860 test cases in 204 files covering tenancy, permissions, billing, results, accounting, appointments, analyzers, AI and security; HTTP calls to WhatsApp, AI providers and S3 are faked. Browser scripts in `tests/e2e` (Playwright) produced the screenshots.

## Deployment

One small server (2 vCPU / 2 GB): nginx + PHP-FPM or Docker Compose, a queue worker, the scheduler, an optional analyzer listener, backups and the full `.env` reference are in [docs/deploy.md](docs/deploy.md). Going live with a real lab (first company, catalog, branches, prices, ranges, branding): [docs/guides/going-live.md](docs/guides/going-live.md).

## Documentation

Everything is indexed in [docs/README.md](docs/README.md). Setup guides: [going live](docs/guides/going-live.md), [roles and permissions](docs/guides/permissions-and-roles.md), [accounting in plain words](docs/guides/accounting-simple.md), [WhatsApp](docs/guides/whatsapp.md), [analyzers](docs/guides/analyzers.md), [S3 storage](docs/guides/storage-s3.md), [AI interpretation](docs/guides/ai-interpretation.md), [backup and restore](docs/guides/backup-restore.md), [moving in from an old system](docs/guides/data-migration.md), [upgrading](docs/upgrade.md). Reference: [database](docs/database.md), [reference ranges](docs/reference-ranges.md), [analyzer machine list](docs/analyzer-machines.md), [API contracts](docs/api), [design decisions](docs/superpowers/specs/2026-12-17-addendum-decisions.md).

## Useful commands

| Command | Purpose |
|---|---|
| `lab:seed-catalog <company-id\|all> [--refresh] [--dry-run]` | load or correct the standard test catalog |
| `lab:import-prices <company> file.csv` | import a `code,price` price list |
| `lab:ranges-template`, `lab:import-ranges`, `lab:ranges:report` | reference-range template, import, coverage by source |
| `lab:upgrade-roles [--company=] [--dry-run]` | add new stock permissions to untouched default roles |
| `lab:upgrade [--check] [--skip-backup-check] [--catalog]` | one-command upgrade after deploying new code ([docs/upgrade.md](docs/upgrade.md)) |
| `lab:backup`, `lab:backup:verify`, `lab:restore <archive> --to-new-database=name` | encrypted backups, restore drill, restore ([guide](docs/guides/backup-restore.md)) |
| `lab:import patients\|referrers\|opening-balances\|legacy-reports file --company= [--dry-run]` | move in from an old system ([guide](docs/guides/data-migration.md)) |
| `lab:seed-chart`, `accounting:backfill`, `accounting:verify-ledger` | books provisioning, posting of existing documents, hash-chain check |
| `analyzer:listen`, `analyzer:watch`, `analyzer:serial-bridge`, `analyzer:seed-library` | instrument interfaces and machine library |
| `whatsapp:check [--offline]` | verify WhatsApp configuration |
| `lab:notify-reminders`, `appointments:send-reminders` | scheduled reminders |
| `lab:check-offline` | fail if any view or asset loads an external host |
| `lab:db:health`, `lab:partitions:maintain` | database health and yearly partitions |
| `lab:reports:samples` | render sample report PDFs from synthetic data |

## Security

- Tenant isolation by global scope, composite foreign keys and per-module cross-company tests; fail-closed when no company is resolved.
- Patient phone, CNIC and email are encrypted at rest with blind-index columns for search; report PDFs, images and signatures are stored encrypted and served only through short-lived signed links checked against tenant and permission.
- Staff login throttling, password policy, optional two-factor, encrypted sessions, forced temporary-password change, patient portal with single active session and lockout.
- CSRF on all state-changing routes, strict CSP and HSTS headers, signed public links (QR verification, appointment links) with lifetime attempt limits, rate limits per route and per API token.
- Append-only audit log (database trigger blocks update and delete); patient data is never written to logs or notification payloads; AI payloads are de-identified and the exact payload is stored encrypted.
- Optional HMAC seal on new ledger entries; bank numbers encrypted.
- Two internal security reviews with a regression test for every finding: [docs/security/review-2.md](docs/security/review-2.md). These are the project's own reviews, not an independent penetration test.

## Status and known limitations

Be explicit about what is and is not established:

- **Clinical content needs a pathologist.** Reference ranges, units, critical limits, turnaround times, interpretation text and every report and imaging template are seeded as `needs_review`. Nothing is marked verified until a person declares it. Only a subset of ranges is seeded (132 of 720 numeric parameters have a numeric range on a fresh seed; the rest are text placeholders such as "per manufacturer insert"); each lab imports its own sourced ranges ([docs/reference-ranges.md](docs/reference-ranges.md)). Sign-off checklist: [docs/catalog-review-checklist.md](docs/catalog-review-checklist.md).
- **Reference prices are placeholders.** The 783 seeded prices were derived from public lab list prices (median of the labs that list the test, in practice mostly one lab) ([docs/pricing/README.md](docs/pricing/README.md)); labs must review and replace them before charging patients.
- **Analyzers are untested on hardware.** The listener, serial bridge, file-drop reader and mapping are covered by automated tests with synthetic messages. None of the 447 library entries was tested against a real instrument, and vendor links are unchecked. Results are push only: no worklist download or host query, no DICOM.
- **Docker files are untested.** `Dockerfile` and `docker-compose.yml` have not been built or run by the maintainers.
- **AI is decision support only.** It has not been clinically validated; providers were exercised with faked responses, not live accounts. A doctor must accept any text before it can print, and the warning cannot be removed.
- **WhatsApp and S3** are tested against faked HTTP only. Moving existing files to S3 needs a manual copy first ([docs/guides/storage-s3.md](docs/guides/storage-s3.md)); the `lab:storage:migrate` command does not cover that case.
- **Gaps in the product**: PostgreSQL 18 has not been run by the maintainers; there is no structured import of historical results (only read-only legacy report files, see [docs/guides/data-migration.md](docs/guides/data-migration.md)); the backup screen is for single-company installs and the platform operator; the release archive and the GitHub Actions workflow have not been exercised on a client machine or on GitHub. The audit log viewer (`/audit`) and the platform console, including a create-company screen (`/platform/companies/create`) and plan editing, exist.
- **Accounting** follows double-entry rules and is checked by tests, but has not been reviewed by a chartered accountant.
- **Screenshots** were captured during development and may differ slightly from the latest build, especially the navigation; the early dashboard sample uses hard-coded figures.
- **License**: proprietary, all rights reserved (see `LICENSE`). Open-source dependencies keep their own licences.

## Contributing

Run `vendor/bin/pint --dirty`, `php artisan test` and `npm run typecheck` before sending changes. New permissions must be added to `PermissionCatalog` and, for existing companies, to the upgrade path in `DefaultRoles`.
