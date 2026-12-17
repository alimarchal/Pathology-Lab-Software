<?php

require_once __DIR__.'/helpers.php';

$biop = fn () => [X('H-CLIN', 'Clinical History / Indication'), X('H-SITE', 'Specimen / Site'), X('H-GROSS', 'Gross Description'), X('H-MICRO', 'Microscopic Description'), X('H-DX', 'Diagnosis'), X('H-COM', 'Comments / Synoptic Data')];
$cyt = fn () => [X('C-CLIN', 'Clinical History'), X('C-SITE', 'Site / Specimen'), X('C-ADEQ', 'Adequacy'), X('C-DESC', 'Microscopic Description'), X('C-DX', 'Cytological Diagnosis'), X('C-COM', 'Comments')];
$F = 'Place fresh in 10% neutral buffered formalin (volume >= 10x tissue) immediately; label container with patient name and site.';

return [
    T('BX-SMALL', 'Histopathology - Small Biopsy (up to 3 pieces, endoscopic / punch / core)', 'HISTO-BX', 'TIS', 'FOR', 96, $biop(), ['alias' => ['Biopsy small', 'Small biopsy', 'Endoscopic biopsy', 'Skin biopsy', 'Punch biopsy', 'Gastric biopsy', 'Core biopsy'], 'prep' => $F]),
    T('BX-MED', 'Histopathology - Medium Biopsy (excision / lump / lymph node / polyp)', 'HISTO-BX', 'TIS', 'FOR', 120, $biop(), ['alias' => ['Biopsy medium', 'Medium biopsy', 'Lump biopsy', 'Excision biopsy', 'Lymph node biopsy', 'Appendix', 'Gallbladder'], 'prep' => $F]),
    T('BX-LARGE', 'Histopathology - Large Specimen (hysterectomy / mastectomy / colectomy / nephrectomy etc.)', 'HISTO-BX', 'TIS', 'FOR', 168, $biop(), ['alias' => ['Biopsy large', 'Large specimen', 'Hysterectomy', 'Mastectomy', 'Resection specimen', 'Colectomy', 'Gastrectomy'], 'prep' => $F]),
    T('BX-XL', 'Histopathology - Complex Resection (radical / oncologic with margins & nodes)', 'HISTO-BX', 'TIS', 'FOR', 216, $biop(), ['alias' => ['Radical resection', 'Whipple', 'Radical cystectomy', 'Cancer resection', 'Oncologic specimen'], 'prep' => $F]),
    T('BX-PRODUCT', 'Histopathology - Products of Conception / D&C / Endometrial Curettage', 'HISTO-BX', 'TIS', 'FOR', 96, $biop(), ['alias' => ['POC', 'D&C', 'Curettage', 'Endometrial biopsy', 'Abortus'], 'prep' => $F]),
    T('BX-BONE', 'Histopathology - Bone / Decalcified Specimen', 'HISTO-BX', 'TIS', 'FOR', 216, $biop(), ['alias' => ['Bone biopsy', 'Decalcified specimen'], 'prep' => $F]),
    T('FROZEN', 'Frozen Section (Intra-operative Consultation)', 'HISTO-BX', 'TIS', 'SCN', 1, [X('FS-SITE', 'Specimen / Site'), X('FS-DX', 'Frozen Section Diagnosis'), X('FS-COM', 'Comments')], ['alias' => ['Frozen section', 'FS', 'Intra-operative consultation'], 'prep' => 'Fresh tissue, no formalin; arrange with pathologist in advance.']),
    T('SPSTAIN', 'Special Stains (PAS / ZN / Congo Red / Masson Trichrome / Reticulin / Perls)', 'HISTO-BX', 'TIS', 'FOR', 48, [X('SS-TYPE', 'Stain(s) Performed'), X('SS-RES', 'Result / Interpretation')], ['alias' => ['PAS stain', 'Congo red', 'Perls stain', 'Special stain']]),
    T('DIF', 'Direct Immunofluorescence (Skin / Kidney)', 'HISTO-BX', 'TIS', 'SCN', 120, [X('DIF-IGG', 'IgG'), X('DIF-IGA', 'IgA'), X('DIF-IGM', 'IgM'), X('DIF-C3', 'C3'), X('DIF-DX', 'Interpretation')], ['out' => true, 'alias' => ['DIF', 'Kidney immunofluorescence', 'Skin IF'], 'prep' => 'Fresh tissue in Michel medium / saline, not formalin.']),
    T('REVIEW', 'Second Opinion / Slide & Block Review', 'HISTO-BX', 'SLD', 'SLD', 120, [X('RV-SRC', 'Original Lab / Accession'), X('RV-DX', 'Review Diagnosis')], ['alias' => ['Slide review', 'Block review', 'Second opinion']]),

    // IHC
    T('IHC-BREAST', 'IHC Breast Panel (ER, PR, HER2/neu, Ki-67)', 'HISTO-IHC', 'TIS', 'FOR', 120, [
        O('IHC-ER', 'Estrogen Receptor (ER)', ['Negative', '!Positive'], 'Report % nuclei & intensity'), X('IHC-ERP', 'ER Allred / % Positive'), O('IHC-PR', 'Progesterone Receptor (PR)', ['Negative', '!Positive']), X('IHC-PRP', 'PR Allred / % Positive'),
        O('IHC-HER2', 'HER2/neu', ['0', '1+', '!2+ (equivocal - reflex FISH)', '!3+ (positive)']), X('IHC-KI', 'Ki-67 Proliferation Index (%)'), X('IHC-COM', 'Comments'),
    ], ['alias' => ['ER PR HER2', 'Breast IHC', 'Hormone receptors breast'], 'out' => true, 'prep' => 'Cold ischaemia < 1 h; fixation in 10% NBF for 6-72 h (ASCO/CAP).']),
    T('IHC-SINGLE', 'IHC - Single Marker (add-on, per marker)', 'HISTO-IHC', 'TIS', 'FOR', 96, [X('IHC-MARK', 'Marker'), X('IHC-RES', 'Result / Pattern / Score')], ['alias' => ['IHC marker', 'Immunohistochemistry add-on', 'IHC add on'], 'out' => true]),
    T('IHC-LYMPH', 'IHC Lymphoma Panel (CD20, CD3, CD30, CD15, CD45, Ki-67 etc.)', 'HISTO-IHC', 'TIS', 'FOR', 144, [X('IHCL-RES', 'Panel Results'), X('IHCL-DX', 'Final Diagnosis')], ['out' => true, 'alias' => ['Lymphoma panel', 'Lymphoma IHC']]),
    T('IHC-PROSTATE', 'IHC Prostate Panel (p63 / 34betaE12 / AMACR)', 'HISTO-IHC', 'TIS', 'FOR', 120, [X('IHCP-RES', 'Panel Results'), X('IHCP-DX', 'Interpretation')], ['sex' => 'male', 'out' => true]),
    T('IHC-HER2', 'HER2/neu IHC (Gastric / Breast single marker)', 'HISTO-IHC', 'TIS', 'FOR', 96, [O('IHCH-S', 'HER2 Score', ['0', '1+', '!2+', '!3+'])], ['out' => true]),
    T('FISH-HER2', 'HER2 FISH', 'HISTO-IHC', 'TIS', 'FOR', 240, [X('FH-RES', 'HER2/CEP17 Ratio and Copy Number'), X('FH-INT', 'Interpretation')], ['out' => true]),

    // Cytology
    T('FNAC', 'Fine Needle Aspiration Cytology (FNAC)', 'HISTO-CYT', 'CYT', 'SLD', 48, $cyt(), ['alias' => ['FNAC', 'FNA', 'Aspiration cytology', 'Thyroid FNAC', 'Breast FNAC', 'Lymph node FNAC', 'Neck lump FNAC'], 'prep' => 'Performed by pathologist / trained clinician; air-dried and alcohol-fixed smears.']),
    T('FNAC-US', 'FNAC - Image (Ultrasound / CT) Guided', 'HISTO-CYT', 'CYT', 'SLD', 72, $cyt(), ['alias' => ['USG guided FNAC', 'CT guided FNAC']]),
    T('PAP', 'Pap Smear (Cervical Cytology, Bethesda)', 'HISTO-CYT', 'CYT', 'SLD', 72, [
        X('PAP-CLIN', 'Clinical History / LMP'), O('PAP-ADEQ', 'Specimen Adequacy', ['Satisfactory', '!Unsatisfactory']), X('PAP-CAT', 'General Categorisation (NILM / ASC-US / ASC-H / LSIL / HSIL / AGC / Carcinoma)'),
        X('PAP-ORG', 'Organisms / Infections'), X('PAP-DX', 'Interpretation / Result'), X('PAP-REC', 'Recommendation'),
    ], ['sex' => 'female', 'alias' => ['Pap smear', 'PAP test', 'Cervical smear', 'Cervical cancer screening', 'Papanicolaou'], 'prep' => 'Not during menses; no intercourse, douching or vaginal medication for 48 h before.']),
    T('LBC', 'Liquid-Based Cytology (LBC, Cervical)', 'HISTO-CYT', 'CYT', 'SCN', 96, [O('LBC-ADEQ', 'Specimen Adequacy', ['Satisfactory', '!Unsatisfactory']), X('LBC-CAT', 'Categorisation (Bethesda)'), X('LBC-DX', 'Interpretation')], ['sex' => 'female', 'alias' => ['ThinPrep', 'LBC pap']]),
    T('FLUID-CYT', 'Fluid Cytology (Pleural / Ascitic / Pericardial / CSF)', 'HISTO-CYT', 'FLD', 'SCN', 48, $cyt(), ['alias' => ['Pleural fluid cytology', 'Ascitic fluid cytology', 'Malignant cells fluid', 'Cytology fluid', 'CSF cytology'], 'prep' => 'Fresh fluid (at least 20-50 mL) in sterile container with no fixative; deliver immediately or refrigerate.']),
    T('URINE-CYT', 'Urine Cytology (Malignant Cells)', 'HISTO-CYT', 'URN', 'SCN', 48, $cyt(), ['alias' => ['Urine for malignant cells', 'Urine cytology']]),
    T('SPUTUM-CYT', 'Sputum Cytology', 'HISTO-CYT', 'SPT', 'SPC', 48, $cyt(), ['alias' => ['Sputum for malignant cells']]),
    T('CYT-GEN', 'Cytology - Smears / Brushings / Washings (Other)', 'HISTO-CYT', 'CYT', 'SLD', 72, $cyt(), ['alias' => ['Brush cytology', 'Bronchial wash cytology', 'Imprint cytology']]),
    T('CELLBLOCK', 'Cell Block Preparation (add-on)', 'HISTO-CYT', 'CYT', 'FOR', 72, [X('CB-RES', 'Cell Block Findings')], ['alias' => ['Cell block']]),
];
