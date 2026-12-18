# UX benchmark: what we keep, what we change

Goal: a lab counter, a bench and a pathologist's desk that nobody can get lost in. One clear primary action per screen, one patient search that works from anywhere, a three-step order (patient, tests, pay), two identifiers on every lab screen, plain labels, details only when asked for, no dead ends.

## How this was done (read first)

- **Pakistani labs (Chughtai Lab, IDC) and Drlogy marketing pages.** Their `robots.txt` files disallow Claude / AI crawlers (Chughtai and Drlogy list `ClaudeBot`, `anthropic-ai` and `Claude-Web`; Drlogy also disallows its `plus.` application area; IDC answers scripted clients with 403). I respected that and **did not fetch or copy any page, text, image or code from them**. The "competitor" column below is therefore general knowledge of how patient-facing lab portals of this kind are usually laid out (book or order online, phone or MRN lookup, report download by order number plus phone or PIN, home collection as a first-class option), not a verified page-by-page audit. A person with a normal browser should spot-check the three sites before this table is quoted outside the team.
- **Established LIS/HIS UX** (Orchard, Sunquest, Epic Beaker, Bahmni, OpenELIS, Odoo lab modules), from general professional knowledge: patient banner always visible, worklists as the home of the bench, result entry as one grid per order, reflex/delta flags inline, audit trail on every state change.
- **Standards:** WCAG 2.2 AA (contrast, focus, target size, labels matching visible text, no keyboard traps), ISO 9241 (effectiveness, efficiency, error tolerance: undo instead of confirm dialogs, visible system status), ISO 15189 (two patient identifiers on every screen and label, accurate sample labelling, defaults never released unreviewed).
- Layout and flow ideas only. Nothing here reproduces a competitor's wording or artwork.
- Scope of the statements above: they describe this UX pass only. Separate research files record their own, different access notes: `docs/pricing/README.md` (a public price list read on 2026-12-17) and `docs/research/` (public marketing pages and name lists). Check those before publishing the repository.

## Table: screen by screen

| Screen | What good products do well | What we keep | What we change (done in this pass unless marked) |
|---|---|---|---|
| **Find a patient** | One search box, results as cards, phone lookup returns the family; MRN/barcode scan; recent patients | Household cards (addendum 26), blind-index search by phone, MRN, CNIC, name; keyboard-first finder | **One global search** in the header and on `/` or Ctrl+K from any page: phone, MRN, name or CNIC, results with MRN, sex, age and masked phone; `Enter` opens the patient, `Ctrl+Enter` starts an order for them; empty result offers "Register new patient". Finder placeholder now names all four identifiers. **Recent patients** chips (this device, this user, 30 days, wiped at sign-out) under an empty search box and in the palette |
| **Register patient** | Few required fields (name, sex, age or DOB, phone), duplicates warned not blocked, quick-add inside the order | Quick-create sheet, duplicate check, "add family member" reusing phone and address | No change needed; registration stays one sheet away from the finder |
| **Create order** | A short guided sequence; price visible while choosing; payment last | Sticky basket with totals, repeat-test badges, shortcut `Ctrl+Enter` to confirm | **Three visible steps** (Patient, Tests, Pay) with the current one marked and screen-reader text "Step n of 3". Tests and order details stay hidden until a patient is chosen; discount, payment and "sample collected" appear only once the basket has a test. Exactly one primary button (Confirm order). Deep link `/orders/create?patient=` from the search |
| **Sample collection** | Barcode scan, tube list per order, label print with name + ID | Scan input, tube labels with barcode and MRN | Gap: sample list rows do not yet use the shared patient banner (rows show name and MRN, which is the two-identifier minimum). Recommend a banner on the tube detail sheet |
| **Result entry** | One grid per order, defaults prefilled, abnormal flags inline, keyboard only | Single sheet per order, defaults stay `draft` until confirmed, numeric analytes never prefilled, Enter/Tab grid, delta and critical call | **Patient banner with name + MRN + date of birth** at the top of the sheet, narrative report and order page. **One primary action** by stage (Submit, then Verify, then Approve); section buttons are secondary. **"Not performed"**: per parameter, per order line, with a reason (three one-tap presets), no re-selecting of tests; the row leaves the grid and its counters, a strip under the section lists what was switched off with Undo; it never blocks approval and never prints. Button appears on row hover or keyboard focus (always visible on touch) so the grid stays calm |
| **Report print and download** | Download by order number and phone or PIN; one PDF; flags and ranges | Signed verification QR, portal login on the report, three layout presets, pre-printed paper mode, split reports | **Print rule:** only parameters with a value (including an explicit "Not detected" or text) print; blank and not-performed rows never print; a heading with no printed child, a test with nothing to print and a category with nothing entered never print; narrative sections that are empty or still an unconfirmed template default never print. Same builder for combined and split reports and every preset |
| **Appointments and home collection** | Pick test, area, date and slot in a few taps; confirmation by WhatsApp or SMS | Calendar, slot picker, quick book (Alt+B), public booking page | No change in this pass; the quick-book launcher stays in the header |
| **Navigation** | Few top-level groups, home screen per role, search before menus | Seven server-built groups, role landing pages, breadcrumbs, hub cards | Search is now the fastest way to anywhere (patients and pages in one box). Recommendations in "Nav recommendations" below (those files are being edited elsewhere) |

## Rules adopted

1. **One primary action per screen.** The next step for this person is the only filled button; everything else is secondary. Filter chips and payment methods are toggles (`aria-pressed`), not primaries.
2. **Search first.** Any page, one shortcut, four identifiers.
3. **Three steps, never a wizard that traps.** The step bar informs; nothing is locked by it, and "Change patient" is always there.
4. **Two identifiers on every lab screen** (name and MRN, plus date of birth) in the same place and the same order (`components/lab/PatientBanner.tsx`).
5. **Progressive disclosure.** Rare controls (discount, split payment, not performed, more options) appear when they can matter.
6. **Plain labels.** The same word for the same thing: "Not performed", "Recent patients", "Find patient", no codes in the UI.
7. **No dead ends.** Empty search offers registration; empty list screens say what to do next; Undo instead of "are you sure" for reversible switches.
8. **Defaults are proposals.** Nothing prefilled prints or is approved until a person confirms it.

## Nav recommendations (not applied: `lib/nav.ts`, `NavBuilder`, `Sidebar` are owned by another change)

- Laboratory currently lists Samples, Worklist, Approvals, Analyzer queue, Sample transfers, Reports. "Sample transfers" is already a tab inside the Samples sub-navigation: drop it from the sidebar and keep the transfers badge on the Samples entry.
- Make sidebar groups collapsible, open only the group that holds the current page; remember the choice per user. A receptionist then sees Front desk only.
- Show the shortcut hint (`/`) in the search field's tooltip on the rail (tablet) layout, where the field collapses to an icon.
- Keep Dashboard as the landing page for owners only; receptionists land on New order, technicians on the worklist (already decided in addendum 14), so the sidebar need not lead with Dashboard for them.
- Add the patient banner to the sample tube detail sheet and the approval queue rows when those screens are next touched.

## Verification

`tests/e2e/ux-benchmark.mjs` (Playwright): search by phone, MRN, CNIC and name; `/` and Ctrl+K; Enter and Ctrl+Enter; slash does not hijack typing; step bar states; tests locked before a patient; recents; banner identifiers; single primary action; not-performed with reason, strip and undo; no horizontal scroll at 1280x720 to 2560x1440, 125% and 150% zoom and 768 px; axe WCAG 2.2 AA; console clean; Urdu dark screenshot. Screenshots: `docs/screenshots/ux/`.
PHPUnit: `tests/Feature/Results/NotPerformedAndPrintRulesTest.php`.
