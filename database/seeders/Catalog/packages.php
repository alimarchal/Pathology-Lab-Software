<?php

// [code, name, description, [test codes]] - prices intentionally absent (set via price lists).
return [
    ['PKG-BASIC', 'Basic Health Package', 'Entry-level health check', ['CBC', 'ESR', 'FBS', 'LFT', 'RFT', 'LIPID', 'URE']],
    ['PKG-EXEC', 'Executive Health Package', 'Comprehensive annual check-up', ['CBC', 'ESR', 'FBS', 'HBA1C', 'LIPID', 'LFT', 'RFT', 'URE', 'TSH', 'VITD', 'B12', 'FERR', 'HBSAG', 'ANTIHCV', 'CRPQ', 'STRE']],
    ['PKG-DIAB', 'Diabetes Package', 'Diabetes monitoring and complication screen', ['FBS', 'PPBS', 'HBA1C', 'LIPID', 'RFT', 'LFT', 'URE', 'MALB', 'INSF']],
    ['PKG-CARD', 'Cardiac Risk Package', 'Cardiovascular risk assessment', ['CBC', 'FBS', 'LIPID', 'CARDIAC', 'HSCRP', 'HCY', 'LPA', 'RFT']],
    ['PKG-THY', 'Thyroid Package', 'Thyroid function with autoimmunity', ['TFT-FREE', 'ATPO']],
    ['PKG-LIVER', 'Liver Package', 'Liver function and viral hepatitis screen', ['LFT', 'PT', 'HBSAG', 'ANTIHCV', 'AFP', 'CBC']],
    ['PKG-KIDNEY', 'Kidney Package', 'Renal function and urine screen', ['RFT', 'EGFR', 'URE', 'MALB', 'CAPHOS', 'CBC']],
    ['PKG-PREMAR', 'Pre-Marital Package', 'Pre-marital screening', ['BG', 'CBC', 'HBEP', 'FERR', 'HBSAG', 'ANTIHCV', 'HIV', 'VDRL', 'G6PD', 'URE']],
    ['PKG-ANTE', 'Antenatal Package', 'First-visit antenatal screening', ['CBC', 'BG', 'FBS', 'URE', 'CS-URINE', 'HBSAG', 'ANTIHCV', 'HIV', 'VDRL', 'RUBGQ', 'TSH', 'FERR', 'VITD']],
    ['PKG-FEVER', 'Fever Package', 'Acute febrile illness work-up', ['CBC', 'ESR', 'CRPQ', 'MPICT', 'MP', 'WIDAL', 'CS-BLOOD', 'DENGUEC', 'LFT', 'URE', 'CS-URINE']],
    ['PKG-ARTH', 'Arthritis Package', 'Rheumatology screen', ['CBC', 'ESR', 'CRPQ', 'RF', 'ANACCP', 'ASO', 'URIC', 'ANA', 'CAPHOS', 'VITD']],
    ['PKG-WOMEN', 'Women\'s Wellness Package', 'Annual women\'s health check', ['CBC', 'FBS', 'HBA1C', 'LIPID', 'LFT', 'RFT', 'TSH', 'VITD', 'B12', 'FERR', 'URE']],
    ['PKG-MEN', 'Men\'s Wellness Package', 'Annual men\'s health check', ['CBC', 'FBS', 'HBA1C', 'LIPID', 'LFT', 'RFT', 'TSH', 'VITD', 'B12', 'PSA', 'TESTO', 'URE']],
    ['PKG-ANAEMIA', 'Anaemia Package', 'Anaemia classification and cause', ['CBC', 'RETIC', 'PBF', 'IRON', 'FERR', 'B12', 'FOLATE', 'HBEP']],
    ['PKG-PREOP', 'Pre-Operative Package', 'Routine pre-surgical screen', ['CBC', 'BG', 'PT', 'APTT', 'RFT', 'FBS', 'HBSAG', 'ANTIHCV', 'HIV', 'URE']],
    ['PKG-BONE', 'Bone Health Package', 'Bone and mineral metabolism', ['CAPHOS', 'VITD', 'PTH']],
    ['PKG-STD', 'STD / Sexual Health Screen', 'Common sexually transmitted infections', ['HIV', 'HBSAG', 'ANTIHCV', 'VDRL', 'TPHA', 'CTNG']],
    ['PKG-HEPSCR', 'Viral Hepatitis Screening Package (HBsAg, Anti-HCV, HAV IgM, LFT)', 'Hepatitis B, C and A screen with liver function', ['HBSAG', 'ANTIHCV', 'HAVIGM', 'LFT']],
    ['PKG-PCOS', 'PCOS Package', 'Women\'s hormonal and metabolic profile', ['PCOS', 'HBA1C', 'LIPID', 'VITD']],
    ['PKG-NEOJ', 'Neonatal Jaundice Profile', 'Hour-specific bilirubin with haemolysis work-up', ['NBIL', 'HB', 'RETIC', 'DCT', 'BG']],
    ['PKG-THROMBO', 'Thrombophilia Screen', 'Inherited and acquired thrombophilia screen', ['PROTC', 'PROTS', 'ATIII', 'LA', 'APLAB', 'FVL', 'HCY']],
    ['PKG-COUPLE', 'Infertility Couple Package', 'Basic infertility evaluation (couple)', ['FERTW', 'FERTM', 'SEMEN', 'AMH']],
];
