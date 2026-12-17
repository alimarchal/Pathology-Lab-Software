# Catalog domain review 2 (pathologist / lab-manager view)

Scope: `database/seeders/Catalog/expansion/*.php`, `database/seeders/Narrative/*`, `docs/research/full-gap-resolution.csv`. Read-only review; nothing was edited.
Every numeric range, cut-off and TAT below still needs pathologist sign-off (the seeder stores them `needs_review`); items marked **[SIGN-OFF]** are numbers stated in the catalog that I consider dubious, assay-dependent or outdated.
Positives worth keeping: assay-specific analytes carry no invented number (`AR()`), BNP vs NT-proBNP, T-SPOT vs QuantiFERON, C2 vs C0 cyclosporine, brucella ELISA vs Rose Bengal, FTA-ABS vs TPHA, plasma vs urine BK, fluid chemistry without invented limits, and all SI/conventional factors in `unit_conversions.php` check out (glucose 0.0555, Ca 0.2495, creatinine 88.4, urea 0.1665, uric acid 59.48, bilirubin 17.104, cortisol 27.59, insulin 6.945, cholesterol 0.02586, TG 0.01129, biotin 4.094, RBC folate 2.266).
The calculations that check out: corrected Ca (Payne), BUN = urea/2.14, HOMA-IR /405 (mg/dL x uIU/mL), FENa, Light's criteria, urine anion gap, QAlb (mg/dL / g/dL = x10^-3), FAI = T/SHBG x100, 24 h ACR mg/g, ARR.

## BLOCKERS (9)

**B1. All imaging templates pre-fill a normal findings set AND a normal impression** - `Narrative/ultrasound.php` (USG-ABD, ABDPEL, HBS, KUB, PELVIS-F/M, TVS, THY, BRE, SCR, DOP-VEN-LL, DOP-ART-LL, DOP-CAR), `Narrative/xray_cardiac.php` (XR-CHEST, XR-SPINE, XR-LIMB, XR-ABD, XR-GEN, ECHO-TTE), `helpers.php` comment ("reporter edits only what differs").
Problem: a report can be signed without anyone looking: "No intraluminal thrombus" / "No sonographic evidence of DVT", "Normal vascularity" (testicular torsion), "No solid or cystic mass" (breast), "No pneumothorax... No acute cardiopulmonary abnormality", "No pericardial effusion", "Estimated pulmonary pressure not elevated" with no TR velocity entered. Impression is an accountability field and must never be a default.
Fix: no default for `impression` and for any finding that is a negative assertion; offer "Insert normal text" as an explicit per-section action that logs who inserted it; block approval while any default-derived section is unconfirmed (per-section "reviewed" flag) and while the impression is empty or equals the template default. Keep neutral boilerplate only (technique, comparison, limitations).

**B2. Obstetric templates pre-fill viability and fetal Doppler statements** - `Narrative/ultrasound.php` USG-OB1 ("A gestational sac is seen within the uterine cavity", "Yolk sac and embryo visualised", "Fetal cardiac activity is present", impression "Single live intrauterine pregnancy"), USG-OB2/OB3 ("Single fetus", "cardiac activity and movements present", "Three-vessel cord", "No retroplacental collection", "Amniotic fluid adequate" while AFI is a blank measurement), DOP-OB ("Forward end-diastolic flow present").
Problem: a missed ectopic, missed miscarriage, absent/reversed end-diastolic flow or IUFD can be reported as normal by accepting defaults. Templates are also singleton-only; the CSV defers twins/triplets/BPP to "the radiology step" but no such template exists.
Fix: leave sac location, cardiac activity, FHR, number of fetuses, AFI, UA flow pattern and PI as required empty fields (select lists: present / absent / not assessed), derive impression only after they are filled; add AEDF/REDF and "no cardiac activity" to a critical-finding call workflow; add multiple-pregnancy variant before the twin/triplet names are claimed as covered.

**B3. ECG template pre-fills rhythm "Sinus rhythm" (required) plus normal axis/ST-T and impression "Normal 12-lead electrocardiogram"** - `Narrative/xray_cardiac.php` ECG-12.
Problem: AF, STEMI, heart block, long QT would be signed as normal. A "required" field that is already filled gives false assurance.
Fix: no defaults for rhythm, axis, ST-T, impression; rate/PR/QRS/QTc mandatory numerics; QTc > 500 ms, ST-elevation, complete heart block, VT/VF to the critical-call list.

**B4. Pap smear template pre-fills "Satisfactory", "NILM", "No specific organisms", interpretation "Negative..."** - `Narrative/pathology.php` CY-PAP.
Problem: a screening cytology report is a diagnosis; the pre-filled negative is the classic false-negative failure mode (HSIL/AGC/infection/unsatisfactory slides released as NILM). The `desc` acknowledges it, which is not a control.
Fix: no defaults for adequacy, category, interpretation; Bethesda pick-lists with nothing selected; adequacy required; keep the "negative smear does not exclude..." recommendation only.

**B5. Peripheral blood film template pre-fills a normal film including "No haemoparasites seen", "No immature cells or blasts seen" and impression "Normal peripheral blood film"** - `Narrative/pathology.php` HM-PBF.
Problem: unreviewed malaria/leukaemia/schistocytes released as normal; Pakistan is malaria/dengue endemic. Contrast with HM-BMA, where the authors correctly refused normal wording.
Fix: remove all defaults and the default impression; require each of RBC, WBC, platelet, parasite fields; parasite field options (Not seen after N fields / Seen: species).

**B6. Urine culture template pre-selects "No growth after 48 hours of incubation" and AST "Not applicable (no growth)"** - `Narrative/pathology.php` MB-CS-URINE.
Problem: a negative final can be issued before incubation is complete or before the plate was read; culture is also reported on the specimen as a threshold (10^5 CFU/mL) that is wrong for catheter / suprapubic / cystoscopic samples.
Fix: no default; options by read time ("No growth at 24 h - final report pending", "No growth at 48 h - final"), enforce the colony-count method per collection type, require organism + AST together when growth is chosen. (MB-CS-BLOOD and MB-CS are correctly default-free; make MB-CS-URINE match.)

**B7. Stool O&P template pre-fills "No ova, cysts or parasites seen after concentration" as a REQUIRED field** - `Narrative/pathology.php` UR-STOOL-OP.
Problem: the negative is the default result; Giardia/Entamoeba/Ascaris missed without microscopy; conflicts with the sibling STCRYPTO test saying routine O&P does not detect coccidia.
Fix: no default; options "None seen / Seen: ..."; keep the repeat-specimen comment.

**B8. Containers contradict the preparation text for tissue that cannot be re-collected** - `expansion/histopathology.php` BX-REM (container `FOR` = formalin, prep says glutaraldehyde, never formalin), BX-RENAL and BX-SKINIF (single `FOR` container, prep needs saline / Michel for immunofluorescence and glutaraldehyde for EM).
Problem: a collector following the container list puts the only renal/skin core in formalin: EM and IF are lost and the biopsy cannot be repeated without risk to the patient.
Fix: add a glutaraldehyde fixative container (e.g. `GLU`, 2.5-3 %), a Michel/saline IF container, and make the order generate multiple labelled containers (LM formalin + IF + EM) per biopsy; BX-REM sample type/container = glutaraldehyde.

**B9. Cross-match + donor-screening packages bind donor infection results to the recipient's order** - `expansion/packages.php` PKG-XMSCR (rapid HBsAg/HCV/HIV/VDRL/MPICT) and PKG-XMNAT (CLIA + HBV/HCV/HIV NAT). CSV rows "Cross match with donor screening (Donor Name:)".
Problem: the package contains no donor identity; a donor's HIV/HBV/HCV-reactive result prints on the recipient's report (misidentification, confidentiality, wrong clinical action). PKG-XMSCR is also rapid-card only, which is below accepted blood-donor screening (laboratory immunoassay/NAT) and misses window-period infection; PKG-XMNAT mixes CLIA + HBVQL/HCVQL/HIVQL and `NATSCR` multiplex is a separate test, so the same virus can be billed twice.
Fix: model the donor as a separate person/sample ID (donor lines carry donor ID and bag number, never printed on the recipient's report); restrict rapid package to "emergency, pending lab screen" with a printed warning; document NAT vs multiplex NAT overlap.

## SHOULD-FIX (46)

### Aliases / assay confusion
- **S1.** `aliases.php` HBVQL 'HBV NAT', HCVQL 'HCV NAT' - same ambiguity that `retired.php` removes for "HBV PCR" (qualitative vs quantitative). NAT is routinely used for viral load too. Remove, or keep only where the source text states qualitative (the CSV note "NAT = qualitative" is an assumption). HIVQL 'HIV NAT' same.
- **S2.** `aliases.php` HEPSCR gets 'Screening Package of Hepatitis (B & C)' - HEPSCR is the rapid ICT card; the IDC/Chughtai package is lab-immunoassay in many centres. Rapid vs CLIA: map to HBSAGC + ANTIHCVC or remove alias.
- **S3.** `aliases.php` MALB gets 'Urine Albumin (Spot)' - MALB is albumin/creatinine ratio (mg/g creat); a spot albumin concentration (mg/L) is a different result. Create UALB spot concentration or drop alias.
- **S4.** `aliases.php` U24VMA gets 'Catecholamines Group of Tests (24 Hrs Urine)' - U24VMA reports only VMA and total metanephrines; adrenaline/noradrenaline/dopamine are not reported. Add the three parameters or remove the alias.
- **S5.** `aliases.php` THALMUT gets 'DNA Mutation for Beta Thalassaemia in CVS' and 'Thalassaemia Genetic Profile...': THALMUT is a blood (WB EDTA, 240 h) test; CVS is a prenatal chorionic villus sample needing maternal contamination exclusion, a different sample type (AMN) and urgency. Point CVS to PNDKFM / a dedicated prenatal thalassaemia test; 'Prenatal thalassemia' alias already on THALMUT has the same flaw.
- **S6.** `aliases.php` FIBMONO gets 'Fibrin (out source)' - the CSV itself says "best match; confirm". An unverified guess alias can resolve a fibrinogen / D-dimer / fibrin request to fibrin monomer. Remove.
- **S7.** `aliases.php` ICT gets 'Rh Antibody Titre', 'Anti-D titre' - ICT is qualitative with a free-text titre; anti-D titre in pregnancy drives management (critical titre commonly 16 or higher, lab-defined) and needs numeric titre, method and critical-call. Make a numeric anti-D titre parameter with critical value or a separate test; **[SIGN-OFF]** critical titre.
- **S8.** `aliases.php` METAN gets 'Plasma Free Metanephrine(s)' - existing METAN is "Plasma Metanephrines" with one range 0-90 pg/mL; that is not a valid range for metanephrine + normetanephrine combined (free plasma upper limits differ for each analyte, approximately 57 and 148 pg/mL by LC-MS/MS, assay-specific). Split into two parameters. **[SIGN-OFF]**
- **S9.** `aliases.php` BNP: `PROBNP` still carries the alias 'Heart failure marker' (existing file) - generic term resolves to NT-proBNP only although BNP now exists. Remove generic alias.
- **S10.** `aliases.php` 'U24CA' gets 'Metabolic Studies for Stone' - acceptable (stone profile), but confirm U24CA contains oxalate/citrate/uric acid/volume as its name claims.
- **S11.** `hematology.php` FACII alias 'Prothrombin activity' - many Pakistani labs report PT as "prothrombin activity %" ; this would route a PT/INR request to a send-out factor II assay. Remove alias (keep 'Factor 2', 'Factor II level').
- **S12.** `chemistry.php` BUNCR alias 'Urea creatinine ratio' - the test computes BUN (not urea) / creatinine; urea/creatinine ratio has a different numeric scale (about 2.14 x). Remove the alias or label the formula.
- **S13.** `hematology.php` PORPHB alias 'Erythrocyte protoporphyrin' under "Porphyrins - Blood/Plasma" - EPP/ZPP and plasma total porphyrin are different assays (iron deficiency/lead vs plasma fluorescence scan for VP/PCT); separate or drop alias.
- **S14.** `endocrinology.php` INSTIME aliases 'Insulin (1 Hrs / 2 Hrs / 3 Hrs after 75 g)' and `urine_stool.php` URSTIME aliases 'Urine Sugar 1 Hrs ... 3 Hrs' map a single-time-point request to a 4/6-point series: over-ordering and billing. Make single-point orderable variants or give a prompt to choose points. INSTIME also duplicates the insulin arm of OGTT-INS (0/60/120): document no co-ordering.
- **S15.** `molecular.php` TYPHPCR alias 'Typhoid pcr with culture' - the test is PCR only; culture is separate (CS-BLOOD). Remove.
- **S16.** `molecular.php` TPMTGEN alias 'TPMT' / DPYDGEN 'DPD deficiency test' - TPMT/DPD enzyme activity (phenotype) is a different test with different pre-analytics (transfusion invalidates phenotype). Restrict aliases to "genotype".
- **S17.** `histopathology.php` IHC-PDL1 aliases 'PD-L1 22C3 / SP142 / SP263' on one test: scoring (TPS/CPS/IC) and therapy indication differ by clone; require clone and score system as mandatory fields (they are free text now).

### Numbers needing sign-off / formula and calculation safety
- **S18.** `chemistry.php` FIB4: FormulaEngine has no sqrt, so the lab enters sqrt(ALT) by hand (F4-ALTSQ) - a classic wrong-result path (user enters ALT itself). Add `sqrt` to `FormulaEngine::FUNCTIONS` and compute from ALT; cap valid age to 35-65 with age-adjusted cut-off (2.0 above 65 y); validate platelets in 10^9/L (Pakistani analysers often print /cmm = 150000). **[SIGN-OFF]** 1.30 / 2.67.
- **S19.** `chemistry.php` APRI cut-offs "above 1.0 significant fibrosis; above 2.0 cirrhosis" - literature/WHO: HBV >0.5 significant, >2.0 cirrhosis; HCV >1.5 significant, >2.0 cirrhosis (Wai: >1.5 / >1.0 mixes). Rewrite per disease, mark `[SIGN-OFF]`; the ULN input must be same-assay.
- **S20.** `chemistry.php` FSE (FENa) and URECLE: sample type is SER/SST only, but the test needs paired spot/24 h urine. Add urine as second specimen, or the lab will receive only serum. FENa unreliable in CKD, diuretics, contrast - already noted for diuretics; add AKI context. URECLE prep says "largely replaced"; fine.
- **S21.** `endocrinology.php` FAI: no `sex => female` restriction (FAI is validated in women); no testosterone ng/dL to nmol/L helper although labs report ng/dL (factor 0.0347); unit shown as '%' (FAI is dimensionless, x100 of a ratio). **[SIGN-OFF]** range.
- **S22.** `chemistry.php` CCA: Payne formula is unreliable at low albumin and in hospital/critical-care patients; critical limits 6.5 / 13 mg/dL are applied to corrected Ca - critical flags should be on measured and ionised Ca. Albumin must be g/dL (add unit guard). **[SIGN-OFF]**
- **S23.** `endocrinology.php` ACTHST peak cortisol low limit 18 ug/dL (500 nmol/L): newer assays (Roche Elecsys II, Abbott) use about 14-15 ug/dL; a hard 18 flags "L" on adequate responses. Make text-only until the lab's assay is verified; add paediatric (below 18 y) and neonatal dose (125 ug) and low-dose 1 ug protocol notes. **[SIGN-OFF]**
- **S24.** `endocrinology.php` GHSTIM "peak below about 10 ng/mL" is the old cut-off; current consensus 7 ng/mL (assay-dependent), adults 3 ng/mL (ITT) / 1 ng/mL (glucagon, BMI-dependent); ITT needs glucose and cortisol monitoring parameters and a physician-present statement. **[SIGN-OFF]**
- **S25.** `endocrinology.php` GHSUPP nadir "about 1 ng/mL (lower with ultrasensitive assays)" - state 0.4 ng/mL for ultrasensitive; diabetes / glucose intolerance caveat. **[SIGN-OFF]**
- **S26.** `endocrinology.php` DSTHIGH: "Cortisol Suppression" range `A 18y- 50 -` makes values below 50 % flag as LOW (abnormal), but 50 % is an interpretive threshold, not a reference range; the same appears for ACTHST peak. Use interpretive text (no L/H flag). Also add: test is only meaningful after ACTH-dependent Cushing is established; ACTH measurement not part of it.
- **S27.** `chemistry.php` OGTT-INS / GTT100: SER/SST used for the glucose arms of OGTT-INS - glycolysis lowers glucose in an unseparated SST; require fluoride tube for glucose and a separate SST for insulin. GTT100 ranges start at 18 y (adolescent pregnancies unreferenced), and the two-step approach is stated, with Carpenter-Coustan 95/180/155/140 correctly given (note NDDG 105/190/165/145 alternate). **[SIGN-OFF]**
- **S28.** `endocrinology.php` ADRR: prep omits "keep plasma at room temperature - do NOT chill" (cold activation of prorenin) and MRA/diuretic withdrawal (4-6 weeks). Fix prep; direct renin in uIU/mL and aldosterone in ng/dL: conversions between ng/mL/h PRA and DRC must be stated. **[SIGN-OFF]** ratio cut-off.
- **S29.** `chemistry.php` RCF: prep says "haematocrit needed for calculation" but no Hct parameter exists, so the printed value cannot be derived. Add Hct and calculation, or state "reported by the referral lab".
- **S30.** `urine_stool.php` UPROSPOT / UMETSPOT / UNMETSPOT: results in 'ug/g creat' for metanephrines (needs urine creatinine param) and spot protein without creatinine - risk of unadjusted values being flagged against 24 h limits. Add creatinine input and mark "no 24 h limits apply".
- **S31.** `urine_stool.php` fluid chemistry `$fluid`: one generic test for pleural/ascitic/pericardial/synovial/cyst - correct approach (no limits), but container is `SCN` for all while prep requires fluoride (FL-GLU, FL-LAC) or heparinised blood-gas syringe (FL-PH), and amylase/lipase/TG/cholesterol have well-known cut-offs (pleural TG > 110 mg/dL chylothorax; ascitic TG; pancreatic fluid amylase). Provide the right container or an explicit warning on the order; add "serum paired" order prompt for protein, LDH, albumin (Light/SAAG), glucose, bilirubin, creatinine (urinoma needs fluid:serum ratio).
- **S32.** `urine_stool.php` CSF-CC: RBC range 0-0 flags any red cell, ordinary after traumatic tap; WBC 0-5 /uL for >=28 d (infants up to 20 in the first months); no critical value for CSF with organisms or WBC outbreak, CSF-GLU has no critical (hypoglycorrhachia below about 20 mg/dL is commonly called). **[SIGN-OFF]**
- **S33.** `urine_stool.php` SAAG (existing) range `- 1.1` only flags above 1.1; SAAG >= 1.1 is the portal-hypertension class (boundary error); FL-ALB prep references SAAG. Fix boundary/wording. **[SIGN-OFF]**

### Sample type / container / pre-analytics
- **S34.** `hematology.php` PLTAGG is `out` yet requires fresh room-temperature whole blood within 2 hours: cannot be shipped; keep in-house or flag "patient must attend the performing centre". METHB is `out` with TAT 2 h and "analyse within 1 hour" - same contradiction (also, blood is not iced for co-oximetry per most analyser makers; follow the analyser IFU). Add critical for methaemoglobin (commonly >=20-30 %, treatment threshold clinical) **[SIGN-OFF]**.
- **S35.** `hematology.php` EOSCOU: sample fixed as urine but aliases include sputum eosinophils; sputum needs SPT/SPC. Split or make sample selectable.
- **S36.** `immunology.php` NMDARAB: sample type SER/SST but prep says CSF is preferred; serum-only negative can be falsely reassuring. Default CSF (+ paired serum) or add both. Similar: GALMAN offers BAL but sample list is serum only; JCVQ plasma only but prep says CSF/urine (PML diagnosis is CSF).
- **S37.** `molecular.php` `$onc` prep text says "Peripheral blood or bone marrow in EDTA" for all, but FISH tests are HEP containers and ALLPANEL includes cytogenetic work needing heparin; fix prep per test (karyotype and FISH on interphase: sodium heparin or per lab; molecular: EDTA). Germline panels HBOCPANEL/HERCANPANEL inherit the onc prep (tumour tissue/cfDNA text) and lack the genetic consent statement `$consent`; they must carry consent and counselling text.
- **S38.** `chemistry.php` TDM tests (FLECAINI, LAMOTRIG, LEVETIR, EVEROLIM, SIROLIM, CYCLOC2) on SST gel tubes: gel adsorbs some drugs (lipophilic, e.g. flecainide); require plain/red-top or EDTA as per assay. `$tdm` prep also lacks "steady state" and the transplant-specific targets.
- **S39.** `microbiology.php` WATARS/WATCHEM use container WTB (sterile 500 mL bottle with sodium thiosulphate) - thiosulphate-treated sterile bottle is for bacteriology only; chemical and arsenic analysis need a clean acid-washed plastic container and 1-2 L (prep says so; container contradicts). Arsenic limit 10 ug/L (WHO provisional) differs from Pakistan standard 50 ug/L: label the standard used. **[SIGN-OFF]**
- **S40.** `toxicology.php` TX-UNKGCMS sample type NBM but prep says blood/urine/gastric lavage; make sample selectable. BC-CNPH / GL-CNPH (aluminium phosphide, very common in Pakistan): phosphine is volatile - state sealed headspace container and that gastric lavage is the better matrix.
- **S41.** `endocrinology.php` / `molecular.php` NBSEXT, NBSGEN, NBS: collection "24-72 hours" must add preterm, NICU, TPN and transfused neonates (repeat at 7-14 days; TSH window), and the result "Result by Panel" is one free-text field - no positive/negative structure or critical call for e.g. MSUD/galactosaemia/SCID abnormalities.

### TAT classes (urgent tests labelled as routine send-outs)
- **S42.** `molecular.php` CCHFPCR, NIPAHPCR TAT 120 h: CCHF is endemic in Balochistan/KP; the result drives isolation and ribavirin decisions. Set STAT/24 h to the NIH/reference lab with a critical-call workflow and a collection-safety statement (BSL-3 handling; phlebotomy PPE).
- **S43.** `molecular.php` PMLRARAFISH TAT 336 h: acute promyelocytic leukaemia is a medical emergency (DIC); target TAT 24-48 h or flag "urgent". `hematology.php` ADAMTS13 168 h for suspected TTP: state that treatment must not wait for the result. `toxicology.php` BQ-MEOH 120 h / UC-MEOH, BC-MEOH 96 h: methanol poisoning needs bedside osmolal gap/pH/lactate and urgent assay; label "STAT only".
- **S44.** `urine_stool.php` UPBGSPOT TAT 6 h (ok) but U24PBG 168 h send-out: for acute porphyria a spot PBG/creatinine on the same day is the safe route; state this in the prep.

### Result structure / report wording
- **S45.** `molecular.php` HIVGRT and DENGENO use `SOD` (result options "Not detected / Detected"): a resistance genotype is a list of mutations/interpretation, not detected/not detected; the printed normal "Not detected" is misleading. Use `SOT`. DENGENO is research use only: do not make it orderable for patients.
- **S46.** Pathology templates `HP-SPSTAIN`, `HP-IHC` pre-fill "Appropriate positive and negative controls were run and gave the expected results" - a QC attestation must be an explicit action. `immunology.php` FOODIGG says validity is disputed (good) but the report needs a printed disclaimer (AAAAI/EAACI do not recommend IgG food testing).

### Packages
- **S47.** `packages.php` PKG-PIH (pregnancy hypertension) lacks quantitative proteinuria (spot protein:creatinine/24 h), uric acid and pregnancy-specific ranges; URE alone is not sufficient for pre-eclampsia work-up.
- **S48.** `packages.php` PKG-MMRIGG is labelled "IgG" but contains MEASLES and MUMPS, which are combined IgM/IgG tests, so IgM is ordered and priced; use IgG-only tests or rename. PKG-BRUELISA, PKG-MYCOSER fine.
- **S49.** `packages.php` PKG-CMP / BMP / CHEM7 use FBS (fasting glucose): CMP/BMP are valid on random samples; fasting requirement will be inherited and can cause unnecessary re-collection; PKG-CVRISK/PKG-MENO include LIPID (fasting) but no fasting flag is shown for the package: derive `fasting_required` from members. PKG-CHEM12 ordering is "lab-defined" - acceptable.
- **S50.** `packages.php` PKG-FLUIDLA (fluid LDH + albumin) omits the paired serum LDH/albumin/protein needed for Light/SAAG interpretation; PKG-CHESTPAIN is a single-time-point troponin (TROPI prep says serial 0/3 h): add serial option text.
- **S51.** Radiology tests (`radiology_tests.php`): no pregnancy/LMP screening statement on XR-ABD, XR-KUB, XR-PELVIS, XR-LSPINE; USG-OB2/OB3 have no prep; alias 'USG pelvis' is on the female-only test (a male patient cannot find the right order); USG-TVS prep ok. Contrast/MRI/CT are not in this set (deferred) - when added they need contrast allergy, eGFR/metformin, pregnancy and MRI-metal/implant screening before they are orderable.

## NIT (24)

- N1. `chemistry.php` GS: strips are unreliable in neonates and shock/polycythaemia (noted partly); no critical glucose values for POC (<50 / >400 mg/dL commonly) **[SIGN-OFF]**; no range at all means no flag.
- N2. `chemistry.php` BNP threshold 100 pg/mL is for acute HF rule-out; age/sex/renal adjustments and the neonatal exclusion should be in the text. **[SIGN-OFF]**
- N3. `chemistry.php` ACE: children have higher values; ACE inhibitor prep present (good).
- N4. `chemistry.php` NRBC range 0-0 from 28 d and no neonatal band; add "correct WBC for NRBC" instruction.
- N5. `chemistry.php` RBCC ranges (neonate 4.0-6.6, adult M 4.5-5.9, F 3.8-5.2) are textbook-level; Pakistani adult male limit usually 4.5-5.5. **[SIGN-OFF]**
- N6. `hematology.php` ASUBGRO flags "A2" as abnormal ("!A2"); A2 is a normal variant. LECELL: add "negative does not exclude SLE". IPF/RETHE: analyser-specific units only.
- N7. `immunology.php` `AB()` default marks "Positive" abnormal for immunity tests (Parvovirus IgG, vaccine antibody) - IgG positive means immune; use neutral wording.
- N8. `immunology.php` OLIGOBAND types: type 5 is "monoclonal bands in CSF and serum", not "serum only"; type 3 is "CSF-restricted bands plus identical bands in serum". Fix labels. **[SIGN-OFF]**
- N9. `immunology.php` TSPOTTB: add sample stability (do not refrigerate; process within the assay window).
- N10. `immunology.php` LEPTOG only IgG (IgM is the acute marker), CHIKG only IgG; add IgM or note.
- N11. `immunology.php` CANDAB: low clinical value; confirm the lab wishes to list it; FRAB, WNV/YFV/ZIKA correctly "referral/research".
- N12. `microbiology.php` NAEGLERIA: negative direct exam does not exclude; positive must be a critical call; add PCR note.
- N13. `microbiology.php` RSVAG category MICRO-STAIN (should be rapid antigen/IMM or MICRO); alias 'RSV' ambiguous with RESPPANEL.
- N14. `molecular.php` NATSCR prep says "reactive / non-reactive" but result options are Detected / Not detected; align. Blood-donor NAT is a blood-bank service rather than patient diagnostics.
- N15. `molecular.php` LIFEGEN/ALZGEN: add a predictive-testing/counselling statement and "not clinically validated" for lifestyle panels; TPMTGEN prep sentence about transfusion is garbled (genotype is robust; phenotype is affected).
- N16. `molecular.php` NIPT: add disclaimers (screening only; vanishing twin, maternal malignancy, transplant, transfusion); carriers/CARRIEREXP use `MOL-NIPT` category though not prenatal.
- N17. `urine_stool.php` UANGAP / UCLCRE / UUACR: no ranges (intentional); BALEXAM total count in /uL while labs often use cells/mL.
- N18. `urine_stool.php` LIGHT: add albumin-gradient (>1.2 g/dL) note for diuretic-treated patients.
- N19. `urine_stool.php` CSF-GLU / CSF-PRO ranges are adult level (28 d onward); child ranges for protein 20-40 and glucose 50-80 mg/dL differ. **[SIGN-OFF]**
- N20. `toxicology.php` UD-PPX (propoxyphene withdrawn worldwide) and UD-MQL: mark obsolete; all 'UC-*' confirmation tests share one gap code COCQUACO (coverage map inaccurate).
- N21. `packages.php` PKG-TFTFT4 mixes total T3 with free T4 and PKG-TFTEXT lists both free and total (clinically redundant, as in source); PKG-BGXM omits antibody screen (ICT) - consider adding; PKG-AMPHMETH duplicates UDS5 members; PKG-CBCPBF check CBC does not already include a film.
- N22. `CSV` full-gap-resolution: 'Biopsy (Three or More Specimens)' mapped to BX-SMALL/BX-MED (billing by count needs a per-specimen quantity); 'Urine Protein Electrophoresis (Research Purpose Only)' mapped to a clinical UPEP without the research-only caution; 'Fibrin (out source)' flagged "confirm" yet aliased (see S6); 'HBV/HCV NAT' (see S1).
- N23. `Narrative` OB/thyroid/breast: no TI-RADS / BI-RADS fields; fetal sex field correctly absent; keep it absent.
- N24. `endocrinology.php` HISTAMINE/serotonin/catecholamine send-outs correct on ice/frozen; add "avoid drugs/foods for 3 days" to plasma catecholamines and note plasma metanephrines (METAN) need supine sampling.

## Counts
- BLOCKER 9 (B1-B9; B1-B3 and B4-B7 are the same defect class: pre-filled negative/normal results).
- SHOULD-FIX 51 (S1-S51).
- NIT 24 (N1-N24).

## Needs pathologist sign-off before go-live (numeric / wording)
CCA critical 6.5/13 and ref 8.6-10.2; FIB-4 1.30/2.67; APRI cut-offs; FENa 1 %/2 %; BUN/Cr 10-20; BNP 100; ACTH peak 18; GH peak 10 and nadir 1; dex low-dose 1.8; midnight cortisol 1.8 / 7.5; DST high-dose 50 %; GTT100 95/180/155/140; CSF-GLU/PRO/Cl, CSF cell counts, QAlb; methaemoglobin 1.5 %; RBCC bands; water arsenic 10 ug/L; SLPC 1x10^6/mL; Light 0.5/0.6/0.67; urine ACR KDIGO 30/300; all `AR()` assay-specific ranges (no number stated, correct).

## Comparison with Chughtai / IDC
Coverage is now close (point-of-care glucose, timed glucose, OGTT with insulin, dynamic endocrine tests, BNP vs NT-proBNP, T-SPOT, galectin-3, genetic/NIPT/CGP send-outs, toxicology matrices, water, fluids, packages). Gaps still worth listing: anti-D titre as numeric critical test, urine/serum multi-specimen calculators, separate donor entity for cross-match screening, CSF IgG index and CSF Gram/culture panel linkage, UFC/ACTH linkage for DST, plasma/serum single-analyte metanephrine split, and radiology twins/BPP/Doppler variants and CT/MRI with safety screening.

---

# Resolution

Applied 2026-12-17 after the owner decisions (fast reporting stays, but a prefilled negative must never be able to pass as a finding). Code: `app/Services/Results/NarrativeResultService.php`, `app/Models/Result/NarrativeResult.php`, `resources/js/pages/Lab/Narrative/Edit.tsx`, `database/seeders/Narrative/*`, `database/seeders/Catalog/expansion/*`, `app/Support/Lab/FormulaEngine.php`. Tests: `tests/Feature/Lab/NarrativeReportTest.php`, `tests/Feature/Catalog/*`, `tests/Unit/Lab/FormulaEngineTest.php`, `tests/e2e/narrative.mjs`.

## The "default - not confirmed" mechanism (B1-B7)

- Each narrative section keeps the template's normal wording as a **proposal**. In the report snapshot (`narrative_results.sections`) a section that still holds untouched template text carries `is_default = true`; it has no `confirmed_by / confirmed_at / confirm_method` until the reporter acts. It is the same idea as `defaults_confirmed_*` on parameter sheets.
- A section becomes a result only when the reporter (a) edits it (`confirm_method = edited`), (b) presses **Confirm** on that section (`confirmed`), or (c) uses **Confirm all sections as normal** (`confirm_all`; also stored on the report as `confirm_all_by / confirm_all_at`). Section and confirm-all actions write `audit_logs` events `narrative.section_confirmed` / `narrative.confirm_all` (who, when, which sections). Re-sending the unchanged default text (the editor autosaves every section) does **not** confirm it.
- The **impression is never prefilled**. The template's `impression_default` is now only the "normal impression" offered by a one-click, logged action (`POST /lab/narrative/{item}/normal-impression`): allowed only when every section is confirmed, never over text already written (409), stores `impression_source = normal_inserted` + `impression_inserted_by/at`, audit event `narrative.normal_impression`. Editing the inserted text makes it `typed`. Templates where a normal impression is unsafe carry none (ECG, PBF, Pap, cultures, O&P, all obstetric, obstetric Doppler).
- **Server-side gate** (`assertReportable`) on submit, verify and approve (and sections re-checked on amend): a required field that is empty -> `section_required`; any section still `is_default` -> `sections_unconfirmed` (message names the sections and the remedy); empty impression -> `impression_required`. The UI shows a badge **Default - confirm**, a per-section Confirm button (Ctrl+Enter confirms and moves to the next unconfirmed section), the count of unconfirmed sections, and the header action **Confirm all sections as normal**; the print builder never prints an unconfirmed default.
- **No required field may be prefilled**: enforced for seeded templates by a test, and for lab-edited templates by the admin template API (422 when a required section has default text).
- Amended reports keep the confirmations: they live in the sections snapshot, so the amendment trail (old/new sections) shows who confirmed what and how.
- API: `POST narrative/{item}/sections/{key}/confirm`, `POST narrative/{item}/confirm-all`, `POST narrative/{item}/normal-impression`; the report payload now carries `normal_impression`, `impression_source`, `confirm_all_at`, `unconfirmed`, and per-section `is_default / confirmed_at / confirm_method`. Migration `2026_12_29_000001_narrative_default_confirmation.php`.

## Blockers

| # | Resolution |
|---|---|
| B1 | Imaging templates keep per-section normal text as a flagged default; impression no longer prefilled (logged "Insert normal impression" only after all sections are confirmed). Echo pulmonary section no longer claims "pressure not elevated" (TR velocity measurement added). |
| B2 | USG-OB1/OB2/OB3 and DOP-OB rewritten: number of fetuses, sac location, yolk sac/embryo, cardiac activity, FHR, presentation, placenta, AFI, fluid category, UA end-diastolic flow and PI are required empty choices (present / absent / not assessed, AEDF / REDF as options); no viability, singleton, three-vessel cord, retroplacental or liquor default; impression removed. Twins / triplets / higher-order and chorionicity are covered inside the same templates (extra fetus sections), and BPP fields were added to OB3, so the existing twin / triplet / BPP test names are backed by a real template. The critical-call workflow (tick **Critical finding**, log the call) is named in each template description for absent cardiac activity and AEDF / REDF. |
| B3 | ECG-12: rhythm, rate, axis, PR, QRS, QTc and ST-T are required with no default (pick-lists / numerics); impression removed; description lists the critical-call findings (STEMI pattern, complete heart block, VT/VF, asystole, QTc above 500 ms). |
| B4 | CY-PAP: adequacy, general categorisation, organisms and interpretation are required Bethesda pick-lists with nothing selected; epithelial abnormality field added; only the "negative smear does not exclude" recommendation remains. |
| B5 | HM-PBF: RBC, WBC (incl. blasts), platelets and haemoparasite statement required with no default; parasite pick-list (not seen after adequate fields / species); impression removed. |
| B6 | MB-CS-URINE: culture result pick-list by read time ("No growth at 24 h - final report pending" vs "No growth after 48 h - FINAL"), required collection method (the significance threshold depends on it), no default, AST text no longer "not applicable". |
| B7 | UR-STOOL-OP: result is a required pick-list (none seen / protozoa / helminths / both) with an organisms-seen field; repeat-specimen comment kept. |
| B8 | New containers `GLU` (glutaraldehyde) and `MIC` (Michel / saline). BX-REM now uses `GLU`. BX-RENAL is light microscopy in formalin only; new BX-RENIF (IF, `MIC`); BX-SKINIF is IF only (`MIC`, LM is BX-SMALL). Packages PKG-RENALBX (LM + IF + EM) and PKG-SKINBX (LM + IF) order all required containers at once so the collector gets one labelled container per core. The database model has one container per test, so "several containers per biopsy" is delivered through these packages. |
| B9 | PKG-XMSCR and PKG-XMNAT **removed** (a package binds all members to one patient; donor results would print on the recipient report without donor identity; rapid cards are below accepted donor screening; NAT members double-billed NATSCR). CSV rows verify 23 / 24 set to `not_added`. NATSCR prep now says blood-donor NAT is a blood-bank service and never belongs on a recipient order, and "detected / not detected" wording. A separate donor entity remains a blood-bank module task (see checklist). |

## Should-fix

Fixed means changed in the seeder data (a fresh seed or `lab:seed-catalog --refresh` applies it; removed aliases are listed in `retired.php` so refresh also removes them from seeded companies).

| # | Status | Resolution / reason |
|---|---|---|
| S1 | Fixed | 'HBV NAT', 'HCV NAT', 'HIV NAT' removed (aliases.php, molecular.php, retired.php); CSV rows set to `not_added`. |
| S2 | Fixed | HEPSCR package alias removed. |
| S3 | Fixed | MALB alias removed; new test UALBSPOT (spot albumin concentration, mg/L) owns 'Urine Albumin (Spot)'. |
| S4 | Fixed | U24VMA catecholamine-group alias removed. |
| S5 | Fixed | CVS / prenatal thalassaemia aliases moved to PNDKFM; 'Thalassaemia Genetic Profile...' moved to HBGENPAN; THALMUT prep says blood only. |
| S6 | Fixed | 'Fibrin (out source)' alias removed. |
| S7 | Fixed | ICT anti-D aliases removed; new numeric test ANTIDTIT (titre parameter, critical-call text; the critical titre stays lab-defined, **[SIGN-OFF]**). |
| S8 | Fixed | METAN split into metanephrine and normetanephrine parameters, each assay-specific (no combined 0-90 range). |
| S9 | Fixed | PROBNP 'Heart failure marker' alias removed (main chemistry file). |
| S10 | Not fixed | Needs the lab to confirm what U24CA measures; not a data defect. |
| S11 | Fixed | FACII 'Prothrombin activity' removed. |
| S12 | Fixed | BUNCR 'Urea creatinine ratio' removed; prep explains the scale difference. |
| S13 | Fixed | PORPHB 'Erythrocyte protoporphyrin' removed. |
| S14 | Fixed | INSTIME / URSTIME single-time-point aliases removed; INSTIME prep: full series, never co-order with OGTT-INS. |
| S15 | Fixed | TYPHPCR 'Typhoid pcr with culture' removed. |
| S16 | Fixed | 'TPMT' and 'DPD deficiency test' aliases replaced by genotype wording. |
| S17 | Fixed | IHC-PDL1: clone / platform and scoring system (TPS / CPS / IC) are pick-lists. Parameter sheets do not have a "required" flag, so completeness is a reporting-practice control, not a hard block. |
| S18 | Fixed | `sqrt` added to FormulaEngine; FIB4 now computes from ALT (F4-ALTSQ removed); platelet unit and age validity in prep and range text. A hard age window is not enforced (the engine has no conditionals). |
| S19 | Fixed | APRI range is text only with the disease-specific WHO cut-offs (no single numeric flag). **[SIGN-OFF]** |
| S20 | Partly | FENa / urea clearance need serum plus urine; a test has one sample type, so the two-specimen requirement is in the preparation text (and AKI / diuretic caveats). |
| S21 | Fixed | FAI is female-only, unit removed (dimensionless), ng/dL conversion factor in prep. No separate helper parameter. |
| S22 | Fixed | Critical limits removed from corrected calcium; critical calls on measured / ionised Ca; g/dL guard text. Reference 8.6-10.2 stays **[SIGN-OFF]**. |
| S23 | Fixed | ACTHST peak cutoff replaced by "assay- and protocol-specific" text; paediatric / neonatal / 1 ug notes added. |
| S24 | Fixed | GHSTIM cut-off replaced by assay-specific text; glucose monitoring parameter; physician-present statement for ITT. |
| S25 | Fixed | GHSUPP number removed; caveats added. |
| S26 | Fixed | DSTHIGH suppression is interpretive text (no L/H flag); ACTH-dependent prerequisite stated. |
| S27 | Fixed | OGTT-INS uses a fluoride tube for glucose plus a separate SST for insulin; GTT100 prep names the NDDG alternative and adolescent pregnancy. |
| S28 | Fixed | ADRR prep: room temperature, do not chill, MRA / diuretic withdrawal, PRA vs DRC not interchangeable. |
| S29 | Fixed | RCF prep states the referral lab calculates the haematocrit-corrected value (CBC haematocrit to be sent). |
| S30 | Fixed | UMETSPOT / UNMETSPOT carry creatinine and a per-gram-creatinine result; UPROSPOT states no 24 h limits apply. |
| S31 | Fixed | Fluid glucose and lactate use fluoride (`FLU`), pH a heparinised syringe (`ABGS`); paired-serum order prompt and TG / amylase notes added. |
| S32 | Fixed | CSF RBC range removed; critical-call text for organisms / markedly raised WBC / hypoglycorrhachia (limits lab-defined, **[SIGN-OFF]**). |
| S33 | Fixed | SAAG is interpretive text with the correct boundary (1.1 or more = portal hypertension). |
| S34 | Fixed | PLTAGG and METHB are in-house / not shippable; methaemoglobin has a critical-call note only (limits lab-defined). |
| S35 | Fixed | EOSCOU is urine only; new EOSSPT (sputum, `SPT` / `SPC`). |
| S36 | Fixed | NMDARAB defaults to CSF with paired serum; GALMAN serum only, new GALMANBAL (BAL); JCVQ plasma only, new JCVQC (CSF). |
| S37 | Fixed | FISH tests use heparin prep; ALLPANEL notes the separate heparin tube; HBOCPANEL / HERCANPANEL are germline (blood, counselling and consent text). |
| S38 | Fixed | FLECAINI, LAMOTRIG, LEVETIR move to a plain tube; TDM prep adds steady state and transplant targets. |
| S39 | Fixed | New container `WTC` (clean acid-washed bottle) for WATARS / WATCHEM; arsenic prep names the WHO 10 ug/L and Pakistan 50 ug/L standards. |
| S40 | Partly | BC-CNPH / GL-CNPH: sealed headspace and matrix advice added. TX-UNKGCMS keeps one sample type (a test has one); the order text says to choose the matrix and the container follows. |
| S41 | Partly | Preterm / NICU / TPN / transfused repeat and call-back wording added to NBS, NBSEXT, NBSGEN. A structured positive / negative panel result needs a result-sheet redesign: not done. |
| S42 | Fixed | CCHFPCR and NIPAHPCR 24 h target with critical-call and PPE statements. |
| S43 | Fixed | PML-RARA FISH 48 h urgent; ADAMTS13 "do not wait for the result"; methanol tests 24 h and "STAT only". |
| S44 | Fixed | U24PBG prep routes an acute attack to spot PBG. |
| S45 | Fixed | HIVGRT uses a free-text result (`SOT`); DENGENO (research use only) removed, CSV row `not_added`. |
| S46 | Fixed | HP-SPSTAIN and HP-IHC controls are an explicit pick-list; FOODIGG prep carries the mandatory printed disclaimer. |
| S47 | Partly | PKG-PIH gains spot protein / creatinine (uric acid is already in RFT). Pregnancy-specific ranges need the pathologist. |
| S48 | Fixed | PKG-MMRIGG renamed; description says IgM and IgG are both ordered. |
| S49 | Partly | CMP / BMP / CHEM7 use random glucose (RBS). Deriving `fasting_required` from package members needs a package-model change: not done. |
| S50 | Fixed | PKG-FLUIDLA adds paired serum LDH / albumin / protein; PKG-CHESTPAIN states serial troponin. |
| S51 | Partly | Pregnancy screening statement on XR-ABD / KUB / PELVIS / LSPINE, prep for OB2 / OB3, bare 'USG pelvis' alias no longer on the female-only test. CT / MRI contrast, eGFR, pregnancy and implant screening belongs to the radiology catalog (other agent). |

## NITs fixed because trivial

N4 (NRBC: correct the WBC), N6 (A2 is a normal variant), N8 (oligoclonal band type labels), N14 (NATSCR wording), N15 (TPMT sentence, partly), N16 (NIPT disclaimers), N18 (Light criteria albumin-gradient note). All other NITs and every **[SIGN-OFF]** number are left for the pathologist.
