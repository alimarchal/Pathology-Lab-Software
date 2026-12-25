# Changelog

All notable changes to this project are written here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [Semantic Versioning](https://semver.org/). The only date this file claims is the date of the work session that
wrote it (2026-12-18); earlier waves were built over the preceding days and are not dated individually here (see `git log`).

## [Unreleased]

### Added

- **MariaDB.** The application also installs and runs on MariaDB 10.11 or newer (`DB_CONNECTION=mariadb`); PostgreSQL stays the main database. See docs/database-mariadb.md for how it works and what differs.
- **Months are closed by the main accountant.** Closing, opening and locking a month touches every branch, so it now needs the permission and work in all branches. A branch asks for a closed month under Books > Periods, with a reason; the main accountant opens it or declines, and both sides are notified.
- **Up to three signatures on the report.** Settings > Approval & signatures: choose three people and switch each one on or off; only the active ones print. A person who did not approve the results gets an empty line, never a signature image, and an approver who is not printed is named in the line below.
- **Issue report button.** On the result screen and the order page, for people who may sign reports: it appears when a test is fully approved and makes the final PDF; corrected results ask for a reason and make an amended version.
- **AI analysis per test.** Press Analyse with AI: a specialist for the test's department (haematologist, chemical pathologist, ...) reads the results with the patient's last two released values, in a few seconds and without a queue worker; you can leave the page meanwhile. The same values are never sent twice. The printed block is short and white, in both languages or one, shows the AI confidence, and can be added to a report that is already issued without a new version. Automatic analysis is a super-admin switch, off by default. The AI terms have a new version, so labs accept them again.
- **Kinds of discount and free of charge.** Settings > Discounts: the lab's own kinds, each with a ceiling, and how much each role gives without approval. The limit written on a person is now enforced (it was shown but ignored). Small discounts on one invoice count together. A fully free invoice is settled at once.
- **Dues.** Money > Dues: who owes how much, take one payment over several invoices, note a promise to pay, remind on WhatsApp.
- **Language of the AI text on one report** now also works when the AI itself is set to one language.
- **Large graph on the report** for tests with one to three values (HbA1c, TSH ...) when there are earlier results; left out when the page has no room. Switch at Settings > Report extras.
- **New dashboard, menu and settings** in the IMS style: four numbers and one work list, groups that open and close smoothly and remember it, settings in plain sections with a search that finds a single setting and one Save bar.
- **Days start at the lab's own midnight** in every list filter (they started at midnight UTC, 5 am in Pakistan). "Overdue" means the same on the dashboard, in Billing and in Dues.
- **Invoices** name the kind of discount and the insurer's share; free ones are stamped FREE, void ones ask for nothing.
- **Printing faults fixed:** headings left alone at the foot of a page, one label printing on two, login box on a page of its own on A5, cut names.
- **Guide in the app** (the `?` in the top bar): 40 topics in English and Urdu with pictures, opened at the current screen, only what the person's permissions allow, and a PDF manual in each language. Rebuild: `docs/guides/client/README.md`.
- **Patient's online login at the desk:** the patient page gives a new password, unlocks or switches the login off.
- **Repaired screens:** Lists page layout, column headers that could not reverse the order, empty department lists for some roles, code words on the AI and notification lists, mixed Urdu/number text, cut names on phones. People who approve discounts without billing rights have a menu entry.
- **Eight report templates.** Settings > Report design > Templates: Standard (the default), Centred, Corporate, Elegant, Two columns, Boxed, Hospital and Slim, each a header and footer around the lab's own words, logo and colour; thin lines only. The thick bar of the standard letterhead is now one thin line.
- **AI text for the patient.** The advice under it now says to show the report to a qualified doctor and can be reworded in Settings; one language uses the full width; an optional short line names the city; what the doctor accepts prints by itself, in the preview too.
- **AI is only for those who were given it.** Without the permission nothing of it is visible or reachable, for managers and owners too; the Branch Manager role no longer includes it in new labs.
- **Labs with one or two people.** Switches to let a person verify and approve what they typed.
- **Real Nastaliq on paper.** Noto Nastaliq Urdu and the new choice Gulzar print properly joined (needs `hb-view` on the server), with a font and line-spacing choice for paper. Values inside Urdu sentences keep their order.
- **Verify and approve in one step**, a switch for the note about unreviewed ranges, and the portal login on invoices only (or on reports too).
- **Easier patient portal.** Six-digit passwords that keep working (a switch brings back the forced change), one plain list with the latest visit first, search, Open and PDF.
- **Earlier results on the report.** When a patient comes again for the same test, the values of the last two visits print beside today's result, each under its date, with a small line graph per result. Settings > Report extras: last 2 visits (default), last visit only, or none; graph on or off. Only released results of older visits are used, and nothing changes at result entry.
- **Searchable dropdowns everywhere.** Every dropdown opens a list with a search box (keyboard: type, arrows, Enter, Escape). Filters that accept several values use the same list with ticks.
- **Week timetable for appointments.** The calendar opens on the week (one column per day); pressing a free hour books it. The day view with rooms, scanners and routes is one press away.
- **Centred dialogs instead of side panels.** All forms open in the middle of the screen; the size follows the screen and the form (two columns when a form is long). Booking an appointment shows the patient on one side and the days and times on the other.
- **Urdu font switch.** Settings > Urdu font: turn the lab's font off and every computer and phone shows Urdu in its own font (nothing is downloaded). Printed documents keep the lab font.
- **Simpler list filters.** Quick ranges (today, this week, this month), one row for search, quick choice and filters; the panel closes after Apply.
- **Verifier role and approval switch.** A person who verifies may also approve when the lab turns on "Whoever verifies may also approve" (Settings > Approval & signatures, off by default). Approving one's own entries is a separate switch.
- **Paper choices for invoices and receipts.** A4, A5, thermal 80 mm or 58 mm, portrait or landscape, colour or black and white (Settings > Printing). The lab report layout is unchanged.
- **Complete demo lab.** `migrate:fresh --seed` creates a login for every role and three months of activity made through the application's own services.
- **Sample numbering.** Settings > Sample numbering: automatic, scan-a-pre-printed-tube or scan-every-time modes; format builder (`{BRANCH} {YY} {YYYY} {MM} {DD} {SEQ:n}`) with yearly / monthly / daily / never restart in the lab time zone, starting number, optional letter per tube type, per-branch override, live preview and analyzer-length warning. New permission `samples.edit_barcode` to renumber a tube (audited, label reprinted). Guide: `docs/guides/sample-numbering.md`.

### Changed

- **Urdu text sits on one line with icons, numbers and English names.** Words are centred in their line, numbers and English keep the normal screen font, and fields are tall enough for the high letters.
- **The booking dialog uses most of the screen** and grows with it; hours that are over are no longer listed.
- The automatic tests on GitHub run in six parts at the same time.
- **Dialogs, side sheets, menus and the search box use the frosted look of the IMS app:** blurred, dimmed page behind; translucent panel; larger corners; a bottom sheet on phones; confirmations with an icon and centred text; Cancel before the main button everywhere. The accent blue is the IMS one.
- **Reports are now one per ordered test by default.** With no `reports.split` setting the lab prints `per_test` (was `combined`): a visit with CBC + Lipid Profile + Ultrasound gives three reports, each with its own number (`{branch}-{order no}-{TEST code}`), signers, QR, release gate, delivery and PDF. A panel or package is one test line, so one report. The invoice and receipt stay one per order, with one online-access login. `combined` and `by_department` remain selectable in Settings (company, branch, per-department overrides); a lab that chose a mode keeps it. `GET /reports-split` also returns `built_in_default`.
- Report lists for the UI (`reports.groups`, the `bundle` of `reports.show`) now also carry `status`, `signers` (names) and `urls` (`view`, `print`, `download`) per report; report rows carry `urls`.
- **Result sheet shows one test at a time.** Tabs carry the progress of each test; Enter on the last row moves on to the next test. "Preview PDF" opens a draft of the report that holds the open test.
- The dashboard keeps two charts in view; payment mix, top tests, sample journey and branch comparison open under "More charts" and are loaded only then.
- **Every screen follows one simple style:** left menu by area, plain lists with quick filters, one main action per page, less used actions behind "...". Settings are grouped on one page.
- The orders list filters by one status at a time.
- Links to a patient or an invoice are shown only to people who may open them.

### Fixed

- **Journal of all branches** opens fast on big books: the list sorted every entry for every page (200,000 entries: 0.2 s for the first page, 2 to 5 s far back; now under 0.05 s). One new index.
- **Bank account of the whole company.** Its open lines, balances and reconciliations, and the audit row of a reconciliation, showed every branch's money to an accountant or manager of one branch. In a lab with several branches it is now reconciled by someone who works in all of them (permission `branches.view_all`).
- **Contra accounts on the statements.** Owner's drawings and accumulated depreciation were added to equity and assets instead of taken off, so the balance sheet did not balance after cash was taken out of the drawer; a contra account opened under Revenue or an expense group was added to its section. Old entries are unchanged; the reports now show them right.
- **Bills and payments at the same moment** no longer cancel each other ("deadlock detected"): everything that posts to the books now queues at the ledger before it takes a document number or a row. Same for stock issues, shift closing, refunds, payouts and insurer payments.
- **Counter: Enter adds the best match.** A mouse resting over the test list no longer changes which row Enter adds.
- **A package without a price is no longer sold for 0.** It shows "Price needed", like a test; a manager may type the price.
- The test suite runs on a checkout that was never installed (GitHub): the installer's temporary session and queue settings no longer reach the tests, and the installer's time limit no longer ends a command-line process.
- Request limits count each action on its own. All "N per minute" limits of a signed-in person shared one counter, so opening reports quickly could refuse a journal reversal with "Too many attempts". The limits themselves are unchanged; portal account and public pages keep the shared counter.
- Lab-wide settings are saved for the whole lab whatever branch is open. Before, "block approval while ranges are unreviewed" and the default paper size chosen in the print preview reached only the current branch, and the block could not be switched off again. A migration moves rows already saved on a branch to the lab (the block stays on if any branch had it on).
- **Earlier results in another unit** are converted to the current unit, or printed with their own unit when no conversion is defined, on the report's previous column, the trend chart and the delta check. Reports issued before this change are not altered.
- Times written by the application were off by the server's own time zone when PostgreSQL did not run in UTC. New rows are correct; existing rows are not changed.
- The switches for "ready to verify", "ready to approve" and "approval requested" notifications now work.
- `FILESYSTEM_DISK=s3` was ignored while `LAB_PHI_DISK_DRIVER`, `LAB_PRIVATE_DISK_DRIVER` and `LAB_PUBLIC_ASSETS_DISK_DRIVER` stood empty in `.env`, as they do in `.env.example`: files stayed on the server. **Before upgrading such an install**, either copy the existing files to the bucket (`docs/guides/storage-s3.md`) or set those three lines to `local`.
- An empty token lifetime in `.env` no longer makes API tokens expire at once.

## [3.0.0] - 2026-12-19

First numbered release of the Pathology Lab ERP / LIS (supersedes the 1.0.0-rc.1 candidate; version 3 is the owner's chosen number).
Supervised pilot use only: ranges and report templates still need pathologist / radiologist sign-off, and analyzers, WhatsApp, SMS, S3
and AI providers have not been run against real services (see `docs/feature-status.md`).

### Added

- **Digital signature stamps.** Per-signer upload or drawn signature, consent, auto-apply only on reports that signer approved, lab-wide switch, audit trail. Guide: `docs/guides/digital-signature.md`.
- **Clinical sign-off gate.** Unreviewed reference ranges and templates are marked on the sheet and the printed report (EN/UR footer); optional block on approval; Settings > Clinical sign-off.
- **Tenant safety net.** `forCompany()` scope on raw queries, guard test over every raw query, RLS evaluation (`docs/security/rls-evaluation.md`), CSP enforced by default in production.
- **Operations.** Encrypted backup and restore, `lab:upgrade`, data import wizard, release packaging, CI workflow.
- **Report gallery.** 38 sample orders across all categories with numbered screenshots (`docs/screenshots/report-gallery/`).

### Fixed

- Signature and AI-review times now use the lab time zone (they were UTC).
- AI notes containing Urdu line breaks no longer crash report PDF generation.
- AI interpretation prints by default when the doctor accepts it with "Print on report" (can be switched off per lab).
- An amended result that becomes newly critical now needs a new read-back call.
- Day-close totals use the lab time zone; feedback ratings no longer leak across branches.
- Result-entry grid rows have more vertical space (single separator line).

### Known limits

- No real PDF certificate signature (visible stamp, reference and QR only).
- Typing a value equal to a lab default leaves the row a draft until the section is confirmed.
- An amended result keeps printing the old value on the released report until a new version is issued.
- Many parameters have no seeded reference range; blank space remains at the bottom of page 1 on some reports.

## [1.0.0-rc.1] - 2026-12-18

First release candidate. It is a candidate, not a finished product: see "Known limits" below and `docs/feature-status.md`.

### Added

- **Core (waves 1 and 2).** Multi-company, multi-branch PostgreSQL schema with UUID v7 keys, composite tenant foreign keys, partitioned
  audit log and encrypted patient fields with blind indexes. Registration, orders, billing (receipts, refunds, coupons, price lists),
  sample handling, result entry with verify and approve, delta and critical-value calls, branded A4 reports with QR verification,
  patient portal, notifications, per-user permissions and roles, local or S3 storage chosen in `.env`.
- **Reports and delivery.** Report presets, split reports, narrative and imaging templates (need clinician sign-off), email, SMS (generic
  HTTP gateway) and WhatsApp (click-to-chat or Cloud API), optional AI interpretation block (off by default).
- **Analyzers.** HL7, ASTM, CSV, file-drop and serial-bridge ingestion with a 447-model machine library (built and tested with simulators; not run against real instruments).
- **Accounting.** Double-entry books with auto-posting, trial balance, profit and loss, balance sheet, simple Money in / out, day close and cashier shifts.
- **Wave 3.** Accounting provisioning, unpriced-test guard and Missing prices screen, platform console (create company, plan caps, suspend, usage), reference-range import, imaging scope.
- **Wave 4.** Insurance claims, web installer (`/install`, `lab:install`), referring-doctor portal, platform tools, feature switches, audit log viewer, patient feedback, 20 MIS reports.
- **Backup and restore.** `lab:backup`, `lab:restore`, `lab:backup:verify`, Settings > Backups (Owner only), scheduler hook, retention, encrypted archives (AES-256-GCM, passphrase from `BACKUP_PASSPHRASE`).
  Guide: `docs/guides/backup-restore.md`.
- **Upgrade path.** `VERSION` file read into `config('lab.version')`, `lab:upgrade` (with `--check`), version recorded in `system_state` and `installed.json`,
  migration baseline file and a test that new migrations sort after it. Guide: `docs/upgrade.md`.
- **Data migration from old systems.** `lab:import patients|referrers|opening-balances|legacy-reports`, Settings > Import wizard, sample CSV templates,
  permissions `patients.import`, `referrers.import`, `accounting.opening_balances`. Guide: `docs/guides/data-migration.md`.
- **Release packaging.** `bin/make-release.sh` builds `dist/pathlab-<version>.zip` with only what a client needs; `.gitattributes` export-ignore keeps `git archive` consistent.
- **CI.** `.github/workflows/ci.yml` (PHP 8.3, PostgreSQL service, build, tsc, Pint, test suite) and a manual-dispatch Playwright job.

### Changed

- `phpunit.xml` no longer forces the database host, port or name, so the suite runs against any PostgreSQL (`DB_PORT=5433 php artisan test`).
- Documentation counts (tables, migrations, permissions) were recomputed from a freshly migrated database.

### Known limits

- Clinical content (reference ranges, flags, imaging templates) has not been signed off by a pathologist or radiologist.
- Analyzers, WhatsApp, S3, SMS gateways, AI providers and the Docker build have not been run against the real thing.
- Structured historical results cannot be imported; only read-only legacy report files can (see the data migration guide).
- Backups of the 1M-order scale were not timed. The Settings > Backups screen is for single-company installs and the platform operator.
- The release archive and the GitHub Actions workflow were written and checked locally; the workflow has not run on GitHub.
