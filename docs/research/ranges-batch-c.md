# Reference ranges, batch C (chemistry, endocrinology, tumour and cardiac markers)

Data: `database/seeders/Catalog/sourced_ranges_c.php`. Test: `tests/Feature/Catalog/SourcedRangesCTest.php`. Looked up 2026-12-20.

Method: consensus. A range ships only when at least two public sources from different publishers give the same adult interval (equal or within rounding). Evidence is WebSearch result text quoting each publisher; the publisher hosts were not directly fetchable, so tables were not read on the original page. Every band is `needs_review`, not verified, type `textbook`, no critical limits. No competitor-lab ranges used.

## Shipped (17 bands, 10 analytes, 17 keys)

| Key(s) | Band | Unit | Sources |
|---|---|---|---|
| OGTT-INS.OGI-G0 | fasting glucose 70-99 (ADA normal below 100; 70 = ADA hypoglycaemia threshold) | mg/dL | PMC glucose criteria table, Healthline. WHO IFG starts at 110: noted |
| OGTT-INS.OGI-G120 | 2 h OGTT up to 140 | mg/dL | Labcorp ADA summary, PMC WHO/ADA table |
| TFT.T4, T4.T4 | total T4 5-12 | ug/dL | UCLA Health, NCBI Bookshelf NBK249 |
| TSH.TSH, TFT.TSH, TFT-FREE.TSH, PCOS.TSH, FERTW.TSH | 0.3-4.2 | uIU/mL | Mayo Clinic Labs (0.3-4.2), Gloucestershire NHS (0.27-4.2) |
| B12.B12 | 180-914 | pg/mL | Mayo, Gloucestershire NHS |
| FOLATE.FOLATE | at least 4.0 | ng/mL | Mayo, Gloucestershire NHS |
| CEA.CEA, TM-FEM.CEA, TM-MALE.CEA | non-smoker up to 3.0 | ng/mL | Mayo sample report, U Michigan Labs |
| CA199.CA199 | below 35 | U/mL | Mayo (35), LHSC Ontario (34) |
| ACE.ACE | 16-85 | U/L | Mayo, Oxford University Hospitals |
| LIPID.VLDL | up to 30 | mg/dL | MedlinePlus, Cleveland Clinic |

Immunoassays (T4, TSH, B12, folate, CEA, CA 19-9) carry "varies by manufacturer; replace with your insert".

## Skipped, and why

- Sources disagree beyond rounding: ALT (4-36 vs M 0-50/F 0-35 vs M 45/F 34), AST, ALP (44-147 vs 40-129), GGT (5-40 vs M 8-60/F 6-46), LDH (125-220 vs 105-333 vs 140-280), CK (Michigan, OHSU, UK, NHANES differ), lipase, amylase, total protein/globulin/A:G, urea (consumer sites only, 15-40 vs 15-45), PTH (10-55 vs 10-65), prolactin, total testosterone, free T4 (0.7-1.9, 0.8-1.8, 0.7-1.5), FT3, total T3 (80-200 vs 80-220 vs 60-180), cortisol (Mayo 7-25 vs NLM 5-25), AFP (5-15), CA 15-3 (25 vs 31), calcitonin, zinc (60-106 vs 60-120), ceruloplasmin, ferritin-style sex bands, PSA (4.0 vs age-specific; NCI says no single threshold), fructosamine, beta-hydroxybutyrate, anion gap, CRP, procalcitonin.
- Only one source seen, or setting-dependent decision limits not attributable to two named publishers: BNP, NT-proBNP, troponin (99th percentile is assay specific), CK-MB, myoglobin, homocysteine, beta-2 microglobulin, cystatin C, apoA1/apoB, Lp(a), transferrin, A1AT, estradiol/progesterone/LH/FSH cycle phases (assay specific; only a single multicentre study text), IGF-1, DHEA-S, SHBG, AMH, insulin, C-peptide, HOMA-IR.
- Not numeric normals: random/timed glucose, GTT 100 g (Carpenter-Coustan values not seen in two sources), calculators (APRI, FIB-4, eGFR), pregnancy and stimulation/suppression test points.
- Serum copper: two sources agree (Iowa, Mayo: M 73-129, F 77-206 ug/dL) but CU.CU is shipped by batch E.

Search-text caveat: MedlinePlus, UCSF, Mount Sinai and UF Health reuse the same NLM text, so they were not counted as independent; this is why ALT/AST/GGT/LDH/cortisol/PTH (NLM text only, contradicted elsewhere) were skipped.
