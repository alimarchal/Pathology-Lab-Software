# Feature status: built, remaining, and how we compare

Last updated 2026-12-18. For the owner's decisions. Each "Done" below was re-checked against the code and the test suite on this date (routes, screens and tests exist); "Done" never means field-tested.

**Our status:** `Done` = built and covered by automated tests. `Built, not field-tested` = built and tested with fakes, never run against real hardware or a real third-party service. `Partial` = some of it exists. `Not built`.

**Competitor columns are weak evidence.** Drlogy: its public marketing pages (`docs/research/drlogy-features.md`). IDC and Chughtai: only what a patient can see on their public sites and general knowledge, because their internal systems are not visible and their sites block automated reading. `Yes` means the feature is publicly shown. `?` means we could not tell. A blank or `?` does not prove a competitor lacks it. Nothing here is a verified audit.

## A. Front desk and billing

| Feature | Ours | Drlogy | IDC | Chughtai |
|---|---|---|---|---|
| Patient registration, duplicate warning, search by phone, MRN, CNIC, name | Done | Yes | ? | ? |
| One phone, many patients (households), family picker | Done | ? | ? | ? |
| Repeat-test badge with previous result date | Done | ? | ? | ? |
| 3-step order: patient, tests, pay (keyboard-first) | Done | Yes | ? | ? |
| Tests, panels, packages, price lists | Done | Yes | Yes | Yes |
| Discounts, coupons, free-test waivers | Done | Yes | ? | ? |
| Receipt, invoice A4, 80 mm receipt, due balance, refunds | Done | Yes | ? | ? |
| Invoice and receipt in thermal 80 mm, A5 half page and A4, colour or black and white, print preview with Print / Download, QR and patient online-access block | Done (tested as PDFs; not tried on a physical printer) | Yes | ? | ? |
| Unpriced-test guard and Missing prices screen | Done | ? | ? | ? |
| Appointments, slots, public booking page, advance payment | Done | Yes | Yes | Yes |
| Home collection visits and collection centres | Done | Yes | Yes | Yes |
| Referring doctors, commission rules and payouts | Done | Yes | ? | ? |
| Corporate clients and panels | Done | Partial | Yes | Yes |
| Insurance / TPA cashless claims (panels, pre-authorisation, claims, submissions, remittances; optional module, off by default) | Done (no live insurer or TPA connection; claims are prepared and tracked by staff) | Yes (India) | ? | ? |

## B. Lab bench

| Feature | Ours | Drlogy | IDC | Chughtai |
|---|---|---|---|---|
| Sample barcode, tube labels, rejection reasons | Done | Yes | ? | ? |
| Sample transfer between branches and manifests | Done | Partial | Yes (outsourced) | Yes (network) |
| Result entry grid, prefilled defaults, "not performed" | Done | Yes | ? | ? |
| Verify, then pathologist approve, amend with reason | Done | Yes | ? | ? |
| Delta and critical-value calls | Done | ? | ? | ? |
| Department-scoped permissions (lab vs imaging) | Done | ? | ? | ? |
| Imaging and narrative templates (USG, X-ray, ECG, echo, histopathology) | Done (57 templates, need clinician sign-off) | Partial | ? | ? |
| Analyzer link: HL7, ASTM, CSV, file-drop, serial bridge, 447-model library | Built, not field-tested | Yes | ? | ? |
| Analyzer images (histograms, scatter) | Built, not field-tested | ? | ? | ? |
| Quality control (materials, runs, targets) | Done | Partial | ? | ? |
| Inventory: stock, batches, suppliers, purchase orders | Done | Not prominent | ? | ? |
| Reference ranges: sourced, age/sex bands, import tool | Partial: 152 numeric ranges seeded, labs import the rest | Yes | ? | ? |

## C. Reports and delivery

| Feature | Ours | Drlogy | IDC | Chughtai |
|---|---|---|---|---|
| Branded A4 report, 3 layout presets, logo, header, footer | Done | Yes | Yes | Yes |
| QR on report (verification link) | Done | Yes | Yes | ? |
| Print only entered values, split reports per group | Done | ? | ? | ? |
| Previous-vs-current values in report | Done | Yes (trend) | ? | ? |
| Patient portal with printed temporary login, single session | Done | Yes | Yes | Yes |
| WhatsApp send, auto-send rule, opt-out | Built, not field-tested | Yes | Yes | Yes |
| Email delivery | Done | Yes | Yes | Yes |
| SMS delivery | Done (generic HTTP gateway, opt-out, EN/UR; not run against a real provider) | Yes | ? | ? |
| AI interpretation block (EN/UR, confidence, doctor accepts), off by default | Built, not field-tested | Partial | ? | ? |
| Digital signature stamp (signer's own image uploaded or drawn, auto-applied only on reports that signer approved, consent + audit, lab-level switch; visible stamp + verification reference + QR, not a PKCS#7/PAdES file signature) | Done | ? | ? | ? |
| Trend charts and graphical range bars (report, staff patient page, portal; off by default) | Done | Yes | ? | ? |
| Smart (patient-friendly) report page with BMI | Built, needs clinician review (glossary is a draft; enabling needs an explicit acknowledgement) | Yes | ? | ? |
| Referring-doctor portal (own login, own referred orders, commissions) | Done | Yes | ? | ? |
| Patient mobile app | Not built (API exists via Sanctum) | Yes | Yes | Yes |
| Phlebotomist mobile app | Not built (visits exist on the web) | Yes | ? | ? |

## D. Accounting, admin, platform

| Feature | Ours | Drlogy | IDC | Chughtai |
|---|---|---|---|---|
| Double-entry books, auto-posting, trial balance, P&L, balance sheet | Done | No | n/a | n/a |
| Simple Money in/out for non-accountants, day close, cashier shifts | Done | Partial | n/a | n/a |
| Multi-company SaaS, branches, per-branch users | Done | Yes | n/a | n/a |
| Roles, per-user allow/deny, audit log with viewer, filters, masked diff, CSV | Done | Yes | n/a | n/a |
| Platform console (create company, plan caps, suspend, usage, audited Enter company) | Done | n/a | n/a | n/a |
| Web installer wizard (`/install`, `lab:install`, `bin/install.sh`) | Done (tested; the Docker path is not) | n/a | n/a | n/a |
| Backup, restore, verify (encrypted, scheduled, Settings > Backups) | Done (real pg_dump / pg_restore round trip tested on PostgreSQL 19; S3 not tested against a real bucket) | n/a | n/a | n/a |
| Upgrade command, version record, migration-order test | Done | n/a | n/a | n/a |
| Import from an old system: patients, referrers, opening balances (CSV), legacy report files | Done (structured historical results are a separate project) | n/a | n/a | n/a |
| Dashboards and MIS reports (collection, TAT, referrals) | Done: 20 reports with CSV and A4 print | Yes ("1,000+") | ? | ? |
| Patient feedback collection (single-use link, rating, staff dashboard; off by default) | Done | Yes | ? | ? |
| Notifications: stored and real-time (Reverb off by default) | Done | Yes | ? | ? |
| Offline operation (no internet needed) | Done | No (cloud) | ? | ? |
| Local or S3 storage by `.env` | Done | n/a | n/a | n/a |

## E. What remains, ranked

1. **Clinical sign-off** of ranges, flags and templates by a pathologist and radiologist (blocker for real patients).
2. **Real hardware and service tests:** analyzers, WhatsApp, S3, an AI provider, Docker build. All coded, none run for real.
3. **SMS gateway:** run against a real Pakistani provider (driver is built and tested with fakes).
4. ~~Platform tools~~ done (see docs/guides/platform-tools.md).
5. ~~Referring-doctor portal and trend charts~~ done.
6. ~~MIS report library~~ done; field-check figures with an accountant.
7. **Patient and phlebotomist mobile apps** on the existing API.
8. **Smart report glossary review** by a clinician. (Patient feedback and insurance claims are done.)
9. **Legal:** terms text reviewed by a lawyer (the `LICENSE` file exists, proprietary); decision on the competitor-derived reference prices (the seeder creates a price list named "Market reference (median of public lab prices)" from `database/seeders/Catalog/prices.php` (783 prices, almost all from a single public lab list, and the terms of some labs limit use of their list to reference); the owner decides whether client releases include `prices.php`; `docs/pricing` and `docs/_private` stay out of the client release).
10. **Operations drills:** run `lab:backup:verify` and a full `lab:restore` on the real server and, if used, against a real S3 bucket; run `lab:upgrade` once on a copy of a real installation. Tested here only with local disks and scratch databases.

## F. Known honest gaps in data

- Only about 152 numeric reference ranges are seeded; the other analytes print without H/L flags until a lab imports sourced ranges.
- 387 of 1,170 seeded tests are unpriced on a fresh install (761 lab: 299, 341 imaging: 50, 68 narrative: 38) plus all 69 packages; the 783 seeded prices are reference only (review before charging) and the lab sets or imports the rest.
- Urdu strings for newer screens are machine-translated and need a native check.
