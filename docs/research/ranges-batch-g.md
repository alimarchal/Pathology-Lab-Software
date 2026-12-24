# Reference ranges, batch G (haematology, coagulation, urine, fluids, gases) - coverage notes

Fetch date 2026-12-20. Result: nothing shipped (`sourced_ranges_g.php` is empty by design); the two-source consensus rule was not met for any gap.

## Hosts
- Readable with curl: medlineplus.gov, emedicine.medscape.com, my.clevelandclinic.org (some URLs 404), www.testing.com (little numeric content), www.nhs.uk, msdmanuals.com / merckmanuals.com (readable, but the current MSD page holds no value tables, it links to ABIM).
- Blocked: www.mayocliniclabs.com (403), www.cdc.gov root (403). NCBI, WHO and UCSF were not reached in the time budget (UCSF URL guessed wrong, 404).

## Why nothing shipped (only one readable source, or sources disagree)
- Paediatric Hb / Hct 1-18 y: Medscape (separate Hb and Hct pages) only; MedlinePlus covers newborn/infant only. MCV, MCH, MCHC newborn: Medscape only.
- MPV 7-9 fL: Cleveland Clinic only (MedlinePlus MPV page prints no interval). PDW, plateletcrit: no readable source.
- Thrombin time: Medscape prints 17-23 s on one page and 15-19 s in search text; no second source.
- Antithrombin: Medscape 80-130 % and 80-120 % on the same page. Protein S: MedlinePlus 60-150 % only.
- Venous gas pH 7.31-7.41, pCO2 40-50 mmHg, pO2 40-50: Medscape only. ABG pCO2 and pH: MedlinePlus 38-42 / 7.38-7.42 vs Medscape 35-45 / 7.35-7.45 (existing bands kept).
- Reticulocytes: Medscape 0.5-2 % vs MedlinePlus 0.77-2.26 %. Adult CBC: Cleveland Clinic and Medscape disagree with MedlinePlus; adult numeric bands already exist and a sourced band overlapping a numeric one makes the seeder throw.
- Semen: existing bands already match the WHO 6th edition lower reference limits.
- Urine routine, stool, pleural/ascitic/synovial fluid: no numeric reference interval read this session.

Gaps still text-only in the catalogue (best next targets): CBC paediatric RBC/MCV/MCH/WBC/differential, MPV, PDW, TT, VWF, protein S, VBG, INR newborn, urine/CSF paediatric.
