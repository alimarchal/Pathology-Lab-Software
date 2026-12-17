# Catalog domain review (lab-domain-reviewer)

Scope: `database/seeders/Catalog/*.php`, `TestCatalogSeeder.php` and `docs/catalog-review-checklist.md`. Read-only review; no seeder edited.
Everything here is a pathologist-sign-off recommendation, not a validated reference. Where a range is assay-specific, the "corrected" value is a typical
published figure (Roche/Abbott inserts, CLSI, WHO, ADA, IADPSG, ATA); the lab must confirm it against its own analyser insert.
Range notation below follows the seeder DSL: `SEX AGE LOW HIGH CRIT_LOW CRIT_HIGH`.

Overall: structure and breadth are good (about 450 tests, correct container colours for nearly all, WHO 6th-edition semen and IADPSG GDM values correct,
BUN, HOMA-IR, SAAG and UPCR formulas correct). There is **one formula that is wrong by 10x (CRCL)** and several ranges that will mis-flag whole
patient groups (neonates, pregnant women, transplant patients). Those are listed first.

---

## A. BLOCKERS (fix before any patient result is released)

| # | Code / param | Problem | Why unsafe | Correct |
|---|---|---|---|---|
| A1 | `U24CREAT` / `CRCL` | Formula `([U24-CRE]/[SCR])/1.44` with `U24-CRE` in **mg/24h** and `SCR` in mg/dL is 10x too high (1500 mg/24h, SCR 1.0 gives 1042 mL/min, real value about 104). `CrCl = U(mg/24h) / (S(mg/dL) x 14.4)`. The 1.44 form is only valid when urine creatinine is mg/dL and volume is in litres. | Renal dosing, CKD staging, transplant donor work-up. | `[U24-CRE]/[SCR]/14.4` (or take urine conc. mg/dL and volume mL: `[UCONC]*[VOL]/([SCR]*1440)`). Add an optional BSA-normalisation (x1.73/BSA). |
| A2 | `CYCLO` (Cyclosporine / Tacrolimus Trough), range `A 0d- 100 400` | Two drugs with one range. Tacrolimus target is about 5-15 ng/mL (8-12 early renal, 5-8 late); a tacrolimus of 8 would print "LOW" against 100-400 and prompt a dose increase = toxicity. | Transplant graft loss / nephrotoxicity. | Split into `TACRO` (SER n/a; EDTA WB; `A 18y- 5 15 - 25`, text "target depends on organ/time post-transplant") and `CYCLO` (EDTA WB, C0 trough `A 18y- 100 400`, text "target depends on indication"). Add sirolimus/everolimus later. |
| A3 | `AFPPREG` (Maternal serum AFP) `F 18y- 0 8.5`, unit IU/mL | 8.5 is the non-pregnant adult limit. Normal 15-20 week maternal AFP is about 20-120 IU/mL, so every normal pregnant woman is flagged HIGH (looks like an NTD alarm). Also `TRIPLE` `AFP-M` is IU/mL while tumour-marker `AFP` is ng/mL (1 IU = 1.21 ng). | False NTD alarm, unnecessary amniocentesis. | Remove the numeric range, report as MoM with gestation-specific medians (`AFPPREG` and `AFP-M` text "interpret as MoM; normal 0.5-2.5 MoM"). Fix unit labels to one convention. |
| A4 | `BHCG` `F 18y- 0 5.3` | A pregnant woman is always flagged HIGH; gestational ranges exist only in the prep text. Also no range for < 18 y (adolescent pregnancy). | Misread as pathological; ectopic/GTD follow-up needs dating. | Keep non-pregnant cut-off as the diagnostic threshold but add text "Pregnancy: see gestational table" and seed weeks-from-LMP text ranges (3 wk 5-72, 4 wk 10-708, 5 wk 217-8245, 6 wk 152-32177, 7 wk 4059-153767, 8-12 wk 31366-149094 mIU/mL, per Quest/Roche). Extend female range to `F 12y-`. |
| A5 | `LFT` / `BIL` / `TBIL` neonatal band `A 0d-28d - - - -|text` | Neonatal total bilirubin has no numeric limit and no critical value, so it is never flagged. Neonatal jaundice is among the most frequent urgent requests; direct bilirubin (`DBIL`) has no neonatal band (`A 28d-` only) and `IBIL` neither. | Missed kernicterus / biliary atresia. | `TBIL` `A 0d-28d 0.2 12.0 - 15.0` (critical call > 15 mg/dL, or per hour-specific Bhutani nomogram - add a dedicated `NBIL` test with age-in-hours input); `DBIL` `A 0d-28d 0 1.0` (> 1.0 or > 20% of total = cholestasis, urgent); `IBIL` `A 0d-28d 0 11`. |
| A6 | `RBS` / `FBS` / `PPBS` neonatal | `A 0d-` 70-100 / 70-140 applied to neonates; a healthy neonate at 50-60 mg/dL prints LOW, a hypoglycaemic neonate at 38 only triggers critical at 40. NICU glucose is a top urgent test. | Over-treatment / missed hypoglycaemia in the opposite direction. | Add `A 0d-28d 45 100 40 250` (hospital thresholds; 40 mg/dL action level) and keep adult/child ranges from `A 28d-`. Add `A 28d-18y 60 100` only if the lab prefers paediatric ranges. |
| A7 | `TROPI` / `TROPT`, `crit_high 100` | Troponin has no universal "critical 100 ng/L". Any value above the 99th percentile (first sample) is a call-now result; 100 ng/L as the only critical threshold delays calls for 34-99. `TROPT` limits `M 22 / F 14` do not match Roche hs-cTnT Gen 5 (99th percentile 14 ng/L overall; sex-specific about F 9, M 16-17). | Delayed NSTEMI recognition, or false positives if wrong assay. | Set critical high = 99th percentile (policy: "call if > URL"), `TROPT` per insert: e.g. `F 18y- 0 9`, `M 18y- 0 17` (confirm with insert). Keep `TROPI` Abbott `M 34.2 / F 15.6` (correct for Architect). Add note: rapid card `TROPQ` cannot exclude MI on one early sample. |
| A8 | `TORCH` / `RUBELLA` / `RUBG`, normal text "Negative (< 10 IU/mL non-immune)" and option flags | For rubella, VZV, measles, mumps IgG the **negative** result is the concerning one (non-immune pregnant woman) but it is printed as normal and not flagged; positive is unflagged too. Also `TOXG` `!Positive` in `TORCH` panel but `Positive` (unflagged) in `TOXO` standalone - the same parameter code flags differently by test. | Non-immune pregnant women not alerted. | IgG options: `['!Negative (non-immune)', 'Positive (immune)', '!Equivocal']` for `RUBG`, `VZVG`, `MEASG`, `MUMPG`; for `TOXG`/`CMVG` use `['Negative', 'Positive (past exposure)', '!Equivocal']` with comment "IgM + IgG positive needs avidity". Make flags identical in `TORCH`, `TOXO`, `RUBELLA`, `CMVAB`. |
| A9 | `HBVPROF` `P-ANTIHBS` options `['Non-reactive', '!Reactive']` | Reactive anti-HBs (= immune, desired after vaccination) is flagged abnormal; standalone `ANTIHBS` numeric range is correct (>= 10 mIU/mL). | Vaccinated/recovered patients flagged abnormal; confusion with active infection. | `['!Non-reactive (not immune)', 'Reactive (immune)']` or switch to numeric `A 0d- 10 -`. |

## B. HIGH (will mis-flag a common group; fix soon)

| # | Code / param | Problem | Corrected value |
|---|---|---|---|
| B1 | `CBC-BASIC` `HB`, single `HB`, `PCV`, `TLC` | Paediatric/neonatal bands flattened (`A 0d-18y 11.0 15.0 7 20`, PCV `33 45`, TLC `4.0 11.0`); a normal neonate (Hb 14-24, Hct 42-66, WBC 9-30) flags HIGH, Hb 21 triggers a false critical (> 20), and these differ from the `CBC` bands for the same analyte. | Re-use the `CBC` age/sex band set for `HB`, `PCV`, `TLC` in all four places (define once in a shared array). |
| B2 | `DLC`, `NEUA/LYMA/MONA/EOSA/BASA` | `DLC` has `18y-` bands only; absolute counts only `18y-`. Children get no flags; ANC critical (`0.5`) is age-restricted. | `NEUA` `A 0d- 0.0 -` critical `0.5` for **all** ages plus age bands (neonate 6.0-26, 1-6 y 1.5-8.5, 6-18 y 1.8-8.0); copy `CBC` age-banded differential to `DLC`. |
| B3 | `PT`/`INR`/`APTT` `A 0d-` | Adult limits applied to neonates (neonatal PT 12-21 s, APTT 30-55 s) -> normal neonates flagged HIGH; DDIMER lacks age-adjusted cutoff. | Add `A 0d-28d` bands (PT `12.0 21.0`, APTT `30 55`, INR `0.8 1.7` locally verified); text note for D-dimer "age x 10 ng/mL if > 50 y". |
| B4 | `PROG` `F 18y- 0 1.5` | Test intended for day-21 ovulation confirmation (prep says so) but the only range is follicular, so a correct mid-luteal 12 ng/mL prints HIGH. | Add test `PROG21` (luteal, `F 18y- 3 - ` with text "> 10 ng/mL = ovulatory; 3-10 equivocal; < 3 anovulatory") or change `PROG` range to text-only with phase table (follicular 0.2-1.5, luteal 1.7-27, post-menopausal < 0.7, first trimester 11-44 ng/mL). |
| B5 | `FSH`, `LH`, `E2`, `PRL` female | Follicular only. Post-menopausal women (FSH 25-135, LH 8-58, E2 < 5-138) are all flagged HIGH; there is no mid-cycle peak (LH 14-96, E2 100-400) either. | Add `F 50y-` (menopausal proxy; better: `condition = 'post_menopausal'`) `FSH 25.8 134.8`, `LH 7.7 58.5`, `E2 0 138`. Needs a cycle-phase/condition column (checklist item 3 already notes this). |
| B6 | `TSH`, `FT4`, `TFT*` | No trimester ranges (checklist item 3). ANC thyroid screening is very common in Pakistan. | ATA/typical: T1 `0.1 2.5`, T2 `0.2 3.0`, T3 `0.3 3.0` mIU/L (use 4.0 upper limit if local pregnant-population range not available); FT4 trimester per assay. |
| B7 | `TESTO` `A 0d-18y 0 600` | One band 0-18 y; prepubertal 400 ng/dL (precocious puberty) not flagged. | `A 1y-10y 0 20`, then `M 10y-18y` Tanner-based (e.g. `M 14y-18y 100 1000`), `F 10y-18y 5 60`. |
| B8 | `K` `A 28d- 3.5 5.1` | Infant/child potassium upper limit is higher (neonate 3.7-5.9 already seeded; infants up to about 5.8-6.0, children 3.4-4.7). 3.5-5.1 flags many healthy infants. | `A 28d-1y 3.7 5.9 2.5 7.5`, `A 1y-18y 3.4 4.7 2.5 6.5`, adult unchanged. Pathologist to confirm against analyser. |
| B9 | `EGFR` `A 18y- 90 - 15 -` | Manual numeric entry rather than formula; critical-low 15 mislabels CKD G5 as an urgent critical value (alert fatigue); no paediatric (bedside Schwartz) path. | `F('EGFR', ..., CKD-EPI 2021 race-free formula)` (needs age/sex inputs in the engine), remove the critical limit or keep it as "CKD G5" comment. Add `EGFRP` (Schwartz 0.413 x height / creat). |
| B10 | `CREAT` `crit_high 10` | 10 mg/dL is above typical call thresholds (about 4-5 mg/dL new; lab policy). | Suggest `crit_high 5.0` for adults (pathologist/nephrology to confirm; dialysis units may prefer 7-10). |
| B11 | `GCT`, `OGTT-GDM`, `AMH`, `BHCG`, `CA125`, `PCOS*`, `FERT*` female ranges `F 18y-` | Teen patients (12-17 y) get **no** range and no flag; adolescent pregnancy/PCOS is common. | Start at `F 12y-` (or `F 0d-`), or add a fall-back `A 0d-18y` text range. Systemic: add a seeder check "every parameter has a range covering age 0 to 120 for each sex it applies to". |
| B12 | `TIGA` (celiac total IgA) `A 18y-` only; `IGPROF` `18y-` only | Children get no IgA flag; IgA deficiency (the main false-negative cause in coeliac) is missed exactly in the paediatric group where coeliac is most often tested. | Add paediatric bands (e.g. 1-5 y 20-190, 5-10 y 30-250, 10-18 y 50-340 mg/dL; confirm per assay). Same for IgG/IgM. |
| B13 | `CS-BLOOD`, `CS-CSF`, `MP`/`MPICT` (P. falciparum), positive Gram on CSF, `GXP` positive, `HIV` reactive | Options only have `is_abnormal`; there is no "critical / call immediately" marker. Positive blood culture, positive CSF Gram/culture, falciparum malaria and Hb < 7 are mandatory phone calls. | Add `is_critical` to `parameter_options` and flag these: blood/CSF culture growth, CSF Gram organisms, `P. falciparum`, mixed, `CRAG` positive, `INDIA` positive. (Schema change, not a seeder data fix.) |
| B14 | `U24CA` unit mix | Calcium and uric acid mg/24h, phosphate and urea g/24h, magnesium mg/24h in one report. | Use mg/24h throughout (phosphate `400-1300`, urea `12000-20000`) or make the report print SI (mmol/24h) consistently. |
| B15 | `LITH` crit high `2.0`; `DIGOX` `0.8-2.0` | Lithium critical for most labs is > 1.5 mmol/L; digoxin therapeutic range for HF is 0.5-0.9 (0.8-2.0 is the older range). | `LITH` `A 18y- 0.6 1.2 - 1.5`; `DIGOX` add text "HF target 0.5-0.9 ng/mL" and keep critical 2.5 (toxicity). |

## C. MEDIUM / data quality

* **Alias collisions (search will order the wrong test)**: `UCE` -> `RFT` and `URE`; `Urine DR` -> `CS-URINE` (urine **culture**) and `URE`; `TG` -> `TG` and `THYROGLOB`; `CRP` -> `CRP` (card) and `CRPQ`; `Hb`/`Hemoglobin` -> `CBC-BASIC` and `HB`; `Anti TPO` -> `THYAB` and `ATPO`. Remove `Urine DR` from `CS-URINE`, `UCE` from `RFT`, `TG` from `THYROGLOB`, and make a single default for `CRP`, `Hb`.
* **Mis-labelled aliases**: `TPHA` carries `FTA-ABS` and `TPPA` (different tests); `UREA` carries `BUN` (BUN is urea/2.14 - add a distinct `BUN` test or note); `BSFR` name says "Fasting & Random / 2-hr PP" but contains FBS + PPBS.
* **Sample/container mismatches**: `UREABT` (Urea breath test) sample `SPT` (sputum) - needs a breath-sample type (outsourced); `MANTOUX` sample `WB` - a skin test, no specimen; `CS-TIP` sample `SWB` - catheter tip is a segment in sterile container; `MERCURY` alias says blood/urine but sample `WB`; `ARSENIC` urine only; `LEISH` sample `BM` + `EDTA` (smear is on slides); `QUANTI` needs the dedicated QFT tubes (4-tube or single Li-heparin) not generic `HEP`.
* **`ADA` single range `0-30 U/L`**: pleural/ascitic cut-off is > 40 U/L (TB), CSF > 10 U/L. Split into `ADA-PL` (high 40) and `ADA-CSF` (high 10) or print "see fluid-specific cut-off".
* **`HBEP`**: only HbA/A2/F numeric; add numeric `HBS`, `HBD`, `HBE`, `HBC` parameters (HbS/E/C quantification is the main output in Pakistan); `HBA2` 2.0-3.5 is falsely low in iron deficiency -> add comment "HbA2 unreliable in iron deficiency; repeat after correction" (also relevant to `PKG-PREMAR`, `PKG-ANAEMIA`).
* **`HBA1C`**: unreliable in haemoglobinopathies / iron deficiency / recent transfusion (very common here); add prep/comment and optional mmol/mol (IFCC) and eAG formula `28.7*A1C-46.7`.
* **`VLDL` formula `[TG]/5`**: invalid for TG > 400 mg/dL; formula engine should return blank. `LIPID` uses adult limits for children (`TC 0-200`, paediatric desirable < 170).
* **`WIDAL`**: normal text `< 1:80` but option `1:80` is unflagged and only `1:160` upward flagged; make `1:80` abnormal or change text to `<= 1:40`. Missing `1:1280` (common titre in endemic areas).
* **`TBAB` (TB IgG/IgM)**: WHO recommends against serological TB diagnosis; keep only with a printed report disclaimer or drop. `HPAB` serology should state it is not test-of-cure.
* **`CALPRO`** returned as options; should be a numeric (ug/g) with `0-50` and critical none; options hide trend monitoring.
* **`GXP` `GXP-RIF` option `Indeterminate`** is not flagged abnormal. Flag it.
* **`SPEP`**: fractions printed without total-protein tie-in; add formula check (sum = total protein) and mark `out` per lab (capillary electrophoresis is often in-house).
* **`CKMB` `0-25 U/L`** is activity; many analysers report mass (0-5 ng/mL). State the unit in the name; do not mix.
* **`ABG`**: `BE` critical +/- 10 is arbitrary; `PCO2`/`PO2` have no age bands (neonatal pO2); fine for adults. `ABG` includes Na/K but `K` crit `6.5` vs neonatal `7.5` handled only in `K` test.
* **`FVIII`/`FIX`/`VWF` `50-150`**: add severity text (severe < 1%, moderate 1-5%, mild 5-40%) and critical `< 1%`.
* **`PKG-*` composition**: `PKG-LIVER` double-counts `GGT` (inside `LFT`); `PKG-CARD` and `PKG-EXEC` list `RFT` **and** `ELEC` (Na/K/Cl duplicated); `PKG-BONE` lists `CAPHOS` and `ALP` (ALP already in `CAPHOS`) and `B12` (not a bone test); `PKG-WOMEN` includes `CA153` (not a screening test; false positives, over-investigation) - drop; `PKG-ANTE` has no urine culture (`CS-URINE`, asymptomatic bacteriuria screen) and uses `RUBELLA` IgM/IgG (use `RUBGQ` for immunity); `PKG-PREMAR` has `HBEP` without ferritin/iron to avoid HbA2 mis-call; `PKG-FEVER` has `MPICT` only (add `MP` thick/thin film) and Widal + Typhidot (low specificity) with no blood culture.
* **`TESTO` (female) `8-60`**: acceptable; **DHEAS** single adult band (35-430) over-flags older women (DHEAS falls with age) - add age bands (e.g. F 40-50 y 30-240, > 60 y 12-130).
* **`IGF1`**: no paediatric bands though GH-axis testing is primarily paediatric.
* **`CAI`/`CA`**: add corrected-calcium formula `[CA]+0.8*(4.0-[ALB])` in `CAPHOS`.
* **Lead** `LEAD`: add critical high (children 45 ug/dL, adults 80 ug/dL for call; chelation thresholds are clinical).

## D. Verified OK (no change needed unless the lab's insert differs)

CBC adult/paed Hb/RBC/MCV/MCH age-sex bands and contiguity; platelets/WBC criticals (20, 1000, 2.0/30); ESR; INR/PT/APTT/fibrinogen criticals; electrolytes and criticals (Na 120/160, K 2.5/6.5, Ca 6.5/13, Mg 1.0/4.7); creatinine, urea, uric acid; LFT enzymes (Roche-style ALT M 41/F 33, AST M 40/F 32); lipid cut-offs (TG critical 1000, HDL sex-specific); FBS/RBS/OGTT and IADPSG GDM values (92/180/153); ABG/VBG; lactate (0.5-2.2, crit 4.0); ammonia; HbA2/HbF; semen WHO 6th; PSA age-specific; HE4 (70/140 pmol/L); `ANTIHBS` >= 10 mIU/mL; ASO age bands; AFB smear grading (IUATLD); CSF protein/glucose/cells; urine pH, SG; all haematology/coagulation/ABG containers (EDTA, citrate 3.2% for PT/APTT/DDIMER/factor assays, 3.8% for ESR, fluoride for glucose/lactate/ethanol, heparin for OFT/cytogenetics/COHb); formulas BUN, IBIL, GLOB, AGR, UIBC, TSAT, VLDL, NHDL, HOMA, SAAG, PSAR, UPCR.

## E. Top 25 commonly ordered tests missing from the catalog

Verified by searching the seeder for the name/alias; none of these exist as a test code.

1. Bilirubin Direct (stand-alone `DBIL`) and Indirect - very commonly ordered singly
2. Neonatal jaundice profile (hour-specific T/D bilirubin + Hb + retic + DCT + blood group of baby/mother)
3. Tacrolimus (FK506) trough (split from `CYCLO`)
4. Lupus Anticoagulant (dRVVT / LA screen-confirm)
5. Protein C, Protein S, Antithrombin III (thrombophilia panel)
6. Factor VII, XI, XII, XIII and fibrin monomer / Anti-Xa (heparin) assays
7. Platelet function / ristocetin cofactor (VWF activity) 
8. Haptoglobin (haemolysis work-up) and plasma free Hb
9. Serum Free Light Chains (kappa/lambda) and Serum/Urine Immunofixation (myeloma work-up beyond `SPEP`, `BJP`)
10. Erythropoietin (EPO) - polycythaemia work-up
11. GAD65 / IA-2 antibodies (type 1 diabetes, widely requested at Chughtai/IDC)
12. Alpha-1 Antitrypsin
13. Serum Bile Acids (obstetric cholestasis; common antenatal request)
14. Vancomycin, Gentamicin, Amikacin and Phenobarbitone levels (TDM)
15. Leishmania (kala-azar) rK39 serology, Hydatid (Echinococcus) IgG, Entamoeba histolytica IgG - regionally relevant serology
16. Mycoplasma pneumoniae IgM, Bordetella pertussis IgM/IgG; Tetanus/Diphtheria/Hepatitis B vaccine titres
17. Interleukin-6, Gastrin, Aldolase, Prealbumin
18. Pro-GRP / specific onco-markers (S-100, PIVKA-II) for liver/lung (secondary)
19. Anti-GBM, Anti-Jo-1/myositis panel, Anti-Saccharomyces (ASCA)
20. Urine amylase, urine creatinine (single, if not part of `PCR-SPOT`), urine uric acid/urea spot
21. Haemoglobin variants as numeric HbS/HbE/HbC/HbD/HbH
22. Selenium, Vitamin B6/K, Carnitine, Amino-acid / newborn metabolic screen (acknowledged missing in checklist item 15)
23. Lipid ratios beyond `LIPID` (Apo B/A1 ratio, small-dense LDL) - secondary
24. Cholera/Vibrio and Salmonella-specific stool cultures (currently only generic `CS-STOOL`)
25. Rh genotype / weak-D and antibody identification (red-cell antibody ID panel) beyond `ICT`

Highest-yield first for a Chughtai/IDC-style Pakistani lab: items 1, 2, 3, 4, 5, 9, 11, 13, 14, 15.

## F. Items needing pathologist sign-off before go-live

All ranges are stored `condition = 'needs_review'` (good). Prioritise sign-off of: A1-A9, B1-B15, every critical-value limit, all hormone ranges (assay-specific), troponin cut-offs, TSH/FT4 trimester ranges, G6PD range (`U/g Hb` is kit-specific), vitamin D bands (deficiency < 20, insufficiency 20-30), and every option flagged `!`. Also confirm which tests are really in-house (`out = false`: `HBEP`, `BCRABL`, `HCVQ`, `HBVQ`, `CPEP`, `AMH`, `HLAB27`, `HCY`) versus outsourced (`out = true`: `SPEP`, `ANA`-based tests, `QUANTI`, `CALPRO`).
