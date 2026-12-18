<?php

require_once __DIR__.'/helpers.php';

$dn = ['Not detected', '!Detected'];
$PCRM = 'Real-time PCR (RT-PCR)';

return [
    T('HCVQ', 'HCV RNA PCR - Quantitative (Viral Load)', 'MOL-VIR', 'PLS', 'EDTA', 72, [
        O('HCVQ-R', 'HCV RNA', ['Not detected', '!Detected', '!Below limit of quantification'], 'Not detected'), N('HCVQ-V', 'HCV Viral Load', 'IU/mL', 0, ['A 0d- 0 15']), N('HCVQ-L', 'HCV Viral Load (log10)', 'log10 IU/mL', 2, []),
    ], ['alias' => ['HCV RNA quantitative', 'HCV viral load', 'Hepatitis C PCR quantitative'], 'method' => 'Real-time RT-PCR, quantitative (IU/mL)', 'out' => false, 'prep' => 'EDTA blood; separate plasma within 6 hours and store at 2-8 C.']),
    T('HCVQL', 'HCV RNA PCR - Qualitative', 'MOL-VIR', 'PLS', 'EDTA', 72, [O('HCVQL-R', 'HCV RNA', $dn, 'Not detected')], ['alias' => ['HCV PCR qualitative', 'HCV RNA qualitative', 'HCV PCR detect'], 'method' => 'Real-time RT-PCR, qualitative (detected / not detected)']),
    T('HCVGT', 'HCV Genotyping', 'MOL-VIR', 'PLS', 'EDTA', 120, [X('HCVGT-R', 'HCV Genotype / Subtype')], ['alias' => ['HCV genotype'], 'out' => true]),
    T('HBVQ', 'HBV DNA PCR - Quantitative (Viral Load)', 'MOL-VIR', 'PLS', 'EDTA', 72, [
        O('HBVQ-R', 'HBV DNA', ['Not detected', '!Detected', '!Below limit of quantification'], 'Not detected'), N('HBVQ-V', 'HBV Viral Load', 'IU/mL', 0, ['A 0d- 0 20']), N('HBVQ-L', 'HBV Viral Load (log10)', 'log10 IU/mL', 2, []),
    ], ['alias' => ['HBV DNA quantitative', 'HBV viral load', 'HBV PCR quantitative'], 'method' => 'Real-time PCR, quantitative (IU/mL)']),
    T('HBVQL', 'HBV DNA PCR - Qualitative', 'MOL-VIR', 'PLS', 'EDTA', 72, [O('HBVQL-R', 'HBV DNA', $dn, 'Not detected')], ['alias' => ['HBV PCR qualitative', 'HBV DNA qualitative'], 'method' => 'Real-time PCR, qualitative (detected / not detected)']),
    T('HIVQ', 'HIV-1 RNA PCR - Quantitative (Viral Load)', 'MOL-VIR', 'PLS', 'EDTA', 96, [O('HIVQ-R', 'HIV-1 RNA', ['Not detected', '!Detected', '!Below limit of quantification'], 'Not detected'), N('HIVQ-V', 'HIV-1 Viral Load', 'copies/mL', 0, ['A 0d- 0 20'])], ['alias' => ['HIV viral load', 'HIV RNA', 'HIV PCR quantitative'], 'method' => 'Real-time RT-PCR, quantitative (copies/mL)', 'out' => true]),
    T('HIVDNA', 'HIV-1 DNA PCR (Early Infant Diagnosis)', 'MOL-VIR', 'WB', 'EDTA', 120, [O('HIVDNA-R', 'HIV-1 DNA (Proviral)', $dn, 'Not detected')], ['alias' => ['HIV DNA PCR', 'EID', 'Infant HIV PCR'], 'out' => true]),
    T('COVPCR', 'COVID-19 (SARS-CoV-2) RT-PCR', 'MOL-VIR', 'NPS', 'VTM', 24, [O('COV-R', 'SARS-CoV-2 RNA', $dn, 'Not detected'), N('COV-CT', 'Ct Value (target gene)', null, 1, [])], ['alias' => ['Covid PCR', 'Coronavirus PCR', 'SARS-CoV-2 PCR', 'Covid test', 'Corona test'], 'method' => $PCRM, 'prep' => 'Nasopharyngeal +/- oropharyngeal swab in viral transport medium; transport at 2-8 C.']),
    T('RESPPANEL', 'Respiratory Pathogen Multiplex PCR Panel', 'MOL-VIR', 'NPS', 'VTM', 48, [X('RP-RES', 'Detected Pathogens (Influenza A/B, RSV, Adenovirus, etc.)')], ['alias' => ['Respiratory panel', 'Flu PCR', 'Influenza PCR'], 'method' => 'Multiplex PCR', 'out' => true]),
    T('CMVQ', 'CMV DNA PCR - Quantitative', 'MOL-VIR', 'PLS', 'EDTA', 96, [O('CMVQ-R', 'CMV DNA', ['Not detected', '!Detected', '!Below limit of quantification'], 'Not detected'), N('CMVQ-V', 'CMV Viral Load', 'IU/mL', 0, ['A 0d- 0 137'])], ['alias' => ['CMV PCR', 'CMV viral load'], 'method' => $PCRM, 'out' => true]),
    T('EBVQ', 'EBV DNA PCR - Quantitative', 'MOL-VIR', 'PLS', 'EDTA', 96, [O('EBVQ-R', 'EBV DNA', $dn, 'Not detected'), N('EBVQ-V', 'EBV Viral Load', 'IU/mL', 0, [])], ['alias' => ['EBV PCR'], 'out' => true]),
    T('HSVPCR', 'HSV 1 / 2 DNA PCR', 'MOL-VIR', 'SWB', 'VTM', 72, [O('HSVPCR-R', 'HSV DNA', $dn, 'Not detected')], ['out' => true]),
    T('DENPCR', 'Dengue RT-PCR (Serotyping)', 'MOL-VIR', 'SER', 'SST', 72, [O('DENPCR-R', 'Dengue RNA', $dn, 'Not detected'), X('DENPCR-S', 'Serotype')], ['out' => true]),
    T('HPVDNA', 'HPV DNA (High-Risk Genotyping)', 'MOL-VIR', 'CYT', 'SCN', 120, [O('HPV-R', 'High-Risk HPV DNA', $dn, 'Not detected'), X('HPV-G', 'Genotypes (16 / 18 / other hrHPV)')], ['sex' => 'female', 'alias' => ['HPV PCR', 'HPV test'], 'out' => true]),
    T('CTNG', 'Chlamydia trachomatis / Neisseria gonorrhoeae PCR', 'MOL-VIR', 'SWB', 'SWT', 72, [O('CT-R', 'Chlamydia trachomatis DNA', $dn, 'Not detected'), O('NG-R', 'Neisseria gonorrhoeae DNA', $dn, 'Not detected')], ['alias' => ['CT NG PCR', 'Chlamydia PCR', 'Gonorrhoea PCR'], 'out' => true]),
    T('HCVRESIST', 'HCV Drug Resistance Testing (Genotypic)', 'MOL-VIR', 'PLS', 'EDTA', 240, [X('RES-R', 'Resistance Mutations')], ['out' => true]),

    T('GXP', 'TB GeneXpert MTB/RIF (Ultra)', 'MOL-TB', 'SPT', 'SPC', 6, [
        O('GXP-MTB', 'M. tuberculosis DNA', ['Not detected', '!Detected - very low', '!Detected - low', '!Detected - medium', '!Detected - high', '!Trace', '!Invalid'], 'Not detected'),
        O('GXP-RIF', 'Rifampicin Resistance', ['Not detected', '!Detected', '!Indeterminate', 'Not applicable'], 'Not detected'),
    ], ['alias' => ['GeneXpert', 'Xpert MTB RIF', 'TB PCR', 'MTB RIF', 'TB rapid molecular test'], 'method' => 'Cartridge-based nucleic acid amplification (CBNAAT)']),
    T('TBPCR', 'TB PCR (Non-sputum: Pus / Fluid / Tissue / CSF)', 'MOL-TB', 'FLD', 'SCN', 72, [O('TBPCR-R', 'M. tuberculosis DNA', $dn, 'Not detected')], ['alias' => ['TB PCR fluid', 'Extrapulmonary TB PCR'], 'method' => $PCRM]),
    T('MTBLPA', 'MTB Line Probe Assay (INH / RIF Resistance)', 'MOL-TB', 'SPT', 'SPC', 168, [X('LPA-R', 'Rifampicin / Isoniazid Resistance Result')], ['out' => true]),

    T('BCRABL', 'BCR-ABL1 (p210) Quantitative RT-PCR', 'MOL-ONC', 'WB', 'EDTA', 120, [
        O('BCR-R', 'BCR-ABL1 Transcript', ['Not detected', '!Detected']), N('BCR-IS', 'BCR-ABL1 (IS)', '%', 4, []), X('BCR-COM', 'Comment / Molecular Response'),
    ], ['alias' => ['BCR ABL', 'Philadelphia chromosome PCR', 'CML PCR', 'BCR-ABL quantitative'], 'method' => $PCRM, 'out' => false, 'prep' => 'EDTA blood within 24 h; do not refrigerate frozen.']),
    T('BCRQL', 'BCR-ABL1 Qualitative (p190 / p210)', 'MOL-ONC', 'WB', 'EDTA', 120, [O('BCRQL-R', 'BCR-ABL1', $dn, 'Not detected'), X('BCRQL-T', 'Transcript Type')], ['alias' => ['BCR ABL qualitative'], 'method' => 'RT-PCR']),
    T('JAK2', 'JAK2 V617F Mutation', 'MOL-ONC', 'WB', 'EDTA', 120, [O('JAK2-R', 'JAK2 V617F', $dn, 'Not detected'), X('JAK2-AF', 'Allele Burden (%)')], ['alias' => ['JAK2', 'Polycythemia vera mutation', 'MPN mutation'], 'method' => 'Allele-specific PCR / qPCR']),
    T('CALR', 'CALR / MPL Mutations', 'MOL-ONC', 'WB', 'EDTA', 168, [X('CALR-R', 'CALR Result'), X('MPL-R', 'MPL Result')], ['out' => true]),
    T('FLT3', 'FLT3 / NPM1 Mutation (AML)', 'MOL-ONC', 'WB', 'EDTA', 168, [X('FLT3-R', 'FLT3-ITD / TKD'), X('NPM1-R', 'NPM1')], ['out' => true]),
    T('PMLRARA', 'PML-RARA t(15;17) RT-PCR', 'MOL-ONC', 'WB', 'EDTA', 96, [O('PML-R', 'PML-RARA', $dn, 'Not detected'), X('PML-T', 'Isoform')], ['out' => true, 'alias' => ['APML', 'APL PCR']]),
    T('CYTOGEN', 'Karyotyping (Cytogenetics, Blood / Marrow)', 'MOL-ONC', 'WB', 'HEP', 336, [X('KT-RES', 'Karyotype (ISCN)'), X('KT-INT', 'Interpretation')], ['out' => true, 'alias' => ['Karyotype', 'Chromosome analysis'], 'prep' => 'Sodium heparin tube (green), never EDTA; keep at room temperature.']),
    T('EGFRMUT', 'EGFR Mutation (Lung Carcinoma, Tissue)', 'MOL-ONC', 'TIS', 'FOR', 168, [X('EGFR-R', 'EGFR Mutation Result')], ['out' => true]),
    T('KRAS', 'KRAS / NRAS / BRAF Mutation (Colorectal)', 'MOL-ONC', 'TIS', 'FOR', 168, [X('KRAS-R', 'KRAS'), X('NRAS-R', 'NRAS'), X('BRAF-R', 'BRAF')], ['out' => true]),
    T('BRCA', 'BRCA1 / BRCA2 Mutation Analysis', 'MOL-ONC', 'WB', 'EDTA', 672, [X('BRCA-R', 'Variants Detected'), X('BRCA-I', 'Interpretation')], ['out' => true]),
    T('HLAB27', 'HLA-B27 (Flow Cytometry / PCR)', 'MOL-ONC', 'WB', 'EDTA', 72, [O('HLAB27-R', 'HLA-B27', ['Negative', '!Positive'], 'Negative')], ['alias' => ['HLA B27', 'Ankylosing spondylitis marker'], 'method' => 'Flow cytometry / PCR-SSP']),
    T('HLATYPE', 'HLA Typing (Class I & II, High Resolution)', 'MOL-ONC', 'WB', 'EDTA', 336, [X('HLA-R', 'HLA Alleles')], ['out' => true, 'alias' => ['HLA matching', 'Transplant typing']]),
    T('HLADQ', 'HLA-DQ2 / DQ8 (Celiac)', 'MOL-ONC', 'WB', 'EDTA', 168, [O('DQ2', 'HLA-DQ2', ['Negative', '!Positive']), O('DQ8', 'HLA-DQ8', ['Negative', '!Positive'])], ['out' => true]),
    T('MTHFR', 'MTHFR Gene Mutation (C677T / A1298C)', 'MOL-ONC', 'WB', 'EDTA', 168, [X('MTHFR-R', 'Genotype')], ['out' => true, 'prep' => 'Not recommended for the routine thrombophilia or recurrent-pregnancy-loss work-up (ACMG 2013, ACOG): the common variants have little clinical utility. Order only on a specialist\'s request.']),
    T('FVL', 'Factor V Leiden / Prothrombin G20210A', 'MOL-ONC', 'WB', 'EDTA', 168, [X('FVL-R', 'Factor V Leiden'), X('PT20210-R', 'Prothrombin G20210A')], ['out' => true]),
    T('THALMUT', 'Beta-Thalassemia Mutation Analysis (ARMS-PCR)', 'MOL-ONC', 'WB', 'EDTA', 240, [X('THAL-R', 'Mutations Detected')], ['out' => true, 'alias' => ['Thalassemia mutation', 'Beta thal DNA'], 'prep' => 'Peripheral blood only (EDTA). A prenatal (CVS / amniotic fluid) sample needs a different specimen and maternal-contamination exclusion: order PNDKFM.']),
    T('FRAGILEX', 'Fragile X (FMR1) Analysis', 'MOL-ONC', 'WB', 'EDTA', 504, [X('FX-R', 'CGG Repeats / Methylation')], ['out' => true]),
    T('Y-MICRO', 'Y-Chromosome Microdeletion (AZF)', 'MOL-ONC', 'WB', 'EDTA', 336, [X('YM-R', 'AZFa / AZFb / AZFc')], ['sex' => 'male', 'out' => true]),
    T('PATERN', 'DNA Paternity / Relationship Testing', 'MOL-ONC', 'WB', 'EDTA', 336, [X('PAT-R', 'Probability of Relationship')], ['out' => true, 'prep' => 'Consent and chain-of-custody documentation required.']),
];
