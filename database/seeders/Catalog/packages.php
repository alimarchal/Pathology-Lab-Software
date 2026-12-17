<?php

// [code, name, description, [test codes]] - prices intentionally absent (set via price lists).
return [
    ['PKG-BASIC', 'Basic Health Package', 'Entry-level health check', ['CBC', 'ESR', 'FBS', 'LFT', 'RFT', 'LIPID', 'URE']],
    ['PKG-EXEC', 'Executive Health Package', 'Comprehensive annual check-up', ['CBC', 'ESR', 'FBS', 'HBA1C', 'LIPID', 'LFT', 'RFT', 'ELEC', 'URE', 'TSH', 'VITD', 'B12', 'FERR', 'HBSAG', 'ANTIHCV', 'CRPQ', 'STRE']],
    ['PKG-DIAB', 'Diabetes Package', 'Diabetes monitoring and complication screen', ['FBS', 'PPBS', 'HBA1C', 'LIPID', 'RFT', 'LFT', 'URE', 'MALB', 'INSF']],
    ['PKG-CARD', 'Cardiac Risk Package', 'Cardiovascular risk assessment', ['CBC', 'FBS', 'LIPID', 'CARDIAC', 'HSCRP', 'HCY', 'LPA', 'RFT', 'ELEC']],
    ['PKG-THY', 'Thyroid Package', 'Thyroid function with autoimmunity', ['TFT-FREE', 'ATPO']],
    ['PKG-LIVER', 'Liver Package', 'Liver function and viral hepatitis screen', ['LFT', 'GGT', 'PT', 'HBSAG', 'ANTIHCV', 'AFP', 'CBC']],
    ['PKG-KIDNEY', 'Kidney Package', 'Renal function and urine screen', ['RFT', 'EGFR', 'URE', 'MALB', 'CAPHOS', 'CBC']],
    ['PKG-PREMAR', 'Pre-Marital Package', 'Pre-marital screening', ['BG', 'CBC', 'HBEP', 'HBSAG', 'ANTIHCV', 'HIV', 'VDRL', 'G6PD', 'URE']],
    ['PKG-ANTE', 'Antenatal Package', 'First-visit antenatal screening', ['CBC', 'BG', 'FBS', 'URE', 'HBSAG', 'ANTIHCV', 'HIV', 'VDRL', 'RUBELLA', 'TSH', 'FERR', 'VITD']],
    ['PKG-FEVER', 'Fever Package', 'Acute febrile illness work-up', ['CBC', 'ESR', 'CRPQ', 'MPICT', 'WIDAL', 'TYPHIDOT', 'DENGUEC', 'LFT', 'URE', 'CS-URINE']],
    ['PKG-ARTH', 'Arthritis Package', 'Rheumatology screen', ['CBC', 'ESR', 'CRPQ', 'RF', 'ANACCP', 'ASO', 'URIC', 'ANA', 'CAPHOS', 'VITD']],
    ['PKG-WOMEN', 'Women\'s Wellness Package', 'Annual women\'s health check', ['CBC', 'FBS', 'HBA1C', 'LIPID', 'LFT', 'RFT', 'TSH', 'VITD', 'B12', 'FERR', 'CA153', 'URE']],
    ['PKG-MEN', 'Men\'s Wellness Package', 'Annual men\'s health check', ['CBC', 'FBS', 'HBA1C', 'LIPID', 'LFT', 'RFT', 'TSH', 'VITD', 'B12', 'PSA', 'TESTO', 'URE']],
    ['PKG-ANAEMIA', 'Anaemia Package', 'Anaemia classification and cause', ['CBC', 'RETIC', 'PBF', 'IRON', 'FERR', 'B12', 'FOLATE', 'HBEP']],
    ['PKG-PREOP', 'Pre-Operative Package', 'Routine pre-surgical screen', ['CBC', 'BG', 'PT', 'APTT', 'RFT', 'FBS', 'HBSAG', 'ANTIHCV', 'HIV', 'URE']],
    ['PKG-BONE', 'Bone Health Package', 'Bone and mineral metabolism', ['CAPHOS', 'VITD', 'PTH', 'ALP', 'B12']],
    ['PKG-STD', 'STD / Sexual Health Screen', 'Common sexually transmitted infections', ['HIV', 'HBSAG', 'ANTIHCV', 'VDRL', 'TPHA', 'CTNG']],
    ['PKG-HEPB', 'Hepatitis Screening Package', 'HBV/HCV/HAV screen', ['HBSAG', 'ANTIHCV', 'HAVIGM', 'LFT']],
    ['PKG-PCOS', 'PCOS Package', 'Women\'s hormonal and metabolic profile', ['PCOS', 'HBA1C', 'LIPID', 'VITD']],
    ['PKG-COUPLE', 'Infertility Couple Package', 'Basic infertility evaluation (couple)', ['FERTW', 'FERTM', 'SEMEN', 'AMH', 'TSH']],
];
