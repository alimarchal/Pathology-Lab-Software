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

## Narrative template sign-off (ultrasound, Doppler, X-ray, ECG, echo, histopathology, cytology, PBF, marrow, culture, molecular)

Source: `database/seeders/Narrative/*` (called from `TestCatalogSeeder`, so `migrate:fresh --seed` and `php artisan lab:seed-catalog {company_id|all} [--refresh] [--dry-run]` both seed it).
Each template is an ordered list of sections with the usual **normal** wording pre-filled, plus a default impression and a default recommendation, so the reporter edits only what differs.
The wording is a conservative starting point written without a radiologist or pathologist: **every seeded template is stored `narrative_templates.review_status = 'needs_review'`**
(the same idea as `reference_ranges.condition = 'needs_review'`) and its description starts with "Seeded draft (needs clinical review before use)". Nothing is signed off.

What the seeder does and never does:
- create-if-missing by template code; a template the lab edited, renamed, deleted or created itself with the same code is never overwritten or resurrected;
- `--refresh` rewrites a template only while it is still `needs_review` AND its content still equals the fingerprint stored at seeding (`seed_hash`); the version is then raised by one. Edited or signed-off templates are counted as `narrative_templates_skipped_edited`;
- Radiology & Imaging tests (`kind = imaging`: 29 base ultrasound, Doppler, X-ray, ECG, echo tests plus the 317 of the radiology expansion below) are created because the catalog had none; no price is seeded (set prices in the price list);
- existing free-text catalog tests (histopathology, cytology, PBF, bone marrow, flow, culture and sensitivity, molecular / genetic text reports, immunofixation ...) are linked to a template and their `kind` becomes `narrative`
  so the narrative editor opens. A test that already has order lines keeps its analyte sheet and is reported as `narrative_tests_skipped_in_use`; run the seeder again when it is free. Structured result grids
  (allergy panels, ANA, Coombs, malaria, VDRL titre, IHC breast panel, the option-style PCR tests) stay on the analyte sheet by design.

Must be verified before go-live (radiologist for imaging / ECG / echo, pathologist for the rest):
1. **Every default "normal" sentence**: wording, completeness and anything that should NOT be pre-filled in your practice. The seeder deliberately does not pre-fill diagnoses (histopathology, FNAC, marrow, flow, molecular),
   blood culture negatives, or any measurement. Pap smear / PBF / urine culture are pre-filled with a normal result: confirm you accept that, and what your SOP says about unsatisfactory or contaminated specimens.
2. **Default impressions and recommendations** (imaging, ECG, echo, PBF, Pap): a hurried reporter could sign an unedited normal impression. Decide per template whether to keep, shorten or blank them.
3. **Measurement fields** have no normal limits (no `normal_low` / `normal_high`): kidney length, CBD diameter, endometrial thickness, fetal biometry, LV dimensions, QT/QTc, IMT etc. depend on age, sex, gestation, body size and the reference (for example INTERGROWTH-21st or Hadlock for fetal growth, ASE/EACVI for echo). Add limits you accept.
4. **Obstetric**: viability criteria, dating formulae, anomaly checklist, AFI / fluid wording and the "limitations" statement must follow your department protocol.
5. **Doppler**: the seeded wording is qualitative only (no velocity or index cut-offs).
6. **Histopathology**: gross / micro headings and the staging line; use a synoptic protocol (CAP / ICCR) for resections and state the edition you use. IHC scoring (for example ASCO/CAP HER2) is not seeded.
7. **Cytology**: Bethesda wording for the Pap template; adequacy options for FNAC / fluid.
8. **Culture and sensitivity**: culture result options, incubation wording, and the AST section (free text; CLSI breakpoint edition is yours). A positive blood culture must trigger your critical-call procedure.
9. **Molecular / special reports**: variant nomenclature (HGVS), classification scheme and limitation wording.
10. Each template's linked tests (Admin > Narrative templates, or `select t.code from tests t where t.narrative_template_id = ?`) and the department that signs it.

Sign-off (per template, after review in Admin > Narrative templates; saving an edit raises the version automatically):

    update narrative_templates
       set review_status = 'reviewed', reviewed_by = :user_id, reviewed_at = now(),
           description = regexp_replace(coalesce(description, ''), '^Seeded draft \(needs clinical review before use\)\. ?', '')
     where company_id = :company_id and code = :template_code and review_status = 'needs_review';

Review queue:

    select modality, code, name, version from narrative_templates
     where company_id = :company_id and review_status = 'needs_review' and deleted_at is null order by modality, sort_order;

Not covered / design notes: the template has one default recommendation, not per-section prompts; there is no automatic "abnormal" flag on narrative sections; units for SI/conventional display do not apply to narrative measurements.

## Catalog expansion (IDC / Chughtai / Drlogy gap list, non-radiology) - pathologist sign-off

Source: `database/seeders/Catalog/expansion/*.php` (one file per department + `packages.php`, `aliases.php`, `masters.php`, `retired.php`, `unit_conversions.php`), registered in `TestCatalogSeeder`
(`EXPANSION_FILES`). Same rules as the main catalog: create-if-missing, `--refresh` safe, every range `needs_review`, `verified_from_primary_source = false`, no prices.
Outcome of every gap row and every "verify by eye" name: `docs/research/full-gap-resolution.csv` (set = gap | verify). Radiology (RAD) gap rows are NOT part of this step.

Added: 342 tests (HEM 17, CHEM 31, IMM 53, ENDO 24, TM 1, MICRO 11, URS 58, HISTO 9, MOL 91, TOX 47) and 48 packages (compositions of our own tests only). 245 of the new tests are send-outs (`is_outsourced`).
New categories: IMM-NEURO, IMM-FUN, ENDO-DYN, CHEM-TDM, TOX-CONF, TOX-HM, MOL-GEN, MOL-NIPT, MICRO-ENV (RAD-MRI / CT / FLU / FUNC / MAM / DXA / NUC are left for the radiology step).
New sample types: hair, gastric lavage, stone, water, BAL fluid, referred isolate, non-biological material, amniotic fluid / CVS. New containers: trace-element tube, cell-free DNA tube, hair pouch, dry container, water bottle, capillary (POC), culture plate / slant.

Must be verified by the pathologist:
1. **Ranges.** A number was written only where an adult textbook consensus exists (CSF glucose / protein / chloride / cell count, BUN:creatinine ratio, corrected calcium, GTT-100 g Carpenter-Coustan limits, MetHb, NRBC, ACTH-stimulation peak, midnight cortisol, FENa, Light criteria, albumin-creatinine ratio, WHO semen leukocytes, WHO water arsenic 10 ug/L and coliform absence). All are `unverified` / `who` and `needs_review`.
   Assay-specific analytes (clotting-factor assays, IPF, Ret-He, ADAMTS13, FDP, galectin-3, RBC folate, biotin, ACE, TDM drugs, trace metals, toxicology levels, hormones, autoantibodies, viral loads, CSF lactate / LDH, 24 h copper / amylase / PBG, QFIT, timed-insulin points) carry **no number**: a text range "Per manufacturer insert / lab-established range", tagged `manufacturer_insert_required`. Enter the insert value before go-live.
   BNP carries the widely used 100 pg/mL acute-heart-failure rule-out limit as a text note, tagged `manufacturer_insert_required` (decision limits are assay-specific).
2. **No critical values were seeded** for the expansion tests. Add call-now limits per the lab policy (e.g. methanol, cyanide, flecainide, sirolimus).
3. **Send-out routing**: each send-out needs a referral lab, container, TAT and price decision. TAT values for send-outs are placeholders (96-672 h).
4. **Calculated tests** use only the existing `[CODE]` formula engine (no sqrt): `CCA`, `BUNCR`, `FIB4` (needs the square root of ALT entered by the user), `APRI`, `FSE`, `URECLE`, `FAI`, `ADRR`, `LIGHT`, `FL-AGR`, `CSF-GLR`, `CSF-ALBQ`, `UANGAP`, `UCLCRE`, `UUACR`, `U24ACR`, `OGTT-INS` (HOMA-IR), peak / nadir of the dynamic tests (`ACTHST`, `GHSTIM`, `GHSUPP`), plus the existing `SAAG`.
5. **Dynamic tests** (`ACTHST`, `CAHSTIM`, `GHSTIM`, `GHSUPP`, `INSTIME`, `DSTLOW`, `DSTHIGH`, `CORTMN`, `OGTT-INS`, `GTT100`) hold one numeric parameter per time point; protocols (dose, route, sampling times) are in the preparation text and must match the lab SOP.
6. **Fluid chemistry**: one test per analyte with a fluid-source selector (`FL-*`), CSF-specific tests (`CSF-*`), and calculated `LIGHT`, `SAAG`, `CSF-GLR`, `CSF-ALBQ`. No universal limits exist for pleural / ascitic / synovial values; they are interpreted against the paired serum value.
7. **Toxicology / genetics / NIPT**: result type is detected / not detected or a free-text report; the referral laboratory issues the interpretation. Brand-name products (NIFTY, Panorama, Signatera, FoundationOne ...) are listed only as search aliases of a generic assay.
8. **Obsolete or disputed tests kept for referral requests**: `LECELL` (LE cells), `URECLE` (urea clearance), `FOODIGG` (IgG food intolerance; validity disputed - management decision).

Patient-safety changes (see also the "Needs schema / design decision" list):
- **BNP vs NT-proBNP**: alias `BNP` removed from `PROBNP`; separate test `BNP` (EDTA plasma). Existing databases: `lab:seed-catalog {company} --refresh` removes the old alias (`retired.php`).
- **Rapid card vs laboratory immunoassay**: `HBSAG` / `ANTIHCV` / `HIV` are rapid cards (method named), `HBSAGC` / `ANTIHCVC` / `HIVC` are CLIA / ELISA; kept separate. HBV / HCV / HIV PCR: qualitative and quantitative are separate tests with the form in the name and in the method; the ambiguous aliases `HBV PCR`, `HCV PCR`, `Hepatitis B PCR` were removed; new `HIVQL`; "HBV / HCV / HIV NAT" are aliases of the qualitative tests.
- **T-SPOT.TB** (`TSPOTTB`, lithium-heparin tube) is never aliased with QuantiFERON (`QUANTI`); the generic alias `IGRA` was removed from `QUANTI`.
- **Partially covered assays now complete**: Brucella ELISA IgG / IgM, Leptospira IgG, Mycoplasma IgG (+ Mycodot), HDV IgM, cyclosporine C2, urine / blood / hair / gastric-lavage toxicology confirmation, midnight cortisol, DST (low dose 2-day, high dose 8 mg), ACTH stimulation, GH stimulation / suppression, timed insulin, GTT 100 g, fluid and CSF chemistry.
- Provenance rules (`App\Support\Lab\RangeProvenance`): CHEM-TDM, TOX-CONF, TOX-HM and the listed text-only analytes -> `manufacturer_insert_required`; `SLPC` -> `who` (semen); `WATARS`, `WATCULT` -> `who` (drinking-water guideline, edition not recorded).
- Not added (see the CSV): analyser research parameter B/N ratio, veterinary biopsy, IDC "Transplant panel profile 1/2" (content undefined), unidentifiable Drlogy names (CRT, DNPH, GSBV, Microbiology, RT PCR).


## Radiology & Imaging expansion (IDC / Chughtai / Drlogy RAD gap rows) - radiologist sign-off

Source: `database/seeders/Catalog/expansion/radiology.php` (tests, prep text, template link `tpl`, `out` = is_outsourced) and `database/seeders/Narrative/modalities.php` (10 generic templates).
Seeded by `NarrativeTemplateSeeder` (so `migrate:fresh --seed` and `lab:seed-catalog {company|all} [--refresh] [--dry-run]` both run it). Create-if-missing by code; idempotent; a lab's own edits are never overwritten.
Resolution of every RAD gap row (261) and the 10 deferred ultrasound names: `docs/research/full-gap-resolution.csv` (outcome added_test / merged_alias / alias_added / new_test).

Scope: 317 new imaging tests (346 with the base 29; per category incl. base): CT 66, MRI/MRA 95, fluoroscopy 27, nuclear 11 (all 199 `is_outsourced = true`, referral services), mammography 4, DEXA 2, ultrasound 47, Doppler 29, X-ray 46, cardiac 10, functional 9.
Contrast / side variants of one study are ONE orderable test (the contrast used is a required pick-list in the report; 20 duplicate or variant gap rows are aliases of their main test). If the lab bills with / without contrast differently, create separate priced entries or price-list lines.
Not added on purpose: image-guided biopsy / drainage / ablation / nerve-block procedures, contrast and consumable charges, film charges, home-care ECG and portable-service charges (they are billing items, see full-gap-excluded.csv).
New categories: RAD-CT, RAD-MRI, RAD-FLU, RAD-NUC, RAD-MAM, RAD-DEXA (the gap list said RAD-DXA), RAD-FUNC.

Generic vs specific:
- ONE generic template each for CT (`CT-GEN`), MRI / MRA / MRV / MRCP (`MRI-GEN`), fluoroscopy and contrast studies (`FLU-GEN`), nuclear / PET (`NUC-GEN`), mammography (`MAM-GEN`, BI-RADS), DEXA (`DEXA-GEN`); plus `USG-GEN`, `DOP-GEN`, `CARD-FN` (stress ECG, Holter, ABPM, stress echo) and `FUNC-GEN` (audiometry, EEG, EMG/NCS, spirometry) for variants without a dedicated template. No per-protocol MRI templates were written.
- Specific existing templates are reused where they fit: obstetric twin / triplet / NT / BPP scans -> USG-OB1/2/3, paediatric abdomen -> USG-ABD, repeat gallbladder -> USG-HBS, TVS-based follicular study and cervical length -> USG-TVS, TRUS -> USG-PELVIS-M, varicose-vein Doppler -> DOP-VEN-LL, X-ray views -> XR-CHEST / XR-SPINE / XR-LIMB / XR-GEN, TEE, paediatric and fetal echo -> ECHO-TTE.

Must be verified before go-live (radiologist / cardiologist / nuclear physician):
1. **Which of these your centre does in-house.** Everything CT / MRI / fluoroscopy / nuclear is flagged `is_outsourced = true`; set it to false for the modalities you own. Mammography, DEXA, ultrasound, X-ray, ECG, echo and functional tests are seeded in-house (false).
2. **Prep text** (written originally, every test): fasting, full bladder, bowel preparation, contrast safety (creatinine / eGFR, allergy, metformin, asthma), pregnancy and breastfeeding warnings (CT, X-ray, fluoroscopy, nuclear, mammography, DEXA and MRI), MRI metal / pacemaker / implant screening. These are prep text only; there is no structured contrast or pregnancy flag (schema unchanged). Confirm each against your SOPs and the actual referral centre's instructions.
3. **TAT** (hours) is a placeholder per modality (CT 24, MRI 48, nuclear 72, PET-CT 96, ultrasound 4, Doppler 8, cardiac 8, functional 24).
4. **Generic templates** are `needs_review`. They carry NO prefilled impression (the reporter writes it), the contrast / BI-RADS / breast composition / DEXA classification / stress-test result pick-lists have NO default, and no safety question (contrast, pregnancy, metal) is stored as a negative default. Section defaults are conservative normal wording only for the examined region; delete sections outside the field of view. No numeric limits (T-score cut-offs, velocities, uptake, EF) are seeded.
5. **Twin / triplet obstetric scans** use the single-fetus template: report each fetus in free text until a multiple-pregnancy template is authored.
6. Sex restriction (`applicable_sex`) is set only for obviously sex-specific tests (obstetric, TVS, HSG, penile / scrotal Doppler, prostate, retrograde urethrogram).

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
INSERT INTO _chk SELECT 'test without any parameter', count(*) FROM tests t WHERE t.deleted_at IS NULL AND t.kind = 'lab' AND NOT EXISTS (SELECT 1 FROM test_parameters p WHERE p.test_id=t.id AND p.kind='parameter');
INSERT INTO _chk SELECT 'package without items', count(*) FROM packages p WHERE p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM package_items i WHERE i.package_id=p.id);
SELECT name, n FROM _chk WHERE n > 0;
DO $$ BEGIN IF EXISTS (SELECT 1 FROM _chk WHERE n>0) THEN RAISE EXCEPTION 'catalog sanity FAILED'; END IF; END $$;
```

Imaging / narrative tests (`tests.kind <> 'lab'`) have no analyte parameters by design and are excluded from that check.

Note: a lab that has signed off ranges (`condition = NULL`) or added its own tests will legitimately trip `live range not flagged needs_review` / `test without any parameter`; the other checks must stay 0.

## Sign-off items from the review-2 resolution (narrative confirmation and catalog data fixes)

Details and the per-finding table are in `docs/catalog-domain-review-2.md`, section "Resolution".

- [ ] Narrative reports: normal wording is a proposal; each section must be confirmed (edit, per-section Confirm, or the audited "Confirm all sections as normal"). The radiologist/pathologist lead must accept this workflow and review every `default_text` and each template's `impression_default` (offered only through the logged "Insert normal impression" action).
- [ ] Required fields carry no default (ECG rhythm, Pap adequacy and category, urine culture result, stool O&P result, PBF parasite statement, SP stain/IHC result, obstetric number/cardiac activity). Confirm the lists of options with the lead.
- [ ] New containers GLU (fluoride/oxalate), MIC (Michel transport), WTC (water sample). Confirm they exist in the stock list and carry the right colours.
- [ ] New tests to price and activate: UALBSPOT, ANTIDTIT, EOSSPT, GALMANBAL, JCVQC, BX-RENIF, BX-SKINIF. Renal and skin biopsies are ordered as the packages PKG-RENALBX and PKG-SKINBX (one container per test).
- [ ] Donor screening packages PKG-XMSCR and PKG-XMNAT were removed. A donor needs its own identity (blood-bank module) before donor results can be reported; until then no donor result may be attached to a recipient order.
- [ ] Clinical sign-off needed for: FIB-4 (now automatic, uses `sqrt`) and APRI cut-offs, ACTH/GH/DSTHIGH cut-offs (now "protocol/manufacturer-specific" text), FAI (female only, unitless), methaemoglobin critical note, TDM and urgent send-out TATs.
- [ ] The dev/test DB event whitelist on `audit_logs` only allows a fixed set of event names; narrative audit entries are stored as event `custom` with the name in `new_values.event`.

## Data audit resolution (docs/research/data-audit.csv) - pathologist and radiologist sign-off

Full counts, the list of items where the resolution is stricter than the CSV, and what was not applied are in `docs/research/data-audit-summary.md`, section "Resolution". The audit's confidences are the reviewer's own judgement, not citations: nothing below makes a number verified.

Rule applied: a number stays only if it genuinely exists internationally and the audit rated it at least 90 %. Every other range lost its number and now prints an honest text ("Assay/method specific: use the manufacturer insert", "Interpret per manufacturer/protocol", "No validated paediatric reference range: refer to age-specific source"), stored as `manufacturer_insert_required`. Numeric ranges 850 -> 152, critical limits 344 -> 93 values (227 -> 50 rows).

- [ ] Choose, per analyte, the reference source your lab uses (own verification study, manufacturer insert, IFCC / CLSI / textbook) and enter the numbers in the range editor with a citation. Priority: the analytes your lab prints most (CBC, glucose, creatinine, urea, electrolytes, LFT, lipids, TSH / FT4, HbA1c). Until then those results print without H/L flags: that is intended, not a fault.
- [ ] Paediatric ranges: no paediatric number was invented. 545 paediatric range rows (and any child outside every band) print "No validated paediatric reference range". Add sourced age/sex bands before reporting children.
- [ ] Critical values: 177 of the 227 critical rows were removed. The 50 that remain (sodium, potassium, calcium, glucose-style, Hb 7 / 20 g/dL, neutrophils 0.5, lactate, blood gas) are the audit's "standard" set but still need the lab director's critical-value policy. Troponin: define your own call-now rule against the 99th percentile of YOUR assay.
- [ ] Troponin (TROPI / TROPT): the stored 99th percentiles belonged to one analyser while the method field said CLIA/ELFA. They were removed; enter the sex-specific 99th percentile URL from your assay insert.
- [ ] Retired tests (deactivated, never deleted): HAMS, LECELL, TBAB (WHO advises against TB serology), SOD, PROC3, FOODIGG, LIFEGEN, UD-MQL, UD-PPX, ADA (use ADA-PL / ADA-CSF), DOP-SINGSH, MRI-SPECPR. Merged into another test as aliases: MYCODOTG -> MYCOIGG, MYCODOTM -> MYCOIGM, USG-ANTEFE -> USG-OB2, TUBP -> FL-HSG, CT-ALLJOIN -> CT-BONEJOI. Package PKG-CHEM7 is merged into PKG-BMP. Confirm none is still printed on a price list or leaflet; reactivate one in the test editor if you really offer it.
- [ ] Renamed in place (same record, the old code stays as an alias): RC-ETTTEST -> CARD-ETT, PKG-HEPB -> PKG-HEPSCR (a viral hepatitis screening package, not a hepatitis B test); names: TUBEX (typhoid IgM rapid), UD-METH, HCVRESIST (HCV only; HBV resistance is a separate assay not seeded), USG-FIBR (transient elastography), CT-ANGIBRA, CNVSEQ, FPSA, HIVCONF, PKG-CHEM12. Parameter codes: CBC `PCT` -> `PLTCRIT` (it clashed with the procalcitonin test), PT `PTT` -> `PT-PAT`. Analyzer maps use parameter ids and keep working; any hand-written code map or interface that names the old codes must be updated.
- [ ] Free testosterone (both sexes) and BHCG-PREG weekly values: numbers removed (the female limit was a unit error, the weekly table is assay dependent). Enter your method's ranges.
- [ ] OGTT: the 1-hour value has no diagnostic limit outside pregnancy; OGTT-GDM keeps the IADPSG 92 / 180 / 153 mg/dL limits (confirm the national protocol).
- [ ] Insulin SI conversion now uses 6.0 pmol/L per uIU/mL (WHO IS 66/304, IFCC) instead of 6.945; the galectin-3 molar conversion was removed (no fixed molecular weight). Confirm with your insulin assay insert.
- [ ] MALB is now urine albumin (mg/L) + urine creatinine (mg/dL) with a calculated ACR (mg/g, A1 < 30). Existing open orders keep their value; confirm the entry units with your analyser.
- [ ] MANTOUX has no specimen (sample type "Not applicable (in-vivo test)") and carries the CDC / ATS risk-group cut-offs (5 / 10 / 15 mm) in its text; confirm against the national TB programme. BTCT now has a plain tube; TUBEX TAT is 24 h (outsourced).
- [ ] Fasting preparation text added to CTX, CPEP, GH, LDL, FE, BSFR, INSR. A test that is flagged fasting can no longer be seeded without preparation text.
- [ ] Imaging sex restrictions: MRI-FETA, USG-OBST3D, USG-FETAWE are female only, MRI-PROS is male only.
- [ ] Narrative templates: ECHO-TTE, DOP-CAR, DOP-VEN-LL, DOP-ART-LL no longer offer a canned normal impression (a "no DVT" / "normal heart" line must be written by the reporter). The other 15 normal impressions are proposals inserted only by the logged "Insert normal impression" action after every section is confirmed; the radiologist lead must accept this. USG-OB2 has separate AFI and DVP fields; DOP-CAR has right / left internal carotid stenosis grade lists (categories: none, < 50 %, 50-69 %, >= 70 %, near-occlusion, occluded).
- [ ] Not changed by this audit and still open: PKG-CARD (enzymes inside a risk package), PKG-MEN (PSA for every man), PKG-COUPLE (sex-restricted tests), `sample_volume_ml` empty for all tests, the analyzer machine library (separate owner).

SQL sanity (add to the run above; every count must be 0 after seeding or `--refresh`):

```sql
SELECT 'numeric range with manufacturer-insert text' AS chk, count(*) FROM reference_ranges WHERE deleted_at IS NULL AND (low IS NOT NULL OR high IS NOT NULL) AND text_range IN ('Assay/method specific: use the manufacturer insert', 'Interpret per manufacturer/protocol', 'No validated paediatric reference range: refer to age-specific source')
UNION ALL SELECT 'range without provenance note', count(*) FROM reference_ranges WHERE deleted_at IS NULL AND (citation IS NULL OR source_type IS NULL)
UNION ALL SELECT 'fasting test without preparation', count(*) FROM tests WHERE deleted_at IS NULL AND is_active AND fasting_required AND coalesce(preparation, '') = ''
UNION ALL SELECT 'lab test without sample type', count(*) FROM tests WHERE deleted_at IS NULL AND is_active AND kind <> 'imaging' AND sample_type_id IS NULL
UNION ALL SELECT 'active package member that is retired', count(*) FROM package_items i JOIN tests t ON t.id = i.test_id WHERE NOT t.is_active OR t.deleted_at IS NOT NULL;
```
