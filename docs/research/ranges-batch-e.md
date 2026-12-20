# Reference-range batch E (consensus ranges)

File: `database/seeders/Catalog/sourced_ranges_e.php`. Test: `tests/Feature/Catalog/SourcedRangesETest.php`. Looked up 2026-12-20.

Method: an interval is shipped only when at least two public sources seen in the session (WebSearch result text quoting each page; the publisher hosts were not directly fetchable, WHO fetch was blocked) give the same numbers. Where another source differs, it is named in the citation. Every row is `needs_review`, `verified_from_primary_source=false`, type `textbook` (`who` for the water standard). Note on every row: typical interval; varies by method and population; each lab must verify with its own method/insert. Immunoassay cut-offs add: cut-off varies by kit/manufacturer; use the kit insert.

| Parameter | Band shipped | Agreeing sources | Dissent noted |
|---|---|---|---|
| ASO.ASO IU/mL | below 200 (adult) | U Michigan MLabs; South Tees NHS | Children's MN up to 530 |
| RF.RF IU/mL | below 14 | Labcorp; U Florida Path Labs | Mayo below 15; UK labs 20-30 |
| ANACCP.ANACCP U/mL | below 20 | Mayo Labs; Hospital for Special Surgery | none |
| HBSAGC.HBSAGI S/CO | below 1.0 | Wantai CMIA study (Sci Rep); UW DLMP (ARCHITECT) | Elecsys HBsAg II uses 0.90 |
| CU.CU ug/dL | M 70-140, F 80-155 | ARUP; Davis Lab and Diagnostic Tests | Mayo 73-129 / 77-206 |
| SELEN.SELEN ug/L | 110-165 | Mayo Labs; U Iowa | none |
| VITA.VITA ug/dL | 32.5-78.0 | Mayo Labs; U Michigan (Mayo send-out, weakly independent) | Quest 38-98; Labcorp age bands |
| VITC.VITC mg/dL | 0.4-2.0 | Mayo; U Michigan; Labcorp | none |
| VITB1.VITB1 nmol/L | 70-180 (whole blood) | U Iowa; U Michigan | Labcorp/Rotherham 66.5-200 |
| TRF.TRF mg/dL | 200-360 | Mayo Labs; NBME | U Michigan 168-348; Labcorp sex-specific |
| PARACET.PARACET ug/mL | 10-30 (therapeutic, not toxic limit) | U Michigan; Mayo; Labcorp | Children's MN 10-25 |
| COHB.COHB % | up to 2 (non-smokers) | Davis; Cedars-Sinai | OHSU 0.5-1.5; Mount Sinai below 1.5 |
| CADMIUM.CADMIUM ug/L | below 5 | Labcorp; U Iowa; U Michigan | non-smoker environmental 0.3-1.2 (Labcorp) |
| MERCURY.MERCURY ug/L | up to 10 | ARUP; U Iowa; Mayo | Labcorp 14.9 |
| WATARS.WATARS ug/L | 10 (WHO provisional guideline) | WHO fact sheet; WHO guideline table (NCBI Bookshelf) | none |

## Skipped (sources disagree beyond rounding, or only one source seen)

- Immunoglobulins IgG/IgA/IgM (Mayo 767-1590 vs Quest 600-1640; IgM no match), complement C3 (90-180 vs 88-201) and C4 (20-50 vs 15-45), total IgE (Mayo 214, Uppsala 114, Norwegian 302 kU/L; 100 kU/L is a screening cut-off only), anti-TPO (Mayo 9; other kits 35), anti-Tg (Mayo only), anti-dsDNA (ARUP 24, Mayo 100, Iowa 4), anti-tTG IgA (7, 15, 8 depending on kit).
- Anti-HCV and HIV S/CO below 1.0: the search text did not let me tie the quote to a specific page, so not shipped.
- Vitamin B12 (160-950, 180-914, 200-900, 211-911, 110-1500), folate (>3.0, >4.1, 3.4-24), zinc (Mayo only 60-106 adult), vitamin E (Mayo only), ceruloplasmin (UCSF 20-40, Mayo 19-31 / 20-51, Michigan sex-specific), cholinesterase (Michigan 5320-12920, MedlinePlus 3100-6500, Iowa 2900-7100), salicylate (Mayo below 30, MSD 10-20, WikEM 15-30), digoxin (0.5-2.0 vs 0.5-0.8 vs toxic thresholds 2-3), vitamin B6/K/biotin (no source seen).
- Ethanol, methanol, nicotine, phentermine, cocaine, LC-MS/MS, manganese, fluoride, arsenic (urine), mercury (urine): no usable pair seen or decision limits are legal not clinical.
- Viral loads, BCR-ABL, Ct values: no reference interval by design.
- Neonatal bilirubin (age-in-hours nomogram), 17-OHP, newborn TSH: endocrine and neonatal items belong to batch C or need the nomogram; not attempted here.
