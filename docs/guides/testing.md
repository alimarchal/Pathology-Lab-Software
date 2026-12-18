# Testing guide

The suite has two layers: PHPUnit (about 180 test files, class style) and Playwright browser scripts (`tests/e2e/*.mjs`). Both run on PostgreSQL only. SQLite is not supported: the schema uses generated columns, partial unique indexes, row locks and `jsonb`.

## 1. Run the PHP tests on PostgreSQL

`phpunit.xml` reads the connection from the environment (host 127.0.0.1, user `lab`, password `lab`, database `pathlab_test` by default; only `DB_CONNECTION=pgsql` is forced).

```bash
# a throw-away database, UTF8 on template0
psql postgresql://lab:lab@127.0.0.1:5433/postgres -c "create database lab_test encoding 'UTF8' template template0"

export DB_PORT=5433 DB_DATABASE=lab_test CACHE_STORE=array
vendor/bin/phpunit tests/Feature/Billing
php artisan test --filter=PaymentRulesTest
```

Notes:

- Tests use `RefreshDatabase`; the first run migrates the database. Use a database of your own when several people or agents share one server, because the real-process concurrency tests truncate tables.
- If an older checkout forces the port in `phpunit.xml`, copy the file, change `DB_PORT`/`DB_DATABASE` there and run `vendor/bin/phpunit -c your-copy.xml`.
- `CACHE_STORE=array` is required: the rate-limit tests count hits in the cache.
- The output is a one-line JSON summary (`{"tool":"phpunit","result":"passed","tests":89,...}`); add `--testdox` for names. A failing run prints the failures first.
- No real network is used. Mail, SMS, WhatsApp and the AI provider are faked in the tests.

### Layout (`tests/`)

| Folder | What it covers |
| --- | --- |
| `Feature/Billing`, `Feature/Lab`, `Feature/Results`, `Feature/Reports` | The counter and bench workflow: payments, refunds with maker-checker, discounts, day close, invoice numbering, results, reports |
| `Feature/Mis`, `Feature/Accounting`, `Feature/Insurance` | Reporting and books, claims |
| `Feature/Portal`, `Feature/DoctorPortal`, `Feature/Feedback` | The patient portal, the referring-doctor portal and the public feedback link |
| `Feature/Security`, `Feature/Tenancy`, `Feature/MultiBranch`, `Feature/Rbac`, `Feature/Access` | Cross-company and cross-branch isolation, permission denials |
| `Feature/Install`, `Feature/Ops`, `Feature/Schema` | Installer, operations tooling, database invariants |
| `Support/` | Builders (`LabFixture`-style helpers), plus worker scripts that the concurrency tests start with `proc_open` (`order_worker.php`, `payment_worker.php`) |
| `e2e/` | Browser scripts, see below |

Conventions: one class per scenario area, names say the rule (`test_a_payment_after_midnight_in_the_labs_own_timezone_belongs_to_that_local_day`), every happy path has a negative twin, and a real-concurrency test uses separate PHP processes (an in-process fake cannot show a lost update).

## 2. Run the whole suite in chunks

A single process that runs about 1,700 tests has been seen to die with `Premature end of PHP process` (memory growth over many boots of the application). The tests pass when run individually or by folder, so run by folder:

```bash
export DB_PORT=5433 DB_DATABASE=lab_test CACHE_STORE=array
for d in tests/Feature/*/ tests/Unit; do
  [ -d "$d" ] || continue
  echo "== $d"; vendor/bin/phpunit "$d" || exit 1
done
```

Large folders can be split further with `--filter` or by file. Paratest is not installed here; if you add `brianium/paratest`, give every worker its own database (the real-process tests truncate tables) and run `vendor/bin/paratest --parallel`. Raising `memory_limit` (`php -d memory_limit=2G vendor/bin/phpunit ...`) also helps but chunking is the dependable fix.

## 3. Browser (Playwright) scripts

All scripts are plain node files, run with `node tests/e2e/<name>.mjs`. They need:

1. A seeded database: `DB_DATABASE=cp_e2e php artisan migrate:fresh --seed` (Demo Lab, `owner@demo-lab.test` / `demo-password-123`).
2. The app served against that database, for example
   `DB_PORT=5433 DB_DATABASE=cp_e2e CACHE_STORE=array QUEUE_CONNECTION=sync APP_URL=http://127.0.0.1:8941 PHP_CLI_SERVER_WORKERS=6 php artisan serve --port=8941`
   (`APP_URL` must match `BASE_URL`: the QR code and the portal address printed on reports use it).
3. `npm run build` done (or a private build; never overwrite a build somebody else is using).
4. `BASE_URL` and `DB_URL` (psql URL of the same database) in the environment. The scripts use `psql` to seed personas and to read ids.
5. Chromium: Playwright's own download, or `CHROME_PATH=/usr/bin/google-chrome`.

Each script's header comment lists what it walks through and what it asserts. Most assert no console errors or failed requests, no horizontal overflow and screenshot to `docs/screenshots/<area>/`. Scripts exit with code 1 when a check fails.

### Critical path: `tests/e2e/critical-path.mjs`

```bash
BASE_URL=http://127.0.0.1:8941 DB_URL=postgresql://lab:lab@127.0.0.1:5433/cp_e2e RESET_DB=1 node tests/e2e/critical-path.mjs
```

Additional needs: `pdfinfo`, `pdftotext`, `pdftoppm` (poppler-utils) and `zbarimg` (zbar-tools) for the PDF, page count and QR checks. `RESET_DB=1` truncates patients, orders, payments and shifts so the script can be repeated on the same private database; never set it on a real one.

It signs in as Receptionist, Phlebotomist, Technician, two Pathologists, Accountant, Owner and the patient (separate browser contexts) and walks the whole journey: register a patient and a family member on the same phone, order CBC + HbA1c + a package, partial then full payment, invoice/receipt/label PDFs, collect and receive, CBC grid with a prefilled default and one critical value, critical call, verify, approve, report PDF (type, pages, QR, only entered values), patient portal first login with forced password change and single session, amendment with a second approver and a new report version, refund (maker-checker), day close, trial balance. It checks 390x844, 768x1024 and 1440x900 for horizontal scroll and saves 1440 and 390 screenshots to `docs/screenshots/critical-path/`.

### Other scripts

`counter`, `lab`, `persona`, `household`, `appointments`, `transfers`, `accounting`, `finance-simple`, `doctor-portal`, `insurance`, `integrations`, `analyzer`, `machine-library`, `ranges`, `narrative`, `installer`, `navigation*`, `ux-*`, `urdu-fonts`, `branding-presets` and others live in `tests/e2e/`. Each starts with a header comment that gives its exact command line, the database it expects and what it asserts; read it before running. Some scripts truncate patient data of their database (`counter.mjs` does), `installer.mjs` drives `/install`, and helpers in `tests/e2e/support/` (fake WhatsApp, fake AI provider, accounting seed) are started or imported by the scripts that need them, so no real network is used. Run them against a private database and a private server port, never one you care about.

## 4. Static checks

```bash
npx tsc --noEmit            # or: npm run typecheck
vendor/bin/pint --test <files>   # format only the files you touched
```
