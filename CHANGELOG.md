# Changelog

All notable changes to this project are written here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [Semantic Versioning](https://semver.org/). The only date this file claims is the date of the work session that
wrote it (2026-12-18); earlier waves were built over the preceding days and are not dated individually here (see `git log`).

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
