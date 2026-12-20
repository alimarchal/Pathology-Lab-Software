# Reference ranges: what ships, what the lab must do

The software ships a number only where the source is firm. Everything else is a text placeholder, and each lab enters its own sourced
ranges (its pathologist is responsible for them). This page is the whole process.

## What ships

Counts are from a freshly seeded company (`lab:seed-catalog`); `php artisan lab:ranges:report` prints the live figures for a company.

| Item | Count | Meaning |
|---|---|---|
| Numeric reference ranges (low and/or high) | 181 | Shipped as `needs_review`, never `verified`. 152 compiled/WHO rows plus 29 web-sourced rows with a URL citation (see "Research log"). |
| Text-only ranges | 1142 | No number: about 300 "Assay/method specific: use the manufacturer insert", 273 "No validated paediatric reference range", 104 "Interpret per manufacturer/protocol", 77 "Per manufacturer insert / protocol" variants, 280 qualitative ("Negative", "Not detected", "Non-reactive") and 106 other short texts. |
| Numeric parameters needing a range | 561 of 720 | "Range needed" (588 before the research pass). |
| Template rows (open bands) | 915 | 792 text-only bands of numeric parameters + 123 numeric parameters with no range row at all. |

A shipped range carries `source_type` (`who`, `textbook`, `manufacturer_insert_required`, `unverified`) and a citation that says what is and is not known.
`verified_from_primary_source` is always false until a person declares it.

## What the lab must do

| Step | Where | Who |
|---|---|---|
| 1. Download the fill-in template | Settings > Catalog > Import reference ranges > "Download fill-in template" (or `php artisan lab:ranges-template --company=SLUG --out=file.csv`) | Owner / Branch Manager (`catalog.ranges_import`) |
| 2. Fill `low`, `high`, optional critical limits and `source_name` on the rows the lab can support from its own source; leave the others empty | Spreadsheet | Pathologist |
| 3. Check the file (nothing is saved) | Same screen > "Check file", or `php artisan lab:import-ranges file.csv --company=SLUG --dry-run` | Owner / Branch Manager |
| 4. Apply | "Import N range(s)", or `php artisan lab:import-ranges file.csv --company=SLUG --user=EMAIL` | Owner / Branch Manager |
| 5. Sign off what was imported without a verification declaration | Settings > Catalog > Reference range review | Pathologist (`results.approve`) |

"Export current ranges" produces the same columns for every live range plus `source_type`, `verified_from_primary_source`, `needs_review`, so a
pathologist can review the whole catalog in a spreadsheet. The export can be imported again unchanged (every row reports "Already in the catalog").

## CSV columns

Header row required, column order free, extra columns (the template's `department`, `test_name`, `name`, `current_range`) are ignored.
`test_code`, `parameter_code` and `source_name` must be present as columns, plus at least one of `low`, `high`, `text_range`.

| Column | Required | Rule |
|---|---|---|
| `test_code`, `parameter_code` | yes | An active parameter of this company's catalog (case-insensitive). Another company's codes are unknown. |
| `sex` | no (default `A`) | `M`, `F` or `A` (all). |
| `age_from`, `age_to`, `age_unit` | no | Window from `age_from` up to, not including, `age_to`. Empty `age_from` = 0, empty `age_to` = no upper limit. Unit `d`, `w` (7 d), `m` (30 d), `y` (365 d), the same units the catalog uses. Must resolve to whole days; `age_to` > `age_from`; at most 60000 days. |
| `low`, `high` | one of them for a numeric range | Plain numbers (decimal point, no `<`, `>` or units). `low` <= `high`. |
| `unit` | yes when numbers are given and the parameter has a unit | Must equal the parameter unit, or be convertible through the stored SI/conventional factor of that analyte (the limits are converted and the row shows a note). Otherwise the row is refused. |
| `critical_low`, `critical_high` | no | `critical_low` <= `low`, `critical_high` >= `high`. Not allowed alone. |
| `text_range` | no | Printed text, up to 255 characters; with numbers it is kept next to them. |
| `source_name` | yes, on every row that saves something | For example `In-house verified`, `Tietz 7th ed. table X`, `WHO 2011`, the reagent insert name. |
| `source_note` | no | Free text added to the citation. |
| `verified_by`, `verified_date` | both or neither | Name and `YYYY-MM-DD` (not in the future). Stamps the range verified and signed off, but only when the importing user holds `results.approve`; otherwise the row imports as `needs_review` with a warning. |

How the declared source is stored:

| `source_name` contains | `source_type` |
|---|---|
| IFCC | `ifcc` |
| CLSI, EP28 | `clsi` |
| WHO, World Health | `who` |
| study, population, cohort | `population_study` |
| Tietz, Harrison, Henry, textbook, "ed.", "edition", "table" | `textbook` |
| anything else ("In-house verified", a manufacturer insert) | `lab_defined` |

A four-digit year in the source name becomes `source_year`. The citation is `source_name. source_note. Verified by NAME on DATE.`
An optional `source_type` column can force one of the six types above. A range with no declaration of verification is never marked verified.

## Validation and apply rules

| Rule | Behaviour |
|---|---|
| Empty row (no low, high, text, critical) | Skipped silently (an unfilled template row). |
| Any invalid row | The whole file is refused: nothing is saved. The check and the apply run the same code, so the preview is exactly what the apply does. |
| Overlap | A new band may not overlap an existing live band of the same parameter and sex (same rule as the database constraint and the range editor). Rows of one file may not overlap each other. |
| Band that holds only a text placeholder | Replaced in place (same id, so nothing pointing at it breaks); the "no range" text is cleared. |
| Same band, numeric range already there | Same numbers: reported "Already in the catalog", nothing changes (re-import is idempotent). Different numbers: refused; edit or delete it in the catalog editor first. |
| Transaction and audit | One transaction. Each range row is audited (created / updated) and one `ranges_imported` entry records the file name, counts and sources. |
| Permission | `catalog.ranges_import` (Owner and Branch Manager by default); tenant scoped, a company only sees and changes its own catalog. |
| Limits | 4 MB, 5000 rows per file. |

The catalog range editor follows the same rules: a new or changed numeric range needs a source (field "Source"), the type is detected from it
or chosen, and overlap, ordering and critical-limit checks are identical. A text-only range needs no source.

## What the lab sees while ranges are missing

| Where | Display |
|---|---|
| Result sheet | A "Range needed" badge on every numeric or calculated parameter that has no numeric range for that patient (sex and age). |
| Settings > Catalog > Tests | A red "N need a range" badge per test and a "Range needed" filter. |
| Test editor | A "Range needed" badge on each parameter without a numeric range. |
| Import screen | "Ranges coverage": percentage and counts of numeric parameters with a range, and open bands. |
| Dashboard (owners and managers) | A hint with the same figures and a link to the import screen; hidden when nothing is missing. |

### How flags work when no numeric range exists

| Situation | Result |
|---|---|
| No numeric range for the patient | No Low/High/Critical flag is computed: the flag is empty and nothing is claimed. The printed reference column shows the text placeholder, or nothing. |
| Patient under 18 and no band covers the age | The "No validated paediatric reference range: refer to age-specific source" text is shown; the adult range is never used as a stand-in. |
| Only a text range such as "Negative" | Printed as written; qualitative results are not flagged by numbers. |
| Numeric range present | Normal limits and critical limits are inclusive; critical wins over low/high. A range entered later applies to new results; a finished result keeps the range it was reported with. |

## Sign-off

1. The pathologist reviews the exported ranges (or the import preview) against the named source.
2. Ranges imported with `verified_by` and `verified_date` are signed off at import by a user holding `results.approve`; all others stay
   `needs_review` until signed off in Settings > Catalog > Reference range review.
3. Changing the numbers, band, critical limits or text of a verified range resets it to `needs_review` automatically (database trigger), and the
   reset is audited.
4. `php artisan lab:ranges:report` counts ranges per source type, verified and awaiting review, for the sign-off meeting.

The software does not decide that a range is clinically valid; the lab does, by naming its source and having it verified.


## Research log: web-sourced ranges (2026-12-19)

Goal: raise numeric coverage only where a public, citable source states the number. Data file: `database/seeders/Catalog/sourced_ranges.php`
(each row names its source; `TestCatalogSeeder::applySourced` merges it, clipping only the text-only placeholder it replaces). Every row ships
`needs_review`, `verified_from_primary_source = false`, no critical limits (none of the sources states one), adult band (18 y and over) unless the
source names another population. `source_type` is `textbook` for MedlinePlus / NIH / NCEP pages (the nearest existing type for a published reference;
there is no "guideline" type) and `who` for the WHO guideline. Tests: `tests/Feature/Catalog/SourcedRangesTest.php`.

Method note: the build environment could not fetch publisher pages directly (see "Blocked"). Numbers were read from WebSearch result summaries that
quote the publisher page, and each citation carries the publisher URL and the look-up date. A pathologist must confirm them on the live page before
sign-off. Nothing was taken from memory, from a competitor lab (Chughtai, IDC, Drlogy) or derived by unit conversion.

### Coverage before / after (numeric parameters with a numeric range)

| Department | Numeric parameters | With range before | With range after | Gain |
|---|---|---|---|---|
| Clinical Chemistry | 234 | 64 | 78 | +14 |
| Hematology | 93 | 29 | 31 | +2 |
| Urine, Stool & Body Fluids | 150 | 25 | 35 | +10 |
| Microbiology | 4 | 2 | 3 | +1 |
| Endocrinology & Hormones | 131 | 3 | 3 | 0 |
| Immunology & Serology | 43 | 5 | 5 | 0 |
| Tumor Markers | 29 | 3 | 3 | 0 |
| Toxicology & Drug Screen | 20 | 1 | 1 | 0 |
| Molecular & PCR | 16 | 0 | 0 | 0 |
| Total | 720 | 132 | 159 | +27 parameters (29 range rows) |

### Added (source, URL, population, unit)

| Parameter(s) | Range | Source (looked up 2026-12-19) |
|---|---|---|
| Direct bilirubin (BIL, DBIL, IBIL, LFT) | adult up to 0.3 mg/dL | MedlinePlus Bilirubin blood test, https://medlineplus.gov/ency/article/003479.htm |
| BUN (BUN, RFT, UREA-CREAT) | adult 6-20 mg/dL | MedlinePlus BUN blood test, https://medlineplus.gov/ency/article/003474.htm |
| Fibrinogen | adult 200-400 mg/dL | MedlinePlus Fibrinogen blood test, https://medlineplus.gov/ency/article/003650.htm |
| Ionized calcium (CAI, ABG) | adult 1.20-1.40 mmol/L | MedlinePlus Calcium - ionized, https://medlineplus.gov/ency/article/003486.htm |
| pO2 (ABG) | adult 75-100 mmHg | MedlinePlus Arterial blood gas test, https://medlineplus.gov/lab-tests/arterial-blood-gas-abg-test/ |
| Reticulocytes % | adult (not anaemic) 0.77-2.26 % | MedlinePlus Reticulocyte count, https://medlineplus.gov/ency/article/003637.htm |
| CSF protein (2 tests), CSF glucose, CSF chloride | adult 15-60 mg/dL, 50-80 mg/dL, 115-130 mmol/L | MedlinePlus CSF analysis, https://medlineplus.gov/ency/article/003369.htm |
| Creatinine clearance | M 97-137, F 88-128 mL/min (falls with age) | MedlinePlus Creatinine clearance test, https://medlineplus.gov/ency/article/003611.htm |
| 24 h urine Na, K, Cl, uric acid, calcium | 40-220, 25-125, 110-250 mmol/24h; 250-750, 100-250 mg/24h (intake dependent) | MedlinePlus urine sodium/potassium/chloride/uric acid/calcium (articles 003599, 003600, 003601, 003616, 003603) |
| Urine osmolality (random) | adult 50-1200 mOsm/kg | MedlinePlus Osmolality urine test, https://medlineplus.gov/ency/article/003609.htm |
| 25-OH vitamin D | lower limit 20 ng/mL only | NIH Office of Dietary Supplements, https://ods.od.nih.gov/factsheets/vitaminD/healthprofessional/ (Food and Nutrition Board cut-offs) |
| LDL cholesterol (LIPID, LDL) | adult up to 100 mg/dL (optimal) | NCEP ATP III 2001, NHLBI At-a-glance archive, https://webarchive.library.unt.edu/eot2008/20080917120629/http:/www.nhlbi.nih.gov/guidelines/cholesterol/atglance.htm |
| Ferritin | lower limit 12 ug/L (28 d to under 5 y), 15 ug/L (5 y and over); no inflammation adjustment encoded | WHO guideline on ferritin (2020), https://apps.who.int/iris/bitstream/handle/10665/331505/9789240000124-eng.pdf |

### Refused (kept text-only on purpose)

| Group | Why |
|---|---|
| Immunoassay hormones, tumour markers, thyroid (TSH, FT3, FT4), cortisol, gonadotrophins, prolactin, insulin, PTH, vitamins B12/folate/A/E/C/B1/B6 | Method and analyser dependent; no method-independent firm source found. Stay "use the manufacturer insert". |
| Troponin I/T, BNP, NT-proBNP, procalcitonin, CK-MB, myoglobin | Assay-specific 99th percentiles / cut-offs. |
| ALT, AST, ALP, GGT, CK, LDH, amylase, lipase, cholinesterase | Temperature and reagent dependent; the IFCC 37 C intervals could not be fetched. |
| PT, APTT, factor assays, antithrombin, protein C/S, D-dimer, anti-Xa, PFA | Reagent specific. |
| Immunoglobulins, C3/C4, ceruloplasmin, haptoglobin, CRP | MedlinePlus values exist but are nephelometry/turbidimetry dependent, and the CRP page mixes mg/dL (CRP) and mg/L (hs-CRP). |
| Magnesium, total protein, iron/TIBC | Two MedlinePlus pages disagree (magnesium 1.7-2.2 vs 1.6-2.6; total protein 6.5-8.1 vs 6.0-8.3; iron and TIBC values appear swapped between the two iron pages). No tie-breaker, so none shipped. |
| WBC differential % (neutrophils, lymphocytes, monocytes, eosinophils, basophils) | Only an old (2007) MedlinePlus print copy was found; not current. |
| Blood urea (urea, not nitrogen) | Would need a BUN-to-urea conversion; a derived number is not shipped. |
| Anion gap | No range in the MedlinePlus results. |
| Glucose tolerance thresholds (GTT100, GCT, OGTT 1 h), HbA1c eAG | Diagnostic cut-offs ("equal or above"), not reference intervals; the 1-hour OGTT value has no diagnostic limit outside pregnancy. |
| Semen non-progressive and immotile % | WHO 6th edition gives no lower reference limit for these; the other semen limits already ship (WHO). |
| Paediatric and neonatal bands, pregnancy-specific ranges, critical limits | No source in this pass states them; text placeholders remain. |

### Sources used

MedlinePlus (US National Library of Medicine) pages listed above; NIH Office of Dietary Supplements vitamin D fact sheet; NHLBI / NCEP ATP III
2001 classification (archived copy at UNT web archive); WHO guideline on use of ferritin concentrations (2020). Seen in search results but not
used (context only): ADA Standards of Care glucose categories (pmc.ncbi.nlm.nih.gov article pages), WHO folate thresholds (several different
cut-offs for different purposes, so no single range), WHO 6th-edition semen limits (already in the catalog).

### Blocked hosts

Direct fetches (WebFetch and curl through the agent proxy) were refused or did not resolve for: medlineplus.gov, www.ncbi.nlm.nih.gov,
pmc.ncbi.nlm.nih.gov, ods.od.nih.gov, www.who.int, iris.who.int, www.nhs.uk, www.cdc.gov, europepmc.org, diabetesjournals.org, en.wikipedia.org.
Only WebSearch worked. To let a pathologist-reviewer or a later pass read the pages themselves, allow those hosts in the session network settings.


## Batch A (2026-12-20): chemistry, endocrinology, tumour markers, serology, TDM, vitamins

Data file: `database/seeders/Catalog/sourced_ranges_a.php` (merged with `sourced_ranges.php` and every other `sourced_ranges*.php` by
`TestCatalogSeeder::loadSourced`; a duplicate source or `TEST.PARAM` key across files throws). Tests: `tests/Feature/Catalog/SourcedRangesATest.php`.
This pass read the real page text of medlineplus.gov (direct fetch, 2026-12-20), not search snippets. Every row ships `needs_review`,
`verified_from_primary_source = false`, source type `textbook`, no critical limits.

### Coverage (numeric parameters with a numeric range)

| Department | Numeric params | Before | After | Gain |
|---|---|---|---|---|
| Clinical Chemistry (incl. TDM) | 234 | 78 | 90 | +12 |
| Endocrinology & Hormones | 131 | 3 | 3 | 0 |
| Immunology & Serology | 43 | 5 | 5 | 0 |
| Tumor Markers | 29 | 3 | 3 | 0 |
| Toxicology & Drug Screen | 20 | 1 | 1 | 0 |

"Before" is the state after the 2026-12-19 pass. 18 range rows were added on 14 TEST.PARAM keys.

### Added

| Parameter(s) | Range | Population / unit | Source |
|---|---|---|---|
| Lithium (LITH) | 0.5-1.2 | mmol/L, 12 h post-dose, therapeutic target | MedlinePlus Therapeutic drug levels, https://medlineplus.gov/ency/article/003430.htm |
| Amikacin peak / trough | 20-25 / 5-10 | ug/mL | same |
| Gentamicin peak / trough | 5-10 / 0.5-2 | ug/mL | same |
| Phenobarbital, valproic acid, theophylline | 15-40, 50-100, 8-20 | ug/mL | same |
| Ammonia | 10.7-32 | umol/L, adult | MedlinePlus https://medlineplus.gov/ency/article/003506.htm |
| Magnesium | 1.7-2.2 | mg/dL, adult | MedlinePlus https://medlineplus.gov/ency/article/003487.htm |
| Serum iron (FE, IRON) | M 59-158, F 37-145 | ug/dL, adult | MedlinePlus https://medlineplus.gov/ency/article/003488.htm |
| TIBC (IRON, TIBC) | M 171-505, F 149-492 | ug/dL, adult | MedlinePlus https://medlineplus.gov/ency/article/003489.htm |

Carbamazepine (4-12) and phenytoin (10-20) already carry numbers that equal the same TDM page, so no change.

### Intentionally text-only (reason)

| Group | Reason |
|---|---|
| TSH, FT3, FT4, T3, T4, cortisol, ACTH, PTH, gonadotrophins, prolactin, oestradiol, testosterone, insulin, C-peptide, calcitonin, gastrin, EPO, renin | MedlinePlus pages print an interval but name no method and say it varies by lab; immunoassay dependent. Cortisol and TSH pages add population/time caveats (8 am only; pregnancy). |
| Tumour markers (CEA, AFP, PSA, CA 125/19-9/15-3, others), troponin, BNP, procalcitonin, CK-MB, myoglobin | Assay-specific; CEA/AFP pages print one interval without a method. |
| ALT, AST, ALP, GGT, LDH, amylase, lipase, CK | Two MedlinePlus pages disagree on ALP (40-129 vs 20-130); no temperature/reagent stated; CK page prints mcg/L, not U/L. |
| Total protein | MedlinePlus pages disagree: 6.5-8.1 (total protein, SPEP pages) vs 6.0-8.3 (CMP page). |
| Digoxin | Two MedlinePlus pages disagree: 0.5-1.9 vs 0.8-2.0 ng/mL. |
| Ferritin (sex intervals), folate, B12, vitamins A/C/E/K/B1/B6, zinc, copper, selenium | Assay-dependent, or the NIH ODS source needed was unreachable. |
| Immunoglobulins, C3/C4, ceruloplasmin, CRP, RF, ASO, autoantibodies | Method/reagent specific; CRP page mixes mg/dL and mg/L. |
| Cyclosporine, tacrolimus, sirolimus, everolimus | Target depends on organ, time after transplant and assay; the page says "varies with use". |
| Flecainide | Page unit is mcg/mL, catalog unit ng/mL; a converted number is not shipped. |
| Serum protein electrophoresis fractions | Method (agarose vs capillary) not stated. |
| Glucose (random, GTT, OGTT), HbA1c, eAG | Diagnostic categories/decision limits, not reference intervals (ADA 5.7/6.5 and fasting 126 are quoted on MedlinePlus pages but the catalog has no decision-limit structure). |
| Blood lead | MedlinePlus adult "under 10 ug/dL" is superseded by the catalog's current 3.5/5 ug/dL values; not touched. |
| Venous blood gas pH/pCO2/HCO3/BE, anion gap, VLDL, ratios, formulas | No venous-gas or anion-gap interval was reachable on an allowed page; derived items are not shipped. |
| Newborn bilirubin, paediatric and pregnancy-trimester bands, critical limits | No reachable source gives numbers. |

### Sources (fetch date 2026-12-20)

MedlinePlus Medical Encyclopedia (US National Library of Medicine) articles 003430, 003487, 003488, 003489, 003506; read and rejected as decisive
sources: 003458, 003464, 003465, 003468, 003470-003473, 003476, 003480, 003482, 003483, 003540, 003503, 003568, 003569, 003570, 003574, 003640,
003662, 003683-003699 (see reasons above).

### Blocked hosts in this pass

Not resolvable from the session: ods.od.nih.gov (NIH ODS fact sheets), www.ncbi.nlm.nih.gov via WebFetch (Bookshelf pages through curl return a
reCAPTCHA interstitial), www.nhs.uk via WebFetch. curl got 403 from europepmc.org and diabetesjournals.org. cdc.gov pages tried returned "Page Not
Found". No attempt was made to bypass any of these. Allow them and re-run to extend the set (B12, folate, zinc, copper, vitamins A/E, venous gas).
