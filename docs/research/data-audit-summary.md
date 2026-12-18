# Seeded clinical data audit - summary

Scope: fresh `migrate:fresh --seed` on a private PG16 UTF8 DB. Seed data only. The result-status workflow (entered -> verified -> approved), amendment rules and report rendering code were NOT inspected.
Confidence figures are my own judgement from memory of Tietz, Henry's, CLSI/IFCC/WHO documents and reference-lab menus. I had little web access and did not look anything up. No LOINC codes are cited except the 22 CBC codes in the machine library, which I believe are correct (>90%). Nothing here is a verified citation.
Every number in the seed is stored `needs_review`, `verified_from_primary_source=false` (provenance: unverified 713, manufacturer_insert_required 595, who 14). A qualified pathologist must sign off all numbers before clinical use. The CSV column `pathologist_signoff_required` marks 989 rows.

Full per-item detail: `docs/research/data-audit.csv` (4465 rows). Tiering: confidence >=90 keep; 75-89 needs_assay_specific_text; <75 drop_number.

## Seeded volumes
Tests 1187 (773 lab, 346 imaging, 68 narrative); parameters 1762 (about 1513 non-heading); reference ranges 1322; packages 70 (70 items priced 0.00); aliases 2511; narrative templates 57 (516 sections); analyzer profiles 12 (154 maps); unit conversions 89; machine models 447 (see finding M1).

## Rows and actions
| type | rows | keep | drop_number | needs_assay_specific_text | other |
|---|---|---|---|---|---|
| test | 841 | 821 | 0 | 4 | 16 (deactivate 6, merge_alias 3, rename 4, remove 3) |
| parameter | 1602 | 1585 | 0 | 13 | rename 4 |
| range | 1322 | 618 | 274 | 430 | 0 |
| critical | 227 | 50 | 177 | 0 | 0 |
| package | 70 | 67 | 0 | 0 | rename 2, merge_alias 1 |
| template | 57 | 56 | 0 | 0 | rename 1 |
| imaging | 346 | 334 | 0 | 4 | rename 3, merge_alias 2, deactivate 1, remove 2 |

Totals: keep 3531, needs_assay_specific_text 451, drop_number 451, rename 14, deactivate 7, merge_alias 6, remove 5. Rows below 90% confidence: 1085. exists_internationally: yes 4366, likely 93, uncertain 6, no 0 (the "no" items are classed remove/deactivate with low confidence instead).

Non-keep rows by department: Clinical Chemistry 392, Hematology 196, Endocrinology 151, Immunology and Serology 61, Tumor Markers 40, Urine/Stool/Fluids 37, Toxicology 22, Radiology 13, Molecular 8, Packages 3, Microbiology 2, narrative/uncategorised 9.

## Top 30 riskiest items (lowest confidence, one per code)
1. DOP-SINGSH "Doppler Single Shoulder" - no recognised indication; remove (30)
2. HBA1C critical 14 % - none is standard; drop_number (35)
3. OGTT OG1 1-h <180 - this is the IADPSG GDM limit, no non-pregnant standard; drop_number (35)
4. TSH critical 0.01/50 (also in TFT, FERTW, PCOS) - not standard; drop_number (35)
5. FT4 critical 0.3/6.0 (also TFT-FREE) - drop_number (35)
6. CMVQ-V 137 IU/mL - Roche LLOQ shown as a reference range; assay specific (35)
7. USG-ANTEFE "Antenatal Fetal Feet" - locally invented; remove (35)
8. Factor VIII/IX/VII/XI/XII, VWF, VWF-RCo critical 1 % - severity threshold, not a critical; drop_number (38)
9. PCT (procalcitonin) critical >10 ng/mL - drop_number (38)
10. AFP neonatal 0-120000 and infant 0-400 ng/mL bands - drop_number (38)
11. LIFEGEN lifestyle genetics - no clinical validity; remove (40)
12. PT critical >30 s - reagent specific (40)
13. ALT/AST critical 1000 U/L (LFT, LFT-BASIC, ALT, AST, CARDIAC) - drop_number (40)
14. FPSA/FPSAX free PSA 0-0.9 ng/mL - no reference interval, only %fPSA is interpretable (40)
15. FOODIGG food IgG panel - not validated (AAAAI/EAACI position); remove (45)
16. CHE critical <3000 U/L - assay specific (45)
17. DRVVT screen/confirm 31-44 s - reagent specific (48)
18. ALB critical <1.5 g/dL (also CAPHOS) - uncommon (50)
19. FTESTO female 0.3-1.9 - looks like a 10x unit error (Mayo-style value is ng/dL; pg/mL equivalent differs); drop_number
20. 17OHP - neonatal band only, no 28d-18y band; drop_number
21. IGF1 - age bands incomplete; drop_number
22. BHCG-PREG weekly text (for example "8-12 wk 31366-149094") - not reproducible; drop_number
23. CTX, P1NP, vitamin K, PFA-100 closure times - assay specific; drop_number
24. Viral-load "reference" ranges HBVQ-V 0-20, HCVQ-V 0-15, HIVQ-V 0-20 - LLOQs, not ranges; needs_assay_specific_text/drop_number
25. VZV/measles/mumps IgG ">=10 IU/mL" text - not an equal cut-off across assays
26. APTT 25-38 s, LDH 140-280 - reagent/method specific
27. CD4 critical 200 - a treatment threshold, not a lab critical
28. TROPI ranges are Abbott ARCHITECT hs-TnI 99th percentiles while the stored method is "CLIA/ELFA" (VIDAS); mismatch. TROPT male 17 ng/L also needs assay text
29. TSH pregnancy bands (older ATA 2011) and neonatal TSH 1-39 (valid only days 0-4)
30. G6PD (Trinity kit units), ALT/AST/ALP/GGT/CK/LDH/amylase/lipase (no method recorded, so IFCC 37C versus 30C cannot be told)

## Locally invented, duplicated or mislabelled
- Not recognised or doubtful: USG-ANTEFE, DOP-SINGSH, LIFEGEN, FOODIGG, PROC3, SOD, LECELL, HAMS, UD-PPX, UD-MQL; TBAB (WHO advises against TB serology).
- Duplicates: TUBP = FL-HSG; CT-ALLJOIN = CT-BONEJOI; MYCODOTG/MYCODOTM; ADA vs ADA-PL/ADA-CSF; PKG-CHEM7 = PKG-BMP; IHC panel overlaps.
- Mislabelled: USG-FIBR (FibroScan is elastography, not ultrasound); HCVRESIST named "HBV / HCV"; UD-METH "(Ice)"; RC-ETTTEST code prefix; PKG-HEPB misnamed.
- Code collisions: CBC parameter PCT (plateletcrit) vs test PCT (procalcitonin); PT result parameter coded "PTT".
- Clinical packaging: PKG-CARD mixes enzymes into a risk package; PKG-MEN adds PSA for all men; PKG-COUPLE has sex-restricted tests.
- Sex flag gaps: USG-OBST3D, USG-FETAWE, MRI-FETA and MRI-PROS are sex=any.
- Missing data: MANTOUX has no sample or container; BTCT has no container; fasting flag set but empty preparation text for CTX, CPEP, GH, LDL, FE, BSFR, INSR; TUBEX outsourced with a 6 h TAT; sample_volume_ml is NULL for every test; 315 tests have a method.

## Units and decimals
- Range precision vs parameter decimals: 0 mismatches.
- Same parameter in different tests: consistent except PCT (two different analytes), and FSH, LH, PRL, E2, TESTO, DHEAS, AFP, where neonatal/pediatric bands exist only in the standalone test, not the panels.

## Sex and age band gaps/overlaps (389 numeric parameter codes)
- Overlaps: none possible (DB EXCLUDE constraint `reference_ranges_no_overlap`).
- 526 sex-by-parameter coverage gaps. 518 are "nothing from birth" (adult-only A18y- ranges; 350 parameter-sexes start at 18 y). So paediatric patients get no range for hundreds of analytes. HbEP, IgG/IgA/IgM and CSF values have nothing below 1 y.
- True middle gaps: 17OHP male and female, 28 d to 18 y.
- 66 open-ended gaps (58 start after birth): EGFRP-GFR above 18 y, PCOS FSH/LH above 50 y, AMH female above 45 y.
- Sex-asymmetric bands are by design for sex-specific tests.

## Unit conversions
All 89 re-derived: 0 errors. HbA1c NGSP/IFCC (offset -23.4974 form) and eAG correct. Observations: insulin uses 6.945 (older factor; modern WHO IS is about 6.0); no conversions exist for FT4, FT3, E2, PROG, PRL. Formulas verified OK: FIB-4, APRI, FENa, CrCl (UV/SCr/14.4), Light's criteria, SAAG 1.1, WHO 6th ed semen limits, Carpenter-Coustan/IADPSG limits.

## Machine library and analyzer profiles
- M1: `analyzer_machine_models` had 0 rows after `migrate:fresh --seed`, although AnalyzerProfileSeeder calls MachineSeeder; running MachineSeeder manually created 447 models. Re-verify after concurrent edits to `app/Services/Analyzer/Machines.php`.
- M2: 145 code_map entries point to parameter codes absent from the catalog: HBA1C-IFCC 18 (catalog: HBA1CI), MTB-PCR 18 (GXP-MTB), MTB-RIF 18 (GXP-RIF), HCV-RNA 18 (HCVQ-R), HBV-DNA 18 (HBVQ-R), SARS2 18 (COV-R), DENGUE-IGM 19 (DENM), BC-RESULT 9 and ORGANISM 9 (culture templates). Also 108 test-code misses (MTBPCR 36, HCVRNA 18, HBVQ/HBVDNA 18, SARS2 18, BCULT 9, CULT 9).
- M3: all 7194 multipliers are 1; an analyser sending SI units will not be converted.
- M4: 45 models have an empty code_map; some vendor fields are not single vendors ("Samsung / Sonoscape / Esaote / Siemens / Canon", "Rayto / Mindray / Awareness", "Washers (no result output)", "Generic").
- Vendor/model names look like real products on spot-check (my judgement).

## Narrative templates and imaging
- 57 templates all `needs_review`; measurement fields carry no seeded normal limits. 19 pre-fill a "normal" impression (riskiest: ECHO-TTE, DOP-CAR/VEN-LL/ART-LL, XR/USG normals). Pre-filled normals create a risk of unreviewed normal reports; recommend leaving empty or forcing explicit confirmation. DOP-CAR lacks stenosis grading fields. BI-RADS and Bethesda templates look sound.
- Imaging: 346 items; preparation texts (contrast, pregnancy, MRI safety, PET, DEXA) are good.

## Pakistan comparison (from memory, not checked live)
No large gaps against Chughtai/IDC menus. Possibly missing: methotrexate level, mycophenolic acid level, standalone anti-TG, Lp-PLA2.

## Items needing pathologist sign-off first
All 450-odd drop_number/needs_assay_specific_text range rows; all critical values (177 of 227 recommended for removal; the remaining 50 are standard Na/K/Cl/Ca/Mg/glucose/Hb/WBC/platelet/INR/pH style criticals still needing lab policy approval); paediatric bands; pregnancy-specific TSH/hCG; and every number whose method is not recorded.

## Resolution

Applied on branch `claude/wizardly-clarke-g0xbly` (2026-12-18). Owner rule: a number may be stored only if it genuinely exists internationally and we are at least 90 % confident of it; everything else loses the number (never replaced by another number). The reviewer's confidences are the reviewer's own judgement, not verified citations, so every remaining number is still `needs_review` and `verified_from_primary_source = false`.

How it is implemented (all in the seeders, so `migrate:fresh --seed` and `lab:seed-catalog --refresh` both get it):
- `database/seeders/Catalog/audit_resolution.php` lists the CSV ids of every range to strip (`range_drop` 274 + `range_assay` 431 = 705, which is the 704 CSV rows plus BHCG-PREG) and every critical to strip (`critical_drop` 177). `TestCatalogSeeder::applyAudit` removes the numbers and keeps the row's sex/age window with an honest text, stored as `source_type = manufacturer_insert_required`: paediatric windows "No validated paediatric reference range: refer to age-specific source", `drop_number` rows "Interpret per manufacturer/protocol", `needs_assay_specific_text` rows "Assay/method specific: use the manufacturer insert".
- `database/seeders/Catalog/expansion/retired.php` retires, merges and renames tests, packages and parameters. Nothing is deleted: a retired test is deactivated (orders, results, prices keep their rows), its names become aliases of the merge target, renamed codes are renamed in place (same id) and the old code stays as an alias.
- `ReferenceRangeSelector::paediatricGap` + `SheetLoader`: a patient under 18 y who matches no band of a numeric parameter that has ranges gets the explicit text above; the engine never fell back to the adult range (verified, `PaediatricRangeGapTest`), it just printed nothing.

### Counts (seeded catalog of one company, before = commit HEAD seeders, after = now)
| item | before | after |
|---|---|---|
| reference ranges (live rows) | 1322 | 1313 |
| ranges that carry a number | 850 | 152 |
| text-only ranges | 472 | 1161 |
| of which "no paediatric range" text | 0 | 545 |
| of which "Assay/method specific" text | 0 | 641 |
| of which "Interpret per manufacturer/protocol" text | 0 | 207 |
| ranges with a critical limit (rows) | 227 | 50 |
| critical limit values (low + high) | 344 | 93 |
| source_type manufacturer_insert_required / unverified / who | 595 / 713 / 14 | 1040 / 260 / 13 |
| numeric ranges that are `unverified` | 573 | 131 |
| tests (active, all kinds) | 1187 | 1170 (lab 761, imaging 341, narrative 68) |
| parameters (non-heading) | 1748 | 1731 |
| packages | 70 | 69 |
| aliases | 2511 | 2499 |
| unit conversions | 89 | 88 |
| narrative templates offering a normal impression | 19 | 15 |
| fasting tests without preparation text | 7 | 0 |
| non-imaging tests without a sample type | 1 | 0 |

Per CSV action: drop_number 274 ranges + 177 criticals applied; needs_assay_specific_text 430 ranges applied (+1 stricter, BHCG-PREG); keep rows unchanged; 17 tests retired (12 without a target: HAMS, LECELL, TBAB, SOD, PROC3, FOODIGG, LIFEGEN, UD-MQL, UD-PPX, ADA, DOP-SINGSH, MRI-SPECPR; 5 merged as aliases: MYCODOTG, MYCODOTM, USG-ANTEFE, TUBP, CT-ALLJOIN); 1 package merged (PKG-CHEM7 into PKG-BMP); renamed: TUBEX, UD-METH, HCVRESIST, USG-FIBR, CT-ANGIBRA, CNVSEQ, FPSA, HIVCONF, PKG-CHEM12 (names), RC-ETTTEST to CARD-ETT and PKG-HEPB to PKG-HEPSCR (codes, in place), parameter codes CBC.PCT to PLTCRIT and PT.PTT to PT-PAT (code collisions).

Other fixes: TROPI/TROPT assay-specific 99th-percentile text; BHCG-PREG weekly text removed; free testosterone (both sexes) method-specific text (the female 0.3-1.9 unit error is gone with the number); OGTT 1-hour value has no limit outside pregnancy (OGTT-GDM keeps the IADPSG 92/180/153); insulin factor 6.945 changed to 6.0 for all 9 insulin conversions; galectin-3 molar conversion removed (assumed molecular weight); MALB split into urine albumin + urine creatinine + calculated ACR; MANTOUX gets sample type "Not applicable (in-vivo test)" and the CDC/ATS risk-group cut-offs (5 / 10 / 15 mm) in its text; BTCT container; TUBEX TAT 6 h to 24 h; preparation text for CTX, CPEP, GH, LDL, FE, BSFR, INSR; MTHFR "not recommended for thrombophilia work-up" note; HIVCONF and WIDAL wording; sex restriction for MRI-FETA, USG-OBST3D, USG-FETAWE (female) and MRI-PROS (male); USG-OB2 AFI and DVP are separate fields; DOP-CAR gets a stenosis-grade pick list; ECHO-TTE, DOP-CAR, DOP-VEN-LL, DOP-ART-LL no longer offer a canned normal impression. For the other 15 templates the normal impression was already never prefilled: it is inserted only by the logged "Insert normal impression" action, after every section is confirmed (`NarrativeResultService::insertNormalImpression`, covered by `NarrativeReportTest`).

### Where the resolution is stricter than, or differs from, the CSV
- BHCG-PREG weekly text (CSV: keep, 95): numbers removed, as the task and summary item 22 require.
- TROPT male/female and FTESTO male: dropped like the CSV, with assay/method wording instead of the generic text.
- Water arsenic WATARS (10 ug/L, WHO guideline value) was rated below 90 % by the reviewer (no edition recorded): number removed. A pathologist can restore it with a citation.
- Galectin-3 conversion (CSV: needs_assay_specific_text): removed rather than reworded.
- ADA (merge_alias): retired without an alias; the CSV names ADA-PL and ADA-CSF as targets and an alias would pick a fluid for the clinician. HAMS (deactivate): no alias to FLOWPNH, it is a different assay.
- SEMEN.SM-PH "add unit": not applied, pH is dimensionless.
- 30 critical limits the CSV keeps (Hb 7 / 20 g/dL paediatric rows, neutrophil 0.5) sit on paediatric ranges whose interval was dropped; they stay (50 critical rows remain) and still need lab-policy sign-off.
- 11 numeric ranges (AFPPREG, ANTIHBS, CA125, CALPRO, DIPHAB, DST, INSR, ROMA, RUBGQ, TETAB, TM-FEM) are rated at least 90 % by the CSV but sit in assay-class departments, so they still carry the manufacturer-insert provenance.

### Not applied, and why
- Paediatric gaps: no paediatric number was invented. 545 paediatric range rows now say "No validated paediatric reference range" and every other child outside all bands gets the same text on the result sheet; a pathologist must supply sourced age-specific bands.
- Summary items without a CSV row: PKG-CARD / PKG-MEN (PSA for every man) / PKG-COUPLE composition, `sample_volume_ml` NULL for every test, IHC panel overlaps.
- Machine library findings M1-M4 and the analyzer code maps: another owner. Note for that owner: the generic profile rows and library code sets still name the CBC parameter `PCT` and the PT parameter `PTT` (`ProfileCatalog`, `Library/CodeSets`, `SampleMessageBuilder`). `ProfileService::resolveParameter` now maps `CBC|PCT` to `PLTCRIT` and `PT|PTT` to `PT-PAT`, so profile application is safe; the library maps need the same change.
- Existing companies: `lab:seed-catalog --refresh` applies all of the above only to parameters whose ranges are still `needs_review`; a signed-off parameter is left alone and counted in `ranges_skipped_signed_off`. The galectin-3 conversion is soft-deleted on refresh.
