# Catalog gap analysis: IDC and Drlogy name lists vs our seeded catalog

Generated 2026-12-17. Our catalog was read read-only from `database/seeders/Catalog/*.php` (helpers, masters, retired and packages excluded): **494 test definitions** when read. A fix agent was editing it concurrently, so re-run the match before acting on any line.

## Sources and limits (read first)

- **IDC (idc.net.pk)**: 514 test names plus IDC test codes, from the public Laboratory Test List page (the page loads a table with columns Sr#, Test Name, Code). IDC publishes no categories, sample types or turnaround there, so the category headings below are my keyword guesses.
- **Drlogy (www.drlogy.com)**: 217 names from the site's public 'report format' navigation index, with Drlogy's own department grouping. This is a report-format list, so it contains single analytes (MCV, MPV, ALC...) that we model as parameters inside panels. Treat those as parameter checks, not missing tests.
- **Chughtai Lab was NOT reachable.** `www.chughtailab.com` returns a 301 to `chughtailab.com`, and the sandbox proxy refuses that host (HTTP 403, not on the allowed list). No Chughtai names exist in the CSV or here. Its robots.txt also declares `ai-train=no`. So 'appears in both labs' below means IDC and Drlogy, not Chughtai.
- **Matching method**: lower-case, strip punctuation, split parenthetical variants, normalise spellings (haemo/hemo, abs/antibody, serum/blood/test dropped) and compare against our test name, test code, aliases and parameter names. 'exact' = identical variant; 'fuzzy' = token subset (probably covered, verify). The matcher is crude: some 'missing' items exist in our catalog under another name, and some fuzzy hits are wrong (for example 'Fluid RBC Count' matched to CBC). Every line needs a human glance before seeding. Nothing here was seeded.

## Match totals

| Source | Names | Exact | Fuzzy/code (verify) | Missing |
|---|---|---|---|---|
| IDC | 514 | 268 | 119 | 127 |
| Drlogy | 217 | 142 | 18 | 57 |

## Tier 1: missing and present in BOTH IDC and Drlogy lists (highest priority)

| Name (IDC) | Drlogy name | Suggested code | Note |
|---|---|---|---|
| Coagulation Profile | Coagulation Profile (Hematology) | COGP | present in both public lists |
| Factor II Prothrombin Mutation | Factor II Mutation (Molecular Genetics) | FX2 | present in both public lists |
| Anti Histone Ab | Anti Histone (Immunology) | HIS | present in both public lists |

Also confirm these two-source overlaps by eye, because the matcher missed them (names differ): Drlogy `CMP` = IDC `Comprehensive Metabolic Panel`; Drlogy `ALC`/`ANC`/`AEC`/`ABC`/`AMC` = IDC `Absolute Lymphocytes/Basophils Count` (check whether our CBC absolute-count parameters cover these before adding stand-alone tests); Drlogy `Peripheral Blood` = IDC `Peripheral film by Hematologist`; Drlogy `Prostate Biopsy`/`Liver Biopsy` are site-specific cases of IDC `Biopsy (S/M/L)`.

## Tier 2: missing, IDC list only (grouped by guessed category)

Suggested code = IDC's own code (a convenient short code, not a standard). Ordered inside each category as published by IDC.

### Chemistry (41)

- ACE `ACE`
- Brochial ALveolar Lavage Examination `BAL`
- Absolute Basophils Count `BASO`
- Blood Bag Screening `BBSCR`
- Body Mass Index (BMI) `BMI`
- Urinary Cannabinoids `CANA`
- Chemistry-12 `CHEM12`
- Chemistry-7 (Random) `CHEM7R`
- Hep B Core Total `CORET`
- Cryptosporidium `CRYP`
- Type-I Diabetes (T-1D) autontibody Panel `DAP`
- Dir Bilirubin `DB`
- Overnight Dexamethasone Suppresion Test `DEXMST`
- Pancreatic Elastase 1 in faeces `ELASTASE`
- Serum Electrolytes with Bicarbonate `ELEB`
- Free Androgen Index `FAI`
- Fractional Excretion of Sodium `FSE`
- Flu Screening Panel `FSP`
- ASF Triglycerides `FTGL`
- Glucose 2Hrs PP `G2`
- Glucose by Strip `GS`
- Oral GTT with 100 gm Glucose `GTT100`
- Oral GTT  with 75g Glucose `GTT75`
- High Sensitive CRP `HSC`
- MP by ICT method `ICTMP`
- LE Cells `LE`
- LFT for DRK Research Project `LFTRP`
- Lipid Profile Random `LPR`
- Micro ID `MID`
- Pro-BNP (N-terminal) `PBNP`
- PIH Profile `PIH`
- Pituitary Function Profile `PITF`
- Post Dialysis Profile `POSTD`
- Pre. Dialysis Profile `PRED`
- Pus Routine Examination `PUSR`
- Syphilis TP `STP`
- Tricycic Antidepressants `TCA1`
- Tubal Patency `TUBP`
- Urea - Crea `UC`
- VLDL `VLDL`
- Vision Test `VS`

### Immunology / Serology (27)

- Anti-Centromere Antibody `AC`
- Anti Cardiolipin IgG `ACAG`
- Anti Cardiolipin IgM `ACAM`
- Acetyle Choline Receptor  Abs `Acety`
- ANA by Immunoblot (ANA Quantrix) `ANAB`
- ANA Group Test (extended autoimmune profile) `ANAGT`
- Anti Phospholipid IgG `APLG`
- Anti Phospholipid IgM `APLM`
- Aspergillus Galactomannan (Aspergillus antigen) `ASPG`
- Anti Thrombin III `ATH3`
- Hep B & HCV `BC`
- Hep B Core IgM `COREM`
- Deamidated Gliadinpeptid-IgA `DGPA`
- Deamidated Gliadinpeptid-IgG `DGPG`
- Echinococus  Ab. `ECH`
- Food Allergens Profile `FAP`
- HBs Ag (Screening) `HBVS`
- Inhalant Allergens Profile `IAP`
- Anti Myeline Oligodendrocyte Glycoprotein (MOG)Abs `MOG`
- Neuronal Ab (Amp,CV2,Hu,Ri,Yo,PNMA2,SOX1,Titin) `NAB`
- Aquaporin 4-IgG abs (NMO) `NMOG`
- Parietal Cell Ab. `PCAB`
- Phospholipase-A2-receptor-IgG abs `PLRA`
- Rh Antibody Titre `Rh`
- Renal Stone Analysis `STONE-R`
- T-Transglutaminase IgA `TTA`
- V. Zoster IgM `VZVM`

### Urine / Stool / Body fluids (19)

- 24 Hrs. Urine for Citric Acid `24CIT`
- 24 Hrs. Urine for Copper `24UCO`
- 24 Hrs Urine Electrolyte `24UE`
- 24 Hrs. Urine Magnesium `24UMG`
- 24 Hrs Urine Phosphorus `24UPH`
- Fluid for Cell Count `CELCO`
- Fluid Amylase `FAMY`
- Fluid Creatinine `FCR`
- Fluid Lipase `FLIP`
- Fluid pH `FPH`
- Fluid Protien `FPR`
- Fluid Sugar `FS`
- Fluid Urea `FUREA`
- 24 Hrs Urine Oxalate `OXAL`
- Peritoneal Fluid R/E `PERF`
- Stool for Reducing Substance `RS`
- Sputum Routine Examination `SPG`
- Spot Glucose `SPOTG`
- Urine Magnesium `UMG`

### Hematology / Coagulation (12)

- Absolute Lymphocytes Count `ALC`
- Basic Metabolic Panel `BMP`
- Comprehensive Metabolic Panel `CMP`
- Coagulation Profile `COGP`
- Coombs (Dir) `COMD`
- Coombs (Indir) `COMID`
- Fibrin Degradation Products `FDPs`
- Peripheral film by Hematologist `PF`
- Platelets Count `PLT2`
- RBC Folate `RCF`
- Hemosiderin `SHEM`
- Urine Hemoglobin `UHB`

### Hormones / Endocrinology (8)

- 24 Hrs. Urine Free Cortisol `24COR`
- Androstenedione `ANDRO`
- Serum Cortisol Midnight `CORMID`
- Dihydrotestosterone `DHT`
- Extended Thyroid Profile `ETFT`
- Insulin autoantibodies `IAA`
- Insulin Like Growth Factor 1 `IGF`
- Short Synacthen Test (ACTH Stimulation Test) `SST`

### Microbiology (9)

- MTB By DNA PCR (Gene Expert) `GENE`
- N. gonorrhoea by Culture `GONN`
- Smear for Leishmaniasis `LDB`
- Microfilaria Smear `MFS`
- Tissue for Culture `TCS`
- Uretheral Swab for Culture: `USC`
- Water Arsenic `WAR`
- Water Chemical Analysis `WCH`
- Wet Smear `WET`

### Histopathology / Cytology (8)

- Biopsy (L) `BIPL`
- Biopsy (M) `BIPM`
- Cytology `CYT`
- FNAC by Radiologist `FNARAD`
- Anti Histone Ab `HIS`
- Histopathology Processing `HISTO`
- IHC Two Antibodies `IHCTW`
- Urine for Schistosomiasis `SCHU`

### Molecular / Virology PCR (2)

- Double Std. DNA IgG `DANA`
- Factor II Prothrombin Mutation `FX2`

### Toxicology / Drugs (1)

- Drug of Abuse Profile `DOAP`

## Tier 3: missing, Drlogy list only

| Drlogy dept | Name | Suggested handling |
|---|---|---|
| Hematology | Blood | new test or panel |
| Hematology | ALC | parameter inside existing panel? |
| Hematology | APC | parameter inside existing panel? |
| Hematology | ABC | parameter inside existing panel? |
| Hematology | AMC | parameter inside existing panel? |
| Hematology | Peripheral Blood | new test or panel |
| Hematology | Coagulation Profile | new test or panel |
| Hematology | ANC | parameter inside existing panel? |
| Hematology | Factor XI Deficiency | new test or panel |
| Hematology | Factor X | new test or panel |
| Hematology | IPF | new test or panel |
| Molecular Genetics | CF Gene Mutation | new test or panel |
| Molecular Genetics | TPMT | new test or panel |
| Molecular Genetics | Factor II Mutation | new test or panel |
| Biochemistry | Vitamin K | new test or panel |
| Biochemistry | Vitamin B9 | new test or panel |
| Biochemistry | CMP | new test or panel |
| Biochemistry | Flecainide | new test or panel |
| Biochemistry | Manganese Blood | new test or panel |
| Biochemistry | FPG | parameter inside existing panel? |
| Biochemistry | GSBV | new test or panel |
| Biochemistry | DNPH | new test or panel |
| Biochemistry | acrolimus | new test or panel |
| Biochemistry | CRT | parameter inside existing panel? |
| Biochemistry | Microbiology | new test or panel |
| Biochemistry | Malaria | new test or panel |
| Microbiology | Group B Strep | new test or panel |
| Microbiology | Ova And Parasite | new test or panel |
| Microbiology | Myco Panel | new test or panel |
| Microbiology | Gonorrhea | new test or panel |
| Microbiology | Mycobacterial | new test or panel |
| Tumor Markers | Galectin 3 | new test or panel |
| Tumor Markers | Pax8 | new test or panel |
| Immunology | RAST | new test or panel |
| Immunology | Anti B Titre | new test or panel |
| Immunology | Anti A Titre | new test or panel |
| Immunology | Ribosomal P | new test or panel |
| Immunology | Anti Histone | new test or panel |
| Immunology | GQ1B Antibody Igg | new test or panel |
| Immunology | GM1 Antibody Igg | new test or panel |
| Immunology | GM1 Antibody Igm | new test or panel |
| Immunology | GD1B Antibody Igg | new test or panel |
| Immunology | GD1A Antibody Igm | new test or panel |
| Immunology | GD1A Antibody Igg | new test or panel |
| Immunology | SLA | new test or panel |
| Immunology | GAD 65 | new test or panel |
| Immunology | TNF Alpha | new test or panel |
| Immunology | Arthritis Profile | new test or panel |
| Immunology | B2GPI | new test or panel |
| Clinical Pathology | Coagulation Profile | new test or panel |
| Clinical Pathology | GSBV | new test or panel |
| Clinical Pathology | Porphyrins Blood | new test or panel |
| Histopathology | Prostate Biopsy | new test or panel |
| Histopathology | Liver Biopsy | new test or panel |
| Histopathology | Colonoscopy | new test or panel |
| Endocrinology | Thyroid Panel | new test or panel |
| Endocrinology | DHEA Sulfate | new test or panel |

Drlogy rows that are artefacts of the nav scrape, ignore: `Microbiology` and `Malaria` under Biochemistry, `acrolimus` (= Tacrolimus; check ours has `TACRO`), `DNPH`, `GSBV`.

## Probable matches the matcher accepted by token subset (spot check these)

These were counted as covered. The ones most likely wrong are listed first; the full list is reproducible from `docs/research/test-directory-names.csv`.

- 24 Hrs. Urine Micro Albumin  ->  URA, URA*
- 24 Hrs. Urine Micro Albumin  Creatinine ratio  ->  MALB
- 24 Hrs Urine Calcium  ->  UCACR, UCACR*
- 24h Creatinine Clearance Test  ->  U24CREAT, U24CREAT*
- 24 Hrs. Urine Uric Acid  ->  RFT*, U24CA, U24CA*
- 24 Hrs Urine for Urea  ->  UUREA, UUREA*
- Sperm abs (ASA)  ->  ASAB
- Ascitic Fluid Routine Examination  ->  FLUID-RE
- Ascitic Fluid C/S  ->  CS-BLOOD, CS-GEN
- Anti Thyroglobulin Abs.  ->  THYAB, THYAB*
- Brucella Antibodies by ELISA  ->  BRUCELLA, BRUCELLA*
- Corrected Calcium  ->  CAPHOS*
- Anti CCP Abs  ->  ANACCP, ANACCP*
- COVID-19 Antibodies (for travellers only)  ->  COVAB
- COVID-19 Antibodies  ->  COVAB
- COVID-19 IgG Antibodies  ->  COVAB
- COVID-19 IgM Antibodies  ->  COVAB
- COVID Spike Protein Antibodies  ->  COVAB
- Epstein-Barr Virus Antibodies IgM  ->  EBV
- Epstein-Barr Virus Antibodies IgG  ->  EBV
- Ear Swab for Culture  ->  CS-SWAB
- Eye Swab for Culture  ->  CS-SWAB
- Fluid Albumin  ->  SAAG*
- Fluid RBC Count  ->  CBC*
- HIV I-II Ag/Abs  ->  HIVC
- Insulinoma-associated-2 autoantibodies  ->  IA2
- Islet cell antibodies  ->  IA2
- IHC Single Antibody  ->  IHC-SINGLE
- IUCD for C/S  ->  CS-BLOOD, CS-GEN
- Mumps Antibodies IgG  ->  MUMPS*
- Mumps Antibodies IgM)  ->  MUMPS, MUMPS*
- Nasal Swab for Culture:  ->  CS-SWAB
- Pseudopancraticcyst Fluid RE  ->  FLUID-RE
- Pleural Fluid Routine Examination  ->  FLUID-RE
- Pleural Fluid C/S  ->  CS-BLOOD, CS-GEN
- Red Blood Cell  ->  OFT
- Synovial Fluid for RE  ->  FLUID-RE
- Synovial Fluid for Culture:  ->  CS-FLUID
- Swab for Culture  ->  CS-SWAB
- Throat Swab for Culture  ->  CS-SWAB
- Tip for C/S  ->  CS-BLOOD, CS-GEN
- 24 Hrs. Urine for VMA  ->  U24VMA*
- Creatinine 24Hr Urine  ->  PCR-SPOT*, U24CREAT*, UCACR*
- Creatinine 24Hr Urine  ->  PCR-SPOT*, U24CREAT*, UCACR*

## Coverage commentary

- Our catalog covers the commonly requested core (CBC, LFT, RFT, lipid, thyroid, hepatitis serology, tumor markers, culture panels) well: about 75% of IDC's 514 names (387) and about 74% of Drlogy's 217 (160) match exactly or probably.
- Biggest systematic gaps versus IDC: (1) **timed / dynamic function tests** (growth hormone stimulation/suppression, short synacthen, dexamethasone suppression, aldosterone-renin supine/upright, OGTT variants, random/post-prandial glucose series); (2) **body-fluid panels** (peritoneal, pleural, synovial: cell count, protein, sugar, amylase, lipase, creatinine, urea, triglycerides) and **24-hour urine analytes** (citrate, copper, magnesium, oxalate, phosphorus, urea, VMA, electrolytes); (3) **extended autoimmune/neuro antibody panels** (cardiolipin, phospholipid, beta-2 glycoprotein, MOG, aquaporin-4, AChR, PLA2R, centromere, gliadin DGP); (4) **named routine bundles** (Chemistry-7/12, BMP, CMP, Pre/Post-dialysis, PIH profile, Pituitary function, Lipid random); (5) **histopathology size-tiers** (Biopsy S/M/L/XL, IHC one/two antibody, processing only); (6) **environmental water tests**.
- Most of group (4) can be done without new tests by adding **packages/profiles** that reference existing test codes (see `packages.php` pattern); only the unusual ones need new parameter definitions.
- Drlogy's index is heavy on rare neuro-immunology (GM1/GD1A/GD1B/GQ1B antibodies, Ribosomal P, SLA) which neither a Pakistani mid-size lab nor IDC's own list requires; skip unless a client asks.