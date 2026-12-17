<?php

namespace App\Support\Analyzer;

/**
 * Generic starting points for analyzer FAMILIES (addendum 20 / 27). These are NOT certified drivers and do not claim compatibility with any
 * vendor or model: the analyzer codes are the ones LIS interfaces commonly use, the catalog parameter codes are this product's own. Every
 * profile carries the "verify against your analyzer's interface specification" note and is fully editable per company.
 *
 * map row  = [analyzer_code, catalog parameter code, test code hint (which test's parameter row to prefer), multiplier, label]
 * image row = [analyzer_code, image kind, label]
 */
final class ProfileCatalog
{
    public const VERIFY = 'Verify against your analyzer\'s interface spec: this is a generic template, check every code, unit and multiplier before use.';

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $cbc = fn (array $extra = []) => array_merge([
            ['WBC', 'WBC', 'CBC', 1, 'White cell count'], ['RBC', 'RBC', 'CBC', 1, 'Red cell count'], ['HGB', 'HB', 'CBC', 1, 'Haemoglobin (g/dL; use 0.1 if the analyzer sends g/L)'],
            ['HCT', 'HCT', 'CBC', 1, 'Haematocrit'], ['MCV', 'MCV', 'CBC', 1, 'MCV'], ['MCH', 'MCH', 'CBC', 1, 'MCH'], ['MCHC', 'MCHC', 'CBC', 1, 'MCHC'],
            ['PLT', 'PLT', 'CBC', 1, 'Platelet count'], ['RDW-CV', 'RDWCV', 'CBC', 1, 'RDW-CV'], ['RDW-SD', 'RDWSD', 'CBC', 1, 'RDW-SD'],
            ['MPV', 'MPV', 'CBC', 1, 'MPV'], ['PDW', 'PDW', 'CBC', 1, 'PDW'], ['PCT', 'PCT', 'CBC', 1, 'Plateletcrit'],
        ], $extra);

        return [
            [
                'code' => 'HAEM-5PART', 'name' => 'Haematology analyzer, 5-part differential (generic)', 'family' => 'haematology_5part', 'protocol' => 'hl7',
                'description' => 'CBC with five-part differential, histograms and scattergram. Typical for laser/flow-cytometry haematology analyzers.',
                'maps' => $cbc([
                    ['NEU%', 'NEUP', 'CBC', 1, 'Neutrophils %'], ['LYM%', 'LYMP', 'CBC', 1, 'Lymphocytes %'], ['MONO%', 'MONP', 'CBC', 1, 'Monocytes %'], ['EO%', 'EOSP', 'CBC', 1, 'Eosinophils %'], ['BASO%', 'BASP', 'CBC', 1, 'Basophils %'],
                    ['NEU#', 'NEUA', 'CBC', 1, 'Neutrophils absolute'], ['LYM#', 'LYMA', 'CBC', 1, 'Lymphocytes absolute'], ['MONO#', 'MONA', 'CBC', 1, 'Monocytes absolute'], ['EO#', 'EOSA', 'CBC', 1, 'Eosinophils absolute'], ['BASO#', 'BASA', 'CBC', 1, 'Basophils absolute'],
                ]),
                'images' => [['WBC_HIST', 'wbc_histogram', 'WBC histogram'], ['RBC_HIST', 'rbc_histogram', 'RBC histogram'], ['PLT_HIST', 'plt_histogram', 'PLT histogram'], ['DIFF_SCAT', 'scattergram', 'DIFF scattergram'], ['WBC_SCAT', 'scattergram', 'WBC scattergram']],
            ],
            [
                'code' => 'HAEM-3PART', 'name' => 'Haematology analyzer, 3-part differential (generic)', 'family' => 'haematology_3part', 'protocol' => 'astm',
                'description' => 'CBC with a three-part differential (lymphocytes / mid cells / granulocytes) and three histograms. Granulocytes are mapped to neutrophils: check this matches how your lab reports.',
                'maps' => $cbc([['LYM%', 'LYMP', 'CBC', 1, 'Lymphocytes %'], ['GRAN%', 'NEUP', 'CBC', 1, 'Granulocytes % (mapped to neutrophils)'], ['MID%', 'MONP', 'CBC', 1, 'Mid cells % (mapped to monocytes)'],
                    ['LYM#', 'LYMA', 'CBC', 1, 'Lymphocytes absolute'], ['GRAN#', 'NEUA', 'CBC', 1, 'Granulocytes absolute'], ['MID#', 'MONA', 'CBC', 1, 'Mid cells absolute']]),
                'images' => [['WBC_HIST', 'wbc_histogram', 'WBC histogram'], ['RBC_HIST', 'rbc_histogram', 'RBC histogram'], ['PLT_HIST', 'plt_histogram', 'PLT histogram']],
            ],
            [
                'code' => 'BIOCHEM-GENERIC', 'name' => 'Biochemistry analyzer (generic)', 'family' => 'biochemistry', 'protocol' => 'astm',
                'description' => 'Liver, renal, lipid, cardiac and general chemistry channels. One analyzer code can map to one catalog parameter: glucose is mapped to fasting; remap to random / post-prandial if that is what the channel measures.',
                'maps' => [
                    ['GLU', 'FBS', 'FBS', 1, 'Glucose (mapped to fasting)'], ['UREA', 'UREA', 'RFT', 1, 'Urea'], ['BUN', 'BUN', 'RFT', 1, 'BUN'], ['CREA', 'CREAT', 'RFT', 1, 'Creatinine'], ['UA', 'URIC', 'RFT', 1, 'Uric acid'],
                    ['TBIL', 'TBIL', 'LFT', 1, 'Total bilirubin'], ['DBIL', 'DBIL', 'LFT', 1, 'Direct bilirubin'], ['ALT', 'ALT', 'LFT', 1, 'ALT'], ['AST', 'AST', 'LFT', 1, 'AST'], ['ALP', 'ALP', 'LFT', 1, 'ALP'], ['GGT', 'GGT', 'LFT', 1, 'GGT'],
                    ['TP', 'TP', 'LFT', 1, 'Total protein'], ['ALB', 'ALB', 'LFT', 1, 'Albumin'], ['CHOL', 'TC', 'LIPID', 1, 'Total cholesterol'], ['TG', 'TG', 'LIPID', 1, 'Triglycerides'], ['HDL', 'HDL', 'LIPID', 1, 'HDL'], ['LDL', 'LDL', 'LIPID', 1, 'LDL'],
                    ['CK', 'CK', null, 1, 'CK'], ['CKMB', 'CKMB', null, 1, 'CK-MB'], ['LDH', 'LDH', null, 1, 'LDH'], ['AMY', 'AMY', null, 1, 'Amylase'], ['LIP', 'LIP', null, 1, 'Lipase'],
                    ['CA', 'CA', 'ELEC', 1, 'Calcium'], ['PHOS', 'PHOS', 'ELEC', 1, 'Phosphorus'], ['MG', 'MG', 'ELEC', 1, 'Magnesium'], ['FE', 'FE', 'IRON', 1, 'Iron'], ['TIBC', 'TIBC', 'IRON', 1, 'TIBC'],
                ],
            ],
            [
                'code' => 'IMMUNO-GENERIC', 'name' => 'Immunoassay analyzer, hormones and markers (generic)', 'family' => 'immunoassay', 'protocol' => 'hl7',
                'description' => 'Thyroid, reproductive hormones, tumor markers, vitamins and cardiac markers by chemiluminescence / ELISA type analyzers.',
                'maps' => [
                    ['TSH', 'TSH', 'TSH', 1, 'TSH'], ['FT4', 'FT4', 'FT4', 1, 'Free T4'], ['FT3', 'FT3', 'FT3', 1, 'Free T3'], ['T3', 'T3', 'T3', 1, 'Total T3'], ['T4', 'T4', 'T4', 1, 'Total T4'],
                    ['FSH', 'FSH', 'FSH', 1, 'FSH'], ['LH', 'LH', 'LH', 1, 'LH'], ['PRL', 'PRL', 'PRL', 1, 'Prolactin'], ['E2', 'E2', 'E2', 1, 'Estradiol'], ['PROG', 'PROG', 'PROG', 1, 'Progesterone'],
                    ['TESTO', 'TESTO', 'TESTO', 1, 'Testosterone'], ['PTH', 'PTH', 'PTH', 1, 'PTH'], ['INS', 'INSF', 'INSF', 1, 'Insulin (fasting)'], ['BHCG', 'BHCG', 'BHCG', 1, 'Beta hCG'],
                    ['PSA', 'PSA', 'PSA', 1, 'Total PSA'], ['FPSA', 'FPSA', 'FPSA', 1, 'Free PSA'], ['CEA', 'CEA', 'CEA', 1, 'CEA'], ['AFP', 'AFP', 'AFP', 1, 'AFP'], ['CA125', 'CA125', 'CA125', 1, 'CA 125'], ['CA199', 'CA199', 'CA199', 1, 'CA 19-9'], ['CA153', 'CA153', 'CA153', 1, 'CA 15-3'],
                    ['FERR', 'FERR', 'FERR', 1, 'Ferritin'], ['B12', 'B12', 'B12', 1, 'Vitamin B12'], ['FOLATE', 'FOLATE', 'FOLATE', 1, 'Folate'], ['VITD', 'VITD', 'VITD', 1, 'Vitamin D'],
                    ['TNI', 'TROPI', 'TROPI', 1, 'Troponin I'], ['PROBNP', 'PROBNP', 'PROBNP', 1, 'NT-proBNP'], ['HSCRP', 'HSCRP', 'HSCRP', 1, 'hs-CRP'],
                ],
            ],
            [
                'code' => 'ELECTROLYTE-GENERIC', 'name' => 'Electrolyte analyzer, ISE (generic)', 'family' => 'electrolyte', 'protocol' => 'astm',
                'description' => 'Sodium, potassium, chloride, bicarbonate and calcium by ion-selective electrodes.',
                'maps' => [['NA', 'NA', 'ELEC', 1, 'Sodium'], ['K', 'K', 'ELEC', 1, 'Potassium'], ['CL', 'CL', 'ELEC', 1, 'Chloride'], ['TCO2', 'HCO3', 'ELEC', 1, 'Bicarbonate / total CO2'], ['ICA', 'CAI', 'CAI', 1, 'Ionized calcium'], ['AG', 'AG', 'ELEC', 1, 'Anion gap']],
            ],
            [
                'code' => 'URINE-STRIP', 'name' => 'Urine strip reader (generic)', 'family' => 'urine_strip', 'protocol' => 'astm',
                'description' => 'Semi-quantitative chemistry strips (+ / ++ / NEG). Result words must match the option labels of the catalog parameter, otherwise the value waits in the review queue.',
                'maps' => [
                    ['COL', 'UR-COL', 'URE', 1, 'Colour'], ['CLA', 'UR-APP', 'URE', 1, 'Clarity / appearance'], ['SG', 'UR-SG', 'URE', 1, 'Specific gravity'], ['PH', 'UR-PH', 'URE', 1, 'pH'], ['PRO', 'UR-PRO', 'URE', 1, 'Protein'],
                    ['GLU', 'UR-GLU', 'URE', 1, 'Glucose'], ['KET', 'UR-KET', 'URE', 1, 'Ketones'], ['BIL', 'UR-BIL', 'URE', 1, 'Bilirubin'], ['URO', 'UR-URO', 'URE', 1, 'Urobilinogen'], ['BLD', 'UR-BLD', 'URE', 1, 'Blood'],
                    ['NIT', 'UR-NIT', 'URE', 1, 'Nitrite'], ['LEU', 'UR-LEU', 'URE', 1, 'Leucocyte esterase'],
                ],
            ],
            [
                'code' => 'URINE-SEDIMENT', 'name' => 'Urine sediment analyzer (generic)', 'family' => 'urine_sediment', 'protocol' => 'hl7',
                'description' => 'Microscopy counts and the particle scattergram / sediment pictures from an automated urine sediment analyzer.',
                'maps' => [['RBC', 'UR-RBC', 'URE', 1, 'Red cells'], ['WBC', 'UR-PUS', 'URE', 1, 'White cells / pus cells'], ['EC', 'UR-EPI', 'URE', 1, 'Epithelial cells'], ['CAST', 'UR-CAST', 'URE', 1, 'Casts'], ['XTL', 'UR-CRY', 'URE', 1, 'Crystals'], ['BACT', 'UR-BAC', 'URE', 1, 'Bacteria'], ['YLC', 'UR-YEA', 'URE', 1, 'Yeast']],
                'images' => [['UF_SCAT', 'scattergram', 'Urine scattergram'], ['UF_IMG', 'urine_image', 'Urine sediment picture'], ['SED_IMG', 'urine_image', 'Urine sediment picture']],
            ],
            [
                'code' => 'COAG-GENERIC', 'name' => 'Coagulation analyzer (generic)', 'family' => 'coagulation', 'protocol' => 'astm',
                'description' => 'PT / INR, APTT, fibrinogen, thrombin time and D-dimer by clotting or chromogenic methods.',
                'maps' => [['PT', 'PTT', 'PT', 1, 'PT, patient (seconds)'], ['PTC', 'PTC', 'PT', 1, 'PT, control (seconds)'], ['INR', 'INR', 'PT', 1, 'INR'], ['APTT', 'APTTT', 'APTT', 1, 'APTT, patient (seconds)'], ['APTTC', 'APTTC', 'APTT', 1, 'APTT, control (seconds)'],
                    ['FIB', 'FIBRINO', 'FIBRINO', 1, 'Fibrinogen'], ['TT', 'TT', 'TT', 1, 'Thrombin time'], ['DDIMER', 'DDIMER', 'DDIMER', 1, 'D-dimer']],
            ],
            [
                'code' => 'BLOODGAS-GENERIC', 'name' => 'Blood gas analyzer (generic)', 'family' => 'blood_gas', 'protocol' => 'astm',
                'description' => 'pH, pCO2, pO2, bicarbonate, base excess, saturation, electrolytes and lactate.',
                'maps' => [['PH', 'PH', 'ABG', 1, 'pH'], ['PCO2', 'PCO2', 'ABG', 1, 'pCO2'], ['PO2', 'PO2', 'ABG', 1, 'pO2'], ['HCO3', 'ABGHCO3', 'ABG', 1, 'Bicarbonate'], ['BE', 'BE', 'ABG', 1, 'Base excess'], ['SO2', 'SAO2', 'ABG', 1, 'O2 saturation'],
                    ['NA', 'ABGNA', 'ABG', 1, 'Sodium'], ['K', 'ABGK', 'ABG', 1, 'Potassium'], ['CAI', 'ABGCAI', 'ABG', 1, 'Ionized calcium'], ['LAC', 'ABGLAC', 'ABG', 1, 'Lactate']],
            ],
            [
                'code' => 'ECG-CAPTURE', 'name' => 'ECG machine, strip snapshot (generic)', 'family' => 'ecg', 'protocol' => 'file', 'image_kind' => 'ecg',
                'description' => 'Picture-only device. Save the ECG strip as PNG or JPEG into the instrument inbox folder, named <order number>.png (or <order number>__ecg.png).',
                'maps' => [], 'images' => [['ECG', 'ecg', 'ECG strip']],
            ],
            [
                'code' => 'ULTRASOUND-CAPTURE', 'name' => 'Ultrasound machine, frame capture (generic)', 'family' => 'ultrasound', 'protocol' => 'file', 'image_kind' => 'ultrasound',
                'description' => 'Picture-only device. Export frames as PNG or JPEG into the instrument inbox folder, named <order number>.png. DICOM is not read here.',
                'maps' => [], 'images' => [['US', 'ultrasound', 'Ultrasound frame']],
            ],
            [
                'code' => 'MICROSCOPE-CAPTURE', 'name' => 'Microscope camera, capture (generic)', 'family' => 'microscope', 'protocol' => 'file', 'image_kind' => 'microscope',
                'description' => 'Picture-only device. Save captures as PNG or JPEG into the instrument inbox folder, named <sample barcode>.png or <sample barcode>__microscope.png.',
                'maps' => [], 'images' => [['MICRO', 'microscope', 'Microscope capture']],
            ],
        ];
    }
}
