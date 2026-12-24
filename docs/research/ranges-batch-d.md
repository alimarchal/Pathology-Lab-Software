# Consensus ranges, batch D (haematology, coagulation, urine, body fluids)

File: `database/seeders/Catalog/sourced_ranges_d.php`. Looked up 2026-12-20. Only WebSearch was usable; the publisher pages were not fetchable, so each number is the text WebSearch quoted from the page. Every row is `needs_review`, unverified, source_type `textbook`.

## Shipped (2 or more agreeing sources)
| Key | Interval | Sources |
|---|---|---|
| CBC.RDWSD | 39-46 fL, adults | Cleveland Clinic J Med RDW review; Rupa Health; encyclopedia.pub. Outlier 40-55 (labce.com) ignored |
| DDIMER.DDIMER | below 500 ng/mL FEU (0.5 ug/mL FEU) | OHSU; University of Washington |
| PROTC.PROTC | 70-140 % | York NHS; Empendium (McMaster). ARUP 83-168 is method specific |
| FXI.FXI | 50-150 % | Michigan Medicine; University of Washington (Mayo 55-150, Labcorp 60-150) |
| CSF-LAC.CSF-LAC | 1.1-2.4 mmol/L, 19 y and over | Gloucestershire NHS; UH Birmingham NHS (Sussex 1.0-2.1 differs) |
| U24ACR.U24A-A | below 30 mg/24 h | Mayo Clinic Laboratories; Labcorp |

## Skipped (sources disagree or only one found)
- Paediatric CBC (Hb, Hct, RBC, MCV, MCH, WBC, differential): Derby/Burton NHS (1 y, 2-6 y, 6-12 y), Mayo (3-5, 6-8, 9-10 y...) and others use different age boundaries and numbers.
- MPV, PDW, plateletcrit: 7.7-10.5, about 8-12, analyser specific; PDW fL vs %.
- Thrombin time: 15.4-19.4 (South Tees), 13.0-17.7 (Rochester), 10.3-16.6 (OHSU), 15.8-24.9 (Mayo).
- Absolute reticulocytes: 25-125 (UW) vs 30.4-110.9 (Mayo). Ret-He: 30.0-37.6 (Mayo), 29-38 (OHSU), 29.3-35.4 (Sysmex).
- G6PD quantitative: ARUP 9.6-16.3 only, assay specific. Protein S free: 75-145/55-125 (York) vs 74-147/55-123 (ARUP) vs 67-139/60-114 (Empendium); not shipped.
- Antithrombin (Mayo only), VWF Ag/RCo (Mayo 55-200, Michigan 50-150, South Tees 40-150), CD4 absolute and CD4/CD8 (population studies only).
- HbS/HbC/HbD/HbE normal ("absent"): UCSF only; no numeric limit.
- 24 h urine oxalate (Mayo and its Children's Minnesota copy only), magnesium (51-269, 50-200, 24-255), phosphate (400-1300, 400-1200, 226-1797), urea (5-22, 6-17, 10-15), free cortisol (Mayo only), porphobilinogen (units differ).
- CSF albumin, LDH, pH: sources conflict or one low-quality source.
- Control plasmas (PT/aPTT control), PFA closure times, LA/dRVVT, mixing studies: laboratory/reagent specific.
- Semen immotile / non-progressive: WHO 6th ed. gives no lower reference limit for them. Body-fluid chemistry (pleural, ascitic, synovial): interpretive cut-offs only, no normal interval; SAAG is a diagnostic threshold, not shipped.
