# Reference ranges, batch B (haematology, coagulation, urine) - coverage notes

Data: `database/seeders/Catalog/sourced_ranges_b.php` (37 parameters, 44 bands). Test: `tests/Feature/Catalog/SourcedRangesBTest.php`.
Fetch date 2026-12-20. Every number was read on the cited page in that session. All rows ship `needs_review`, `verified_from_primary_source = false`, source type `textbook`.

## Network access in the build session
- Readable with curl: medlineplus.gov, www.nhs.uk, www.who.int / iris.who.int, www.cdc.gov (redirect only).
- Blocked: www.ncbi.nlm.nih.gov and pmc.ncbi.nlm.nih.gov answer with a Google reCAPTCHA page to scripted clients (no Bookshelf, StatPearls or PMC text could be read); europepmc.org answers 403; www.ebi.ac.uk and eutils.ncbi.nlm.nih.gov are refused by the proxy; WebFetch cannot resolve any of these hosts (curl was used).
- Therefore paediatric CBC tables (CALIPER and similar PMC papers), WHO 6th edition semen limits and other primary tables were NOT read and nothing was shipped from them.

## Shipped (all MedlinePlus Medical Encyclopedia, https://medlineplus.gov/ency/article/NNNNNN.htm)
| Parameter | Band(s) | Article |
|---|---|---|
| Neutrophils, lymphocytes, monocytes % (CBC and DLC) | adult 40-60, 20-40, 2-8 | 003657 |
| Hb | newborn 14-24, infant 9.5-14 g/dL | 003645 |
| Hct | newborn 45-61, infant 32-42 % | 003646 |
| ESR (Westergren) | newborn 0-2; men under 50 y 0-15; women under 50 y 0-20 | 003638 |
| HbA, HbA2, HbF | adult >95, 2-3, 0.8-2; HbF newborn 50-80, over 6 months 1-2 | 003639 |
| Haptoglobin | 41-165 mg/dL | 003634 |
| Absolute eosinophils | below 500 /uL | 003649 |
| FDP | below 10 ug/mL | 003655 |
| Plasma free Hb | up to 30 mg/dL | 003677 |
| Bleeding time | 1-9 min (method not stated) | 003656 |
| PT (patient seconds) | 11-13.5 s, not on warfarin | 003652 |
| aPTT (patient seconds) | 25-35 s | 003653 |
| Factors II, V, VII, VIII, IX, X, XII | 50-200 % of lab control | 003674-003681 |
| 24 h urine volume (5 tests) | 800-2000 mL | 003425 |
| 24 h urine creatinine | 500-2000 mg/24 h | 003610 |
| 24 h citrate | above 320 mg/24 h | 003618 |
| 24 h 5-HIAA | 2-9 mg/24 h | 003612 |
| 24 h copper | 10-30 ug/24 h | 003604 |
| Urine amylase | F 21-447, M 16-491 U/L | 003607 |

Age mapping is ours, not the sources': adult bands start at 18 y (pages give no age); "newborn" = 0-28 d and "infant" = 28 d-1 y (pages give no day counts). PT, aPTT and the factor ranges are reagent/lab dependent (pages say so); the lab must replace them with its own established intervals.

## Refused (reason)
- Adult Hb, RBC, MCV, MCH, MCHC, platelets, WBC: already present as adult bands; MedlinePlus pages disagree with each other (CBC page Hb M 13-18 vs Hemoglobin page 13.8-17.2; MCV 80-100 vs 79-95; MCH 27-32 vs 26/27-33; RBC 4.6-6.2 vs 4.2-5.7). Nothing replaced.
- INR: MedlinePlus 0.8-1.1 vs the existing 0.8-1.2 band; not replaced.
- Paediatric CBC bands beyond newborn/infant Hb and Hct (RBC, MCV, MCH, WBC, differential, absolute counts, platelets): no readable primary table (NCBI/PMC blocked).
- Spot and 24 h urine protein: two MedlinePlus pages disagree (random sample 0-14 mg/dL vs below 10 mg/dL; 24 h 30-150 vs below 100 mg/day).
- ESR "newborn to puberty 3-13": puberty has no age; not shipped.
- CSF RBC (0) and CSF WBC (0-5): the page gives no unit; CSF WBC band already exists.
- WHO haemoglobin anaemia thresholds: decision limits, not normal ranges.
- Protein C / Protein S (60-150 % "inhibition"), antithrombin III (no number on page), G6PD (lab dependent), D-dimer, TT, fibrinogen (exists), MPV, PDW, RDW-SD, PCT, IPF, Ret-He, absolute retic count, CD4: no clear readable source.
- Pleural, ascitic, synovial fluid: MedlinePlus gives no numeric normal ranges; Light's criteria are decision limits.
- Semen immotile / non-progressive %: WHO sets no lower reference limit for them.
- Urine SG (1.005-1.030) and pH (4.6-8.0) already exist (pH existing 4.5-8.0 differs from MedlinePlus 4.6-8.0; left as is). Stool, microbiology colony counts, blood gas FiO2/temperature: no numeric reference interval source.
