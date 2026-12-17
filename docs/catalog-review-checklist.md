# Test catalog - pathologist sign-off checklist

Source: `database/seeders/TestCatalogSeeder.php` + `database/seeders/Catalog/*.php`.
Run: `php artisan lab:seed-catalog {company_id|all}` (create-if-missing, never overwrites lab edits, no prices).
Corrections reach an already-seeded company with `php artisan lab:seed-catalog {company_id|all} --refresh` (see "Refreshing existing databases" below);
add `--dry-run` to see the counts without changing anything.

The catalog was compiled from standard clinical-laboratory references, NOT from Chughtai / IDC lists or any
instrument insert. The schema has no `needs_review` flag, so **every `reference_ranges` row is stored with
`condition = 'needs_review'`**. Clear that value only after sign-off:

    update reference_ranges set condition = null where company_id = ? and condition = 'needs_review' and parameter_id in (...);

## Must be verified by the pathologist before go-live

1. **Every reference range and critical limit** - method / analyser / reagent specific (CLIA, ECLIA, photometry, HPLC).
   Replace with the manufacturer's ranges and the local population (Pakistan) where they differ.
2. **Age bands** use days (month = 30 d, year = 365 d). Neonatal bands (0-28 d) are approximate.
3. **Hormones**: FSH, LH, estradiol, progesterone are seeded with follicular-phase ranges for women 18-50 y and a post-menopausal range from 50 y
   (age is only a PROXY - the schema has no cycle-phase / condition selector). Phase / pregnancy variants that cannot share a parameter
   (the no-overlap constraint) are separate coded tests: `PROG-LUTEAL` (day-21 ovulation), `PROG-T1/T2/T3`, `TSH-T1/T2/T3`, `BHCG-PREG` (weeks-from-LMP text table).
   Not ranged (documented in the preparation text): mid-cycle peak LH/E2, luteal FSH/LH/E2, FT4/FT3 trimester ranges (assay specific).
4. **Cardiac troponin** (hs-cTnI/T): sex-specific 99th percentile is assay specific (Abbott values used) - confirm for your analyser.
5. **PSA** age-specific cut-offs, **AFP**, **CA-125**, tumor marker cut-offs are assay specific.
6. **Critical values** seeded only for clinically established ones (Hb, platelets, TLC, K, Na, Ca, Mg, glucose,
   creatinine, bilirubin, pH/pCO2/pO2, lactate, INR, PT, APTT, fibrinogen, drug levels). Review the list against the lab's critical-call policy.
7. **Option results**: flags marked abnormal (`parameter_options.is_abnormal`) with a leading "!" in the data files.
   Check wording (Reactive / Non-reactive vs Positive / Negative) against house style.
8. **Formula parameters** use the placeholder syntax `[CODE]` referencing sibling parameter codes
   (e.g. `[TBIL]-[DBIL]`, `[TG]/5`, `[FE]/[TIBC]*100`). Confirm the result engine evaluates this syntax. Friedewald LDL is not used (direct LDL is measured).
   Creatinine clearance (`CRCL`) = `[U24-CRE]/[SCR]/14.4` (urine creatinine in mg/24 h, serum in mg/dL; the old `/1.44` form was 10x too high).
   `CRCLN` normalises to 1.73 m2 using the optional `BSA` input - the result engine must treat a blank `BSA` as "no result", not zero.
9. **Semen analysis** uses WHO 6th-edition lower reference limits (volume 1.4 mL, conc. 16 M/mL, total 39 M, total motility 42%, progressive 30%, vitality 54%, morphology 4%).
10. **Outsourced flag** (`is_outsourced = true`) set for send-out tests (esoteric hormones, genetics, IHC, flow, some viral PCR). Confirm which are done in-house.
11. **TAT** (hours), **fasting flags**, **containers** and **sample volumes** are typical values - align with SOPs.
12. **Free-text result tests** (histopathology, cytology, PBF, culture sensitivity, ENA, allergy, genetics) carry no numeric ranges by design; report templates / interpretation text still need authoring.
13. **Packages** are only compositions of existing tests (see `Catalog/packages.php`); clinical content of each package should be approved. Packages and tests carry **no price**.
14. **Tests with no reference range seeded** (e.g. PT control, APTT control, CSF cell counts in neonates, fluid analysis, cytogenetic/genetic text results) - intentional.
15. Not covered: bone-marrow cytochemistry, fertility (Y-micro) beyond listing, clinical interpretation texts (`interpretations`, `comments`, `print_notes`). Newborn screening is a single free-text `NBS` test (dried blood spot), not an analyte-level panel.

## Pricing

`tests.base_price` / `packages.price` are NOT NULL DEFAULT 0 in the schema, so they are 0 (not null). No `price_list_items` rows were created. A price of 0 must be treated as "unpriced"; set prices via price lists before billing.

## Domain-review corrections applied (docs/catalog-domain-review.md)

Fixed in the seeder data: blockers A1-A9 (CrCl formula, tacrolimus split from cyclosporine, maternal AFP as MoM, BHCG teen range + gestational table, neonatal
bilirubin bands + `NBIL`, neonatal glucose, troponin critical = 99th percentile, IgG immunity options flagged the right way round and identical in every panel,
anti-HBs polarity) and B1-B12, B14, B15 (shared haematology bands, absolute-count bands with ANC critical for all ages, neonatal PT/INR/APTT,
luteal/post-menopausal/pregnancy progesterone, FSH/LH/E2 post-menopausal, trimester TSH, TESTO bands, paediatric K, creatinine call limit 5.0, `F 12y-` for female-only ranges,
paediatric IgA/IgG/IgM, phosphate/urea in mg/24 h, lithium critical 1.5, digoxin note). B9 and B13 are partly deferred (below).
Also fixed: alias collisions (`UCE`, `Urine DR`, `TG`, `CRP`, `Hb`/`Hemoglobin`, `Anti TPO`, `Iron`, `Day 21 progesterone`, `Pleural ADA`), mis-labelled aliases (`FTA-ABS`, `BUN`; `BUN` is now its own test),
sample/container mismatches (urea breath test -> breath sample, Mantoux -> no specimen, catheter tip -> device segment, Leishmania -> slides, QuantiFERON -> dedicated tube set,
mercury / arsenic names), ADA split by fluid, calprotectin numeric, SPEP sum-of-fractions check, HbA1c IFCC/eAG + interference note, HbS/E/C/D numeric,
paediatric lipids, widal titre flags, `GXP` indeterminate flagged, CK-MB activity vs mass, factor assays with severity text and critical < 1 %, lead critical limits, DHEA-S age bands,
corrected calcium, ApoB/ApoA1 ratio, package composition (no GGT/ALP/electrolyte/B12 double counting, CA 15-3 and Typhidot removed, blood culture / MP film / urine culture / ferritin added).
New tests (review section E, 25 items): `DBIL`, `IBIL`, `NBIL` + package `PKG-NEOJ`, `TACRO`, `LA`, `PROTC`, `PROTS`, `ATIII`, `FVII`, `FXI`, `FXII`, `FXIII`, `FIBMONO`, `ANTIXA`, `PFA`, `VWFRCO`,
`HAPTO`, `FREEHB`, `SFLC`, `IFES`, `IFEU`, `EPO`, `GAD65`, `IA2`, `A1AT`, `BILEAC`, `VANCO`, `GENTA`, `AMIKA`, `PHENOB`, `LEISHRK39`, `HYDATID`, `EHISTIGG`, `MYCOIGM`, `PERTUSSIS`, `TETAB`, `DIPHAB`,
`IL6`, `GASTRIN`, `ALDOLASE`, `PREALB`, `PROGRP`, `S100B`, `PIVKA2`, `ANTIGBM`, `MYOSITIS`, `ASCA`, `UAMY`, `UCREAT`, `UURIC`, `UUREA`, `HBS/E/C/D` (in `HBEP`), `SELEN`, `VITB6`, `VITK`, `CARNIT`, `AMINOA`, `NBS`,
`CS-VIBRIO`, `CS-SALM`, `WEAKD`, `ABID`, `RHGENO`, `PKG-THROMBO`, plus `PROG-LUTEAL`, `PROG-T1/2/3`, `TSH-T1/2/3`, `BHCG-PREG`, `EGFRP`, `CKMBM`, `ADA-PL`, `ADA-CSF`, `MERCURYU`.
Every new / corrected range is still stored `condition = 'needs_review'`; values that the review marked "verify against the analyser insert" keep that flag.

## Needs schema / design decision (NOT hacked into the seeder)

1. **Critical / call-now option results (review B13)**: `parameter_options` has only `is_abnormal`. Positive blood / CSF culture, CSF Gram organisms, *P. falciparum* / mixed malaria,
   positive CrAg / India ink, reactive HIV screen need an `is_critical` flag (or `critical_options` list) so they trigger the phone-call workflow. They are flagged only as abnormal today.
2. **Cycle phase / clinical condition selector for ranges**: FSH/LH/E2/PRL luteal, mid-cycle and post-menopausal ranges are an age-50 proxy plus separate coded tests. A proper fix needs a patient/order
   `condition` (cycle phase, pregnancy trimester, post-menopausal, on-therapy) matched against `reference_ranges.condition` (currently reused as the `needs_review` marker - a dedicated `review_status`
   column would free it).
3. **Trimester-aware ranges for TSH / FT4 / progesterone / hCG**: handled as separate tests (`TSH-T1/2/3`, ...) because of the no-overlap constraint; reception must pick the right one. FT4 / FT3 trimester ranges are not seeded (assay specific).
4. **Result engine (formula) features**: eGFR CKD-EPI 2021 automatic calculation (needs age / sex inputs), `VLDL` must blank when TG > 400 mg/dL, blank-input handling for optional inputs (`BSA`, `NB-AGEH`),
   age-in-hours neonatal bilirubin nomogram zone, MoM conversion for AFP / double / triple markers. None of these exist in the app yet; `EGFR` stays a manual numeric entry.
5. **Age-aware D-dimer cut-off** (age x 10 ng/mL FEU over 50 y) is only a preparation note - needs a formula-based range.
6. **Paediatric / age-gap coverage**: the sanity script lists ~225 numeric parameters whose ranges do not cover every age 0-120 y (most are deliberately adult-only esoteric tests). IGF-1 paediatric bands,
   IgG/IgA/IgM under 1 y, paediatric thyroid antibodies, FT3/T3 neonates and many tumour markers need analyser-specific tables from the pathologist before they can be seeded.
7. **Seeder-owned vs lab-edited tests**: `--refresh` overwrites name / sample / container / method / TAT / fasting / outsourced / preparation on every seeded test code. A per-row `seeded_version` or `locked` flag would let labs opt rows out.
8. Not seeded (out of scope here): sirolimus / everolimus levels, small-dense LDL, `ABG` base-excess critical limits (arbitrary +/-10 left unchanged), neonatal pO2 bands, default resolution of the `CRP` alias
   (`CRP` resolves to the card test by code; the quantitative test is `CRPQ`).

## Refreshing existing databases

    php artisan lab:seed-catalog {company_id|all} --refresh [--dry-run]

`--refresh` runs in one transaction and, matching on natural keys (test code, parameter code within the test, option label, alias, package code):
updates seeder-owned columns of tests / parameters / options / packages in place, creates new tests / parameters / options / aliases / package items, removes only the rows listed in
`database/seeders/Catalog/retired.php` (wrong aliases, re-worded options, double-counted package items), and replaces reference ranges **only** for parameters whose live ranges are all still
`needs_review` (old ranges are soft-deleted so existing results keep their snapshot). Parameters with any signed-off / lab-edited range are skipped and reported as `ranges_skipped_signed_off`.
Lab-added tests, parameters, options, aliases, departments, prices, `is_active` and `sort_order` are never touched. Re-running `--refresh` is a no-op.

## SQL sanity check (run after seeding / refreshing; every count must be 0)

Paste into `psql`. It fails with `catalog sanity FAILED` when any check is non-zero.

```sql
CREATE TEMP TABLE _chk (name text, n int);
INSERT INTO _chk SELECT 'alias collision (same alias on >1 test)', count(*) FROM (
  SELECT a.company_id, lower(a.alias) FROM test_aliases a JOIN tests t ON t.id=a.test_id AND t.deleted_at IS NULL
  GROUP BY 1,2 HAVING count(DISTINCT a.test_id) > 1) x;
INSERT INTO _chk SELECT 'alias equals another test code', count(*) FROM test_aliases a
  JOIN tests t2 ON t2.company_id=a.company_id AND lower(t2.code)=lower(a.alias) AND t2.id<>a.test_id AND t2.deleted_at IS NULL;
INSERT INTO _chk SELECT 'alias equals another test name', count(*) FROM test_aliases a
  JOIN tests t2 ON t2.company_id=a.company_id AND lower(t2.name)=lower(a.alias) AND t2.id<>a.test_id AND t2.deleted_at IS NULL;
INSERT INTO _chk SELECT 'duplicate test code', count(*) FROM (SELECT company_id, lower(code) FROM tests WHERE deleted_at IS NULL GROUP BY 1,2 HAVING count(*)>1) x;
INSERT INTO _chk SELECT 'duplicate test name', count(*) FROM (SELECT company_id, lower(name) FROM tests WHERE deleted_at IS NULL GROUP BY 1,2 HAVING count(*)>1) x;
INSERT INTO _chk SELECT 'duplicate parameter code in a test', count(*) FROM (SELECT test_id, lower(code) FROM test_parameters WHERE deleted_at IS NULL GROUP BY 1,2 HAVING count(*)>1) x;
INSERT INTO _chk SELECT 'duplicate package code', count(*) FROM (SELECT company_id, lower(code) FROM packages WHERE deleted_at IS NULL GROUP BY 1,2 HAVING count(*)>1) x;
INSERT INTO _chk SELECT 'package double-counts a parameter code across tests', count(*) FROM (
  SELECT pi.package_id, lower(tp.code), t.applicable_sex FROM package_items pi JOIN tests t ON t.id=pi.test_id
  JOIN test_parameters tp ON tp.test_id=t.id AND tp.kind='parameter' AND tp.deleted_at IS NULL GROUP BY 1,2,3 HAVING count(*)>1) x;
INSERT INTO _chk SELECT 'range with low > high', count(*) FROM reference_ranges WHERE low > high AND deleted_at IS NULL;
INSERT INTO _chk SELECT 'range critical inside normal band', count(*) FROM reference_ranges WHERE deleted_at IS NULL AND ((critical_low IS NOT NULL AND low IS NOT NULL AND critical_low > low) OR (critical_high IS NOT NULL AND high IS NOT NULL AND critical_high < high));
INSERT INTO _chk SELECT 'live range not flagged needs_review', count(*) FROM reference_ranges WHERE deleted_at IS NULL AND condition IS DISTINCT FROM 'needs_review';
INSERT INTO _chk SELECT 'option param without options', count(*) FROM test_parameters p WHERE p.result_type='option' AND p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM parameter_options o WHERE o.parameter_id=p.id);
INSERT INTO _chk SELECT 'options on non-option param', count(*) FROM parameter_options o JOIN test_parameters p ON p.id=o.parameter_id WHERE p.result_type<>'option';
INSERT INTO _chk SELECT 'test without any parameter', count(*) FROM tests t WHERE t.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM test_parameters p WHERE p.test_id=t.id AND p.kind='parameter');
INSERT INTO _chk SELECT 'package without items', count(*) FROM packages p WHERE p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM package_items i WHERE i.package_id=p.id);
SELECT name, n FROM _chk WHERE n > 0;
DO $$ BEGIN IF EXISTS (SELECT 1 FROM _chk WHERE n>0) THEN RAISE EXCEPTION 'catalog sanity FAILED'; END IF; END $$;
```

Note: a lab that has signed off ranges (`condition = NULL`) or added its own tests will legitimately trip `live range not flagged needs_review` / `test without any parameter`; the other checks must stay 0.
