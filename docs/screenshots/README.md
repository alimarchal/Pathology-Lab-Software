# Screenshot index

About 1,095 PNG files (plus 125 PDFs) captured from the running application on seeded, synthetic data. Nothing here is a real patient or a real lab. This page lists the best shots by area; the folders hold everything else (most folders also contain the same screen at 375, 768, 1024, 1280, 1366, 1440, 1920 and 2560 px, light and dark, and in Urdu / right-to-left, from the responsive sweeps).

Read before quoting a screenshot:

- They were captured on different days during development. Sidebars and some labels may differ from the current build (the navigation is being reworked), so treat the images as illustrations, not as a specification.
- `dashboard-light.png`, `dashboard-dark.png` and `ui/dashboard-*.png` are the early dashboard sample with hard-coded figures (for example "Good morning, Ali", ORD-24817). Use `persona/owner-dashboard-1440.png` for the real dashboard.
- Printed reports under `reports/` are rendered from synthetic data (`php artisan lab:reports:samples`). The reference ranges shown on them are sample values, not a claim of clinical validation.

Folder guide: `counter/` front desk and billing, `lab/` bench, `narrative/` imaging editor, `analyzer/` and `analyzer-library/` instruments, `reports/` printed documents and layout presets, `accounting/` and `finance-simple/` books and Money in / out, `appointments/`, `household/`, `transfers/`, `ai/`, `integrations/` (WhatsApp), `admin/` settings, `ranges/`, `qa-fixes/` (missing prices, platform console), `urdu-fonts/`, `ux/`, `ui/` (navigation per role, UI kit, error pages), `persona/` (one walkthrough per default role).



## Start here

| Screenshot | What it shows |
|---|---|
| [owner-dashboard-1440.png](persona/owner-dashboard-1440.png) | Owner dashboard: needs-attention cards, front-desk-today cards, revenue and orders by day (seeded scenario data) |
| [ia-dashboard-ur-1280.png](ui/ia-dashboard-ur-1280.png) | Dashboard in Urdu, right-to-left |
| [command-palette-light.png](command-palette-light.png) | Global search and command palette (patients and pages in one box, `/` or Ctrl+K) |

## Front desk: counter and order

| Screenshot | What it shows |
|---|---|
| [new-order-basket-1440.png](counter/new-order-basket-1440.png) | New order: patient, tests and packages, basket, split payment, one Confirm button |
| [02-phone-search-household-cards.png](household/02-phone-search-household-cards.png) | One phone number shows the whole household as cards (self, spouse, child) with balance due |
| [03-order-repeat-badges.png](household/03-order-repeat-badges.png) | Repeat-test badges inside an order |
| [invoice-detail-1440.png](counter/invoice-detail-1440.png) | Invoice detail with payments |
| [day-close-1440.png](counter/day-close-1440.png) | Day close summary |

## Missing prices and the price override

| Screenshot | What it shows |
|---|---|
| [01-dashboard-missing-prices-hint.png](qa-fixes/01-dashboard-missing-prices-hint.png) | Dashboard hint that tests are unpriced |
| [02-missing-prices-screen.png](qa-fixes/02-missing-prices-screen.png) | Settings > Catalog > Missing prices: set a price per test or import CSV |
| [04-order-picker-price-needed.png](qa-fixes/04-order-picker-price-needed.png) | Order picker marks an unpriced test as "price needed" |
| [05-order-owner-enter-price.png](qa-fixes/05-order-owner-enter-price.png) | A user with `orders.price_override` types the price for this order |
| [08-order-receptionist-blocked.png](qa-fixes/08-order-receptionist-blocked.png) | The same order for a receptionist without that permission |

## Appointments

| Screenshot | What it shows |
|---|---|
| [04-quick-book-slot-chosen.png](appointments/04-quick-book-slot-chosen.png) | Quick book: patient, tests, slot |
| [08-calendar-lab.png](appointments/08-calendar-lab.png) | Day calendar, laboratory |
| [07-calendar-imaging.png](appointments/07-calendar-imaging.png) | Day calendar, imaging resources |
| [15-route-sheet-screen.png](appointments/15-route-sheet-screen.png) | Home-collection route sheet |

## Samples and transfers

| Screenshot | What it shows |
|---|---|
| [collect-scanned-1440.png](lab/collect-scanned-1440.png) | Sample collection with barcode scan |
| [03-new-transfer-ready.png](transfers/03-new-transfer-ready.png) | New branch-to-branch sample transfer |
| [manifest-a4-1.png](transfers/manifest-a4-1.png) | A4 transfer manifest (QR, per-tube barcode, initials and MRN only) |

## Results entry

| Screenshot | What it shows |
|---|---|
| [sheet-filled-1440.png](lab/sheet-filled-1440.png) | One result sheet per order, section chips with progress, keyboard-first grid |
| [06-not-performed-popover.png](ux/06-not-performed-popover.png) | "Not performed" with reason (never prints) |
| [sheet-conflict-1440.png](analyzer/sheet-conflict-1440.png) | Manual vs analyzer value conflict chooser |
| [approvals-1440.png](lab/approvals-1440.png) | Pathologist approval queue |

## Ultrasound / narrative editor

| Screenshot | What it shows |
|---|---|
| [narrative-1440.png](lab/narrative-1440.png) | Ultrasound abdomen: normal text proposed per section, measurements, images |
| [01-defaults-unconfirmed.png](narrative/01-defaults-unconfirmed.png) | Defaults stay unconfirmed until the reporter confirms each section |
| [rad-ultrasound-confirmed.png](persona/rad-ultrasound-confirmed.png) | Radiologist view with sections confirmed (full-page capture) |
| [sample-ultrasound.png](reports/sample-ultrasound.png) | Printed ultrasound report (synthetic data) |

## Reports

| Screenshot | What it shows |
|---|---|
| [sample-cbc.png](reports/sample-cbc.png) | CBC report (synthetic sample): flags, ranges, QR, three signers |
| [sample-cbc-ai-page2.png](reports/sample-cbc-ai-page2.png) | CBC with the bilingual AI interpretation block, accepted by a doctor (synthetic sample) |
| [sample-urdu.png](reports/sample-urdu.png) | Urdu report |
| [presets-cbc-first-visit-1.png](reports/presets/classic/cbc-first-visit-1.png) | Preset Classic (default) |
| [presets-cbc-first-visit-1.png](reports/presets/modern/cbc-first-visit-1.png) | Preset Modern |
| [presets-cbc-first-visit-1.png](reports/presets/compact/cbc-first-visit-1.png) | Preset Compact (slim running header) |
| [sample-invoice-a4.png](reports/sample-invoice-a4.png) | A4 invoice |
| [sample-receipt-80mm.png](reports/sample-receipt-80mm.png) | 80 mm thermal receipt |
| [deliver-whatsapp-result-1440.png](lab/deliver-whatsapp-result-1440.png) | Deliver a report by WhatsApp |
| [qr-verify-public.png](persona/qr-verify-public.png) | Public QR verification page |
| [portal-home-390.png](lab/portal-home-390.png) | Patient portal (phone width) |

## AI

| Screenshot | What it shows |
|---|---|
| [panel-analysis-1440.png](ai/panel-analysis-1440.png) | AI panel on the approval screen: fixed warning, doctor summary, confidence with its parts, English and Urdu |
| [panel-models-disagree.png](ai/panel-models-disagree.png) | Models disagree: shown, not hidden |
| [pdf-ai-block-compare.png](urdu-fonts/pdf-ai-block-compare.png) | Urdu typeface comparison in the printed AI block |
| [settings-preview-amiri.png](urdu-fonts/settings-preview-amiri.png) | Settings > Urdu font preview |

## Accounting and Money in / out

| Screenshot | What it shows |
|---|---|
| [01-overview.png](accounting/01-overview.png) | Books overview |
| [08-report-trial-balance.png](accounting/08-report-trial-balance.png) | Trial balance |
| [10-accountant-money-home.png](finance-simple/10-accountant-money-home.png) | Money in / out home for an accountant: six plain-language forms |
| [02-expense-form-preview.png](finance-simple/02-expense-form-preview.png) | Expense form with the live one-line preview |
| [15-full-journal-shows-them.png](finance-simple/15-full-journal-shows-them.png) | The same entries in the full journal |
| [21-approver-sees-pending.png](finance-simple/21-approver-sees-pending.png) | Approval of an entry over the limit |

## Analyzers

| Screenshot | What it shows |
|---|---|
| [wizard-1-pick.png](analyzer-library/wizard-1-pick.png) | Add machine: search the 447-model library |
| [wizard-3-flow-untested.png](analyzer-library/wizard-3-flow-untested.png) | Connection flow diagram with the values to type on the machine (all steps "Not tested") |
| [wizard-5-flow-tested-green.png](analyzer-library/wizard-5-flow-tested-green.png) | After Test connection: green per step |
| [wizard-6-simulator.png](analyzer-library/wizard-6-simulator.png) | Send sample message (dry run) |
| [queue-1440.png](analyzer/queue-1440.png) | Analyzer review queue |

## Catalog and reference ranges

| Screenshot | What it shows |
|---|---|
| [import-screen.png](ranges/import-screen.png) | Import reference ranges: coverage, template download, check file |
| [import-preview-clean.png](ranges/import-preview-clean.png) | Valid file preview before saving |
| [import-preview-errors.png](ranges/import-preview-errors.png) | Preview with row errors (nothing is saved) |
| [catalog-review-1920.png](admin/catalog-review-1920.png) | Reference range review (pathologist sign-off) |

## Admin, platform and access

| Screenshot | What it shows |
|---|---|
| [09-platform-console.png](qa-fixes/09-platform-console.png) | Platform console: companies, plan, users, branches, Enter company |
| [10-platform-acting-as-company.png](qa-fixes/10-platform-acting-as-company.png) | Platform administrator acting inside one company (audited) |
| [users-1366.png](admin/users-1366.png) | Users |
| [roles-1366.png](admin/roles-1366.png) | Roles and permissions |
| [branding-presets-1440.png](admin/branding-presets-1440.png) | Report design presets |
| [ia-plan-en.png](ui/ia-plan-en.png) | Company and plan |

## Navigation per role

| Screenshot | What it shows |
|---|---|
| [ia-receptionist-sidebar-en.png](ui/ia-receptionist-sidebar-en.png) | Receptionist sidebar |
| [ia-pathologist-sidebar-en.png](ui/ia-pathologist-sidebar-en.png) | Pathologist sidebar |
| [ia-accountant-sidebar-en.png](ui/ia-accountant-sidebar-en.png) | Accountant sidebar |

## Integrations

| Screenshot | What it shows |
|---|---|
| [keys-connection-1366.png](integrations/keys-connection-1366.png) | WhatsApp settings with keys present in .env |
| [nokeys-connection-1366.png](integrations/nokeys-connection-1366.png) | Same screen without keys: click-to-chat fallback |
| [keys-templates-1366.png](integrations/keys-templates-1366.png) | Message templates |

## Areas with no screenshot

- Audit log: the log is written to the append-only `audit_logs` table; there is no in-app viewer to capture.
- Storage / S3 settings: configured in `.env` only (see [../guides/storage-s3.md](../guides/storage-s3.md)), no screen.
- Platform plan editing: plan caps are changed through an endpoint; the console only lists them.
- Accounting auto-provisioning on a new company: happens in the background; the result is visible as the chart of accounts and account roles.
- Appointment advance payment: shown only inside the appointment detail and order-from-appointment shots (`appointments/09-detail.png`, `appointments/12-order-from-appointment.png`); no dedicated shot.
- Real WhatsApp delivery to a handset and live AI provider output: none; the WhatsApp screens show the settings and message log only, the AI shots use faked provider responses.
- Offline mode as a whole (no CDN assets): there is no visual; it is enforced by `php artisan lab:check-offline`. The AI panel's offline state exists (`ai/panel-offline-failed.png`, `ai/panel-offline-nokey.png`).
- Real analyzer hardware: none (see [../analyzer-machines.md](../analyzer-machines.md)); screens show the wizard and simulator.
- Reverb real-time notifications: only the notification bell (`ui/bell-open-1440.png`).
