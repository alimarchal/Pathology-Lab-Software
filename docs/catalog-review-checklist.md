# Test catalog - pathologist sign-off checklist

Source: `database/seeders/TestCatalogSeeder.php` + `database/seeders/Catalog/*.php`.
Run: `php artisan lab:seed-catalog {company_id|all}` (create-if-missing, never overwrites lab edits, no prices).

The catalog was compiled from standard clinical-laboratory references, NOT from Chughtai / IDC lists or any
instrument insert. The schema has no `needs_review` flag, so **every `reference_ranges` row is stored with
`condition = 'needs_review'`**. Clear that value only after sign-off:

    update reference_ranges set condition = null where company_id = ? and condition = 'needs_review' and parameter_id in (...);

## Must be verified by the pathologist before go-live

1. **Every reference range and critical limit** - method / analyser / reagent specific (CLIA, ECLIA, photometry, HPLC).
   Replace with the manufacturer's ranges and the local population (Pakistan) where they differ.
2. **Age bands** use days (month = 30 d, year = 365 d). Neonatal bands (0-28 d) are approximate.
3. **Hormones**: FSH, LH, estradiol, progesterone, prolactin seeded as follicular-phase / baseline adult ranges only.
   Missing: luteal, mid-cycle, pregnancy-trimester, post-menopausal ranges (schema forbids overlapping live ranges per
   sex+age; cycle phase needs a design decision). TSH pregnancy trimester ranges not seeded. Beta-hCG weekly gestation ranges only in the preparation text.
4. **Cardiac troponin** (hs-cTnI/T): sex-specific 99th percentile is assay specific (Abbott values used) - confirm for your analyser.
5. **PSA** age-specific cut-offs, **AFP**, **CA-125**, tumor marker cut-offs are assay specific.
6. **Critical values** seeded only for clinically established ones (Hb, platelets, TLC, K, Na, Ca, Mg, glucose,
   creatinine, bilirubin, pH/pCO2/pO2, lactate, INR, PT, APTT, fibrinogen, drug levels). Review the list against the lab's critical-call policy.
7. **Option results**: flags marked abnormal (`parameter_options.is_abnormal`) with a leading "!" in the data files.
   Check wording (Reactive / Non-reactive vs Positive / Negative) against house style.
8. **Formula parameters** use the placeholder syntax `[CODE]` referencing sibling parameter codes
   (e.g. `[TBIL]-[DBIL]`, `[TG]/5`, `[FE]/[TIBC]*100`). Confirm the result engine evaluates this syntax. Friedewald LDL is not used (direct LDL is measured).
   Creatinine clearance formula is a simple `(U-creat/S-creat)/1.44` (24 h urine, per 1 min) - no body-surface correction.
9. **Semen analysis** uses WHO 6th-edition lower reference limits (volume 1.4 mL, conc. 16 M/mL, total 39 M, total motility 42%, progressive 30%, vitality 54%, morphology 4%).
10. **Outsourced flag** (`is_outsourced = true`) set for send-out tests (esoteric hormones, genetics, IHC, flow, some viral PCR). Confirm which are done in-house.
11. **TAT** (hours), **fasting flags**, **containers** and **sample volumes** are typical values - align with SOPs.
12. **Free-text result tests** (histopathology, cytology, PBF, culture sensitivity, ENA, allergy, genetics) carry no numeric ranges by design; report templates / interpretation text still need authoring.
13. **Packages** are only compositions of existing tests (see `Catalog/packages.php`); clinical content of each package should be approved. Packages and tests carry **no price**.
14. **Tests with no reference range seeded** (e.g. PT control, APTT control, CSF cell counts in neonates, fluid analysis, cytogenetic/genetic text results) - intentional.
15. Not covered: bone-marrow cytochemistry, paediatric neonatal screening panel, fertility (Y-micro) beyond listing, clinical interpretation texts (`interpretations`, `comments`, `print_notes`).

## Pricing

`tests.base_price` / `packages.price` are NOT NULL DEFAULT 0 in the schema, so they are 0 (not null). No `price_list_items` rows were created. A price of 0 must be treated as "unpriced"; set prices via price lists before billing.
