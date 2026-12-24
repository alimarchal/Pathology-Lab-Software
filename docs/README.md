# Documentation index

Start with the [project README](../README.md). Everything below is in this folder.

## Setup guides (task-oriented, copy-paste)

| Guide | For |
|---|---|
| [guides/going-live.md](guides/going-live.md) | Onboarding a real lab: first company, catalog, branches, price import, reference-range import, branding, dry run |
| [guides/permissions-and-roles.md](guides/permissions-and-roles.md) | Default roles, per-user allow / deny, discount and shift limits, counter setup |
| [guides/accounting-simple.md](guides/accounting-simple.md) | What posts to the books by itself, Money in / out for non-accountants |
| [guides/whatsapp.md](guides/whatsapp.md) | WhatsApp: click-to-chat or Cloud API through `.env` |
| [guides/analyzers.md](guides/analyzers.md) | Connecting instruments: wizard, listener, serial bridge, file drop |
| [guides/storage-s3.md](guides/storage-s3.md) | Local or S3 storage through `.env` |
| [guides/ai-interpretation.md](guides/ai-interpretation.md) | AI decision support: switches, providers, privacy, Urdu |
| [guides/digital-signature.md](guides/digital-signature.md) | Digital signature stamp: set-up, consent, when it prints, audit, adding a real certificate later |
| [guides/sample-numbering.md](guides/sample-numbering.md) | Tube numbering: automatic, scanned or both; formats, daily / yearly restart, per-branch rule, analyzer limits |
| [guides/backup-restore.md](guides/backup-restore.md) | Encrypted backups, schedule, S3, restore drill, restore, the APP_KEY risk |
| [guides/data-migration.md](guides/data-migration.md) | Moving in from an old system: patients, referrers, opening balances, legacy report files; sample CSVs |
| [upgrade.md](upgrade.md) | `lab:upgrade`, version record, migration naming rule, release flow |

## Operations and data

| Document | Contents |
|---|---|
| [deploy.md](deploy.md) | Honest sizing (measured vs not), Docker Compose (untested) or nginx + PHP-FPM, queue worker, scheduler, backups, `.env` reference, upgrades |
| [database.md](database.md) | Schema summary, conventions, indexes, partitioning, concurrency, tuning, backup / restore, PostgreSQL 16 to 19 notes, load-test numbers |
| [migration-comparison.md](migration-comparison.md) | The original 17-table app mapped to the current schema |
| [reference-ranges.md](reference-ranges.md) | What ranges ship, how a lab imports its own sourced ranges, CSV rules |
| [analyzers.md](analyzers.md) | Analyzer design: modes, profiles, listener, file drop, conflicts, known gaps |
| [analyzer-machines.md](analyzer-machines.md) | Generated list of the 447-model machine library (do not edit by hand) |
| [whatsapp-setup.md](whatsapp-setup.md) | Full Meta setup walkthrough (9 steps, templates, troubleshooting) |
| [ai-analysis.md](ai-analysis.md) | AI design notes: payload, confidence formula, bilingual guard, report hook |

## Security

| Document | Contents |
|---|---|
| [security/review-2.md](security/review-2.md) | Second security review: findings, fixes, regression tests, deploy notes |

## Design and decisions

| Document | Contents |
|---|---|
| [superpowers/specs/2026-12-17-pathology-lab-erp-design.md](superpowers/specs/2026-12-17-pathology-lab-erp-design.md) | Original design |
| [superpowers/specs/2026-12-17-addendum-decisions.md](superpowers/specs/2026-12-17-addendum-decisions.md) | Numbered decisions 1 to 35 (keys, catalog, results, AI, accounting, appointments, WhatsApp, transfers, Money in / out, pricing, range import, imaging scope, platform console) |
| [ui/benchmark.md](ui/benchmark.md) | UX benchmark and the rules adopted |
| [ui/foundation.md](ui/foundation.md) | UI kit and page conventions |
| [api/](api) | Route contracts per module: [access](api/access-contracts.md), [accounting](api/accounting-contracts.md), [admin](api/admin-contracts.md), [AI](api/ai-contracts.md), [appointments](api/appointment-contracts.md), [lab](api/lab-contracts.md), [reports](api/report-contracts.md) |

## Clinical content review (needs a pathologist)

| Document | Contents |
|---|---|
| [catalog-review-checklist.md](catalog-review-checklist.md) | Sign-off checklist for the seeded catalog |
| [catalog-domain-review.md](catalog-domain-review.md), [catalog-domain-review-2.md](catalog-domain-review-2.md) | Domain reviews with items marked for sign-off |

## Screenshots

[screenshots/README.md](screenshots/README.md): index of the best shots by area and the list of areas without one.

## Working material (internal, review before publishing)

| Folder | Contents |
|---|---|
| [pricing/](pricing) | Reference-price research from a competitor's public list (see its README). The seeded reference prices came from this work; labs must set their own. |
| [research/](research) | Catalog gap analysis, data audit, competitor feature notes and coverage CSVs |

Releases: `bin/make-release.sh` builds the client zip (see [upgrade.md](upgrade.md)); [../CHANGELOG.md](../CHANGELOG.md) lists what changed.

[github-about.md](github-about.md) holds the proposed GitHub About text and topics.
