# Reference-range batch F (consensus ranges, direct page reads)

File: `database/seeders/Catalog/sourced_ranges_f.php`. Test: `tests/Feature/Catalog/SourcedRangesFTest.php`. Looked up 2026-12-20.

Method: two independent public pages, both read directly (curl through the proxy, text parsed) in this session, must print the same numbers. Every row is `needs_review`, `verified_from_primary_source=false`, type `textbook`, with the note that the interval is typical, varies by method and population, and each lab must verify with its own method/insert.

Host access: MedlinePlus (ency articles) and Cleveland Clinic per-test pages were readable. Mayo Clinic Laboratories returned 403 (Akamai Access Denied), NCBI returned a reCAPTCHA page (skipped), Testing.com and UCSF read fine but give no numbers (Testing.com) or copy MedlinePlus text (UCSF, so not independent). MSD Manual's reference-range page now holds only panel and drug-monitoring tables (no routine chemistry table). ABIM and NBME PDFs are not on the allowed list (proxy 403).

| Parameter | Band shipped | Agreeing sources |
|---|---|---|
| LIP.LIP U/L | adult 0-160 | MedlinePlus lipase; Cleveland Clinic lipase |
| AST.AST U/L | adult 8-33 | MedlinePlus AST/CMP; Cleveland Clinic AST (UCSF copies MedlinePlus) |
| FERTM.PRL ng/mL | M below 20; F (non-pregnant) below 25 | MedlinePlus; Cleveland Clinic |
| FERTM.FSH mIU/mL | M 1.5-12.4 | MedlinePlus; Cleveland Clinic |

## Read but skipped (sources disagree beyond rounding or only one source)

- Amylase (MedlinePlus 40-140; Cleveland Clinic 30-110 and 23-85), ALT (4-36 vs 7-56 vs 0-45), ALP (40-129 and 20-130 within MedlinePlus; CC 44-147 or 30-120), GGT (5-40 vs below 50), total protein (6.5-8.1 vs 6.3-8.0), albumin (3.4-5.4 vs 3.9-4.9 and 3.5-5.5), CK (CC 30-220; MedlinePlus only in mcg/L), LDH (MedlinePlus 125-220 only).
- Free T4 (0.8-1.9 vs 0.9-1.7 and 0.7-2.1), total T3 (78-158 vs 79-165), free T3 (MedlinePlus 3.2-6.8 pmol/L, about 2.1-4.4 pg/mL, vs CC 2.3-4.1), PTH (10-65 vs 15-65), cortisol 8 am (5-25 vs 10-20), LH men (1.8-8.6 vs 1.42-15.4), testosterone (different age bands), estradiol (post-menopause 0-30 vs 2-21).
- C3 (88-201) and C4 (15-45), IgG/IgA/IgM, ceruloplasmin 20-40, ACTH, calcitonin, gastrin, growth hormone, erythropoietin, DHEA-S, uric acid, digoxin: one readable source only, or the earlier batches already recorded a conflicting second source.
- CRP: MedlinePlus below 0.3 mg/dL and Cleveland Clinic below 3 mg/L are the same limit, but mg/dL to mg/L needs a conversion factor that is not in the catalog, so not shipped.
- FSH and LH in women, prolactin in pregnancy: defined by menstrual or menopausal status, not age; the range structure cannot hold them.
- BNP, CA 125, troponin, PSA: one readable source, or assay- and age-specific.
