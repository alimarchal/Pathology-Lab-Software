<?php

namespace App\Support\Analyzer\Library;

/**
 * Typical analyzer-side result codes ("dialects") mapped to this product's catalog parameter codes.
 * Row = [machine code, catalog parameter code, test code hint, multiplier, label]. Built from general knowledge of common LIS interfaces,
 * NOT from vendor manuals: chemistry/immunoassay channel codes are normally defined by the lab on the analyzer itself.
 */
final class CodeSets
{
    /** haematology: canonical key => [catalog parameter, label] */
    private const CBC = [
        'WBC' => ['WBC', 'White cell count'], 'RBC' => ['RBC', 'Red cell count'], 'HGB' => ['HB', 'Haemoglobin'], 'HCT' => ['HCT', 'Haematocrit'], 'MCV' => ['MCV', 'MCV'], 'MCH' => ['MCH', 'MCH'], 'MCHC' => ['MCHC', 'MCHC'],
        'PLT' => ['PLT', 'Platelets'], 'RDWCV' => ['RDWCV', 'RDW-CV'], 'RDWSD' => ['RDWSD', 'RDW-SD'], 'MPV' => ['MPV', 'MPV'], 'PDW' => ['PDW', 'PDW'], 'PCT' => ['PLTCRIT', 'Plateletcrit'],
        'NEUP' => ['NEUP', 'Neutrophils %'], 'LYMP' => ['LYMP', 'Lymphocytes %'], 'MONP' => ['MONP', 'Monocytes %'], 'EOSP' => ['EOSP', 'Eosinophils %'], 'BASP' => ['BASP', 'Basophils %'],
        'NEUA' => ['NEUA', 'Neutrophils absolute'], 'LYMA' => ['LYMA', 'Lymphocytes absolute'], 'MONA' => ['MONA', 'Monocytes absolute'], 'EOSA' => ['EOSA', 'Eosinophils absolute'], 'BASA' => ['BASA', 'Basophils absolute'],
    ];

    /** @var array<string, array<string, string>> style => canonical key => machine code */
    private const STYLES = [
        'sysmex' => ['WBC' => 'WBC', 'RBC' => 'RBC', 'HGB' => 'HGB', 'HCT' => 'HCT', 'MCV' => 'MCV', 'MCH' => 'MCH', 'MCHC' => 'MCHC', 'PLT' => 'PLT', 'RDWCV' => 'RDW-CV', 'RDWSD' => 'RDW-SD', 'MPV' => 'MPV', 'PDW' => 'PDW', 'PCT' => 'PCT',
            'NEUP' => 'NEUT%', 'LYMP' => 'LYMPH%', 'MONP' => 'MONO%', 'EOSP' => 'EO%', 'BASP' => 'BASO%', 'NEUA' => 'NEUT#', 'LYMA' => 'LYMPH#', 'MONA' => 'MONO#', 'EOSA' => 'EO#', 'BASA' => 'BASO#'],
        'mindray' => ['WBC' => '6690-2', 'RBC' => '789-8', 'HGB' => '718-7', 'HCT' => '4544-3', 'MCV' => '787-2', 'MCH' => '785-6', 'MCHC' => '786-4', 'PLT' => '777-3', 'RDWCV' => '788-0', 'RDWSD' => '21000-5', 'MPV' => '32623-1', 'PDW' => '32207-3', 'PCT' => 'PCT',
            'NEUP' => '770-8', 'LYMP' => '736-9', 'MONP' => '5905-5', 'EOSP' => '713-8', 'BASP' => '706-2', 'NEUA' => '751-8', 'LYMA' => '731-0', 'MONA' => '742-7', 'EOSA' => '711-2', 'BASA' => '704-7'],
        'beckman' => ['WBC' => 'WBC', 'RBC' => 'RBC', 'HGB' => 'HGB', 'HCT' => 'HCT', 'MCV' => 'MCV', 'MCH' => 'MCH', 'MCHC' => 'MCHC', 'PLT' => 'PLT', 'RDWCV' => 'RDW', 'MPV' => 'MPV', 'PDW' => 'PDW', 'PCT' => 'PCT',
            'NEUP' => 'NE%', 'LYMP' => 'LY%', 'MONP' => 'MO%', 'EOSP' => 'EO%', 'BASP' => 'BA%', 'NEUA' => 'NE#', 'LYMA' => 'LY#', 'MONA' => 'MO#', 'EOSA' => 'EO#', 'BASA' => 'BA#'],
        'abbott' => ['WBC' => 'WBC', 'RBC' => 'RBC', 'HGB' => 'HGB', 'HCT' => 'HCT', 'MCV' => 'MCV', 'MCH' => 'MCH', 'MCHC' => 'MCHC', 'PLT' => 'PLT', 'RDWCV' => 'RDW', 'MPV' => 'MPV',
            'NEUP' => 'NEU%', 'LYMP' => 'LYM%', 'MONP' => 'MONO%', 'EOSP' => 'EOS%', 'BASP' => 'BASO%', 'NEUA' => 'NEU#', 'LYMA' => 'LYM#', 'MONA' => 'MONO#', 'EOSA' => 'EOS#', 'BASA' => 'BASO#'],
        'horiba' => ['WBC' => 'WBC', 'RBC' => 'RBC', 'HGB' => 'HGB', 'HCT' => 'HCT', 'MCV' => 'MCV', 'MCH' => 'MCH', 'MCHC' => 'MCHC', 'PLT' => 'PLT', 'RDWCV' => 'RDW', 'MPV' => 'MPV', 'PDW' => 'PDW', 'PCT' => 'PCT',
            'NEUP' => 'NEU%', 'LYMP' => 'LYM%', 'MONP' => 'MON%', 'EOSP' => 'EOS%', 'BASP' => 'BAS%', 'NEUA' => 'NEU#', 'LYMA' => 'LYM#', 'MONA' => 'MON#', 'EOSA' => 'EOS#', 'BASA' => 'BAS#'],
        'std' => ['WBC' => 'WBC', 'RBC' => 'RBC', 'HGB' => 'HGB', 'HCT' => 'HCT', 'MCV' => 'MCV', 'MCH' => 'MCH', 'MCHC' => 'MCHC', 'PLT' => 'PLT', 'RDWCV' => 'RDW-CV', 'RDWSD' => 'RDW-SD', 'MPV' => 'MPV', 'PDW' => 'PDW', 'PCT' => 'PCT',
            'NEUP' => 'NEU%', 'LYMP' => 'LYM%', 'MONP' => 'MON%', 'EOSP' => 'EOS%', 'BASP' => 'BAS%', 'NEUA' => 'NEU#', 'LYMA' => 'LYM#', 'MONA' => 'MON#', 'EOSA' => 'EOS#', 'BASA' => 'BAS#'],
    ];

    /** 3-part differential: machine code per style for lymphocytes / mid cells / granulocytes (percent, absolute) */
    private const THREE = [
        'sysmex' => ['LYMPH%', 'MXD%', 'NEUT%', 'LYMPH#', 'MXD#', 'NEUT#'], 'mindray' => ['736-9', 'MID%', 'GRA%', '731-0', 'MID#', 'GRA#'], 'horiba' => ['LYM%', 'MON%', 'GRA%', 'LYM#', 'MON#', 'GRA#'],
        'std' => ['LYM%', 'MID%', 'GRA%', 'LYM#', 'MID#', 'GRA#'], 'urit' => ['LYM%', 'MID%', 'GRAN%', 'LYM#', 'MID#', 'GRAN#'],
    ];

    /** @return list<array{0: string, 1: string, 2: string|null, 3: float|int, 4: string}> */
    public static function cbc(string $style, int $parts = 5): array
    {
        $codes = self::STYLES[$style] ?? self::STYLES['std'];
        $rows = [];
        $diff5 = ['NEUP', 'LYMP', 'MONP', 'EOSP', 'BASP', 'NEUA', 'LYMA', 'MONA', 'EOSA', 'BASA'];
        foreach (self::CBC as $key => [$param, $label]) {
            if (in_array($key, $diff5, true)) {
                continue;
            }
            if (isset($codes[$key])) {
                $rows[] = [$codes[$key], $param, 'CBC', 1, $label];
            }
        }
        if ($parts >= 5) {
            foreach ($diff5 as $key) {
                if (isset($codes[$key])) {
                    $rows[] = [$codes[$key], self::CBC[$key][0], 'CBC', 1, self::CBC[$key][1]];
                }
            }
        } elseif ($parts === 3) {
            $t = self::THREE[$style] ?? self::THREE['std'];
            array_push($rows, [$t[0], 'LYMP', 'CBC', 1, 'Lymphocytes %'], [$t[1], 'MONP', 'CBC', 1, 'Mid cells % (mapped to monocytes)'], [$t[2], 'NEUP', 'CBC', 1, 'Granulocytes % (mapped to neutrophils)'],
                [$t[3], 'LYMA', 'CBC', 1, 'Lymphocytes absolute'], [$t[4], 'MONA', 'CBC', 1, 'Mid cells absolute'], [$t[5], 'NEUA', 'CBC', 1, 'Granulocytes absolute']);
        }

        return $rows;
    }

    /** @return list<array<int, mixed>> */
    public static function chem(bool $basic = false): array
    {
        $rows = [
            ['GLU', 'FBS', 'FBS', 1, 'Glucose (mapped to fasting; remap if the channel is random)'], ['UREA', 'UREA', 'RFT', 1, 'Urea'], ['BUN', 'BUN', 'RFT', 1, 'BUN'], ['CREA', 'CREAT', 'RFT', 1, 'Creatinine'], ['UA', 'URIC', 'RFT', 1, 'Uric acid'],
            ['TBIL', 'TBIL', 'LFT', 1, 'Total bilirubin'], ['DBIL', 'DBIL', 'LFT', 1, 'Direct bilirubin'], ['ALT', 'ALT', 'LFT', 1, 'ALT'], ['AST', 'AST', 'LFT', 1, 'AST'], ['ALP', 'ALP', 'LFT', 1, 'ALP'], ['GGT', 'GGT', 'LFT', 1, 'GGT'],
            ['TP', 'TP', 'LFT', 1, 'Total protein'], ['ALB', 'ALB', 'LFT', 1, 'Albumin'], ['CHOL', 'TC', 'LIPID', 1, 'Total cholesterol'], ['TG', 'TG', 'LIPID', 1, 'Triglycerides'], ['HDL', 'HDL', 'LIPID', 1, 'HDL'], ['LDL', 'LDL', 'LIPID', 1, 'LDL'],
            ['CA', 'CA', 'CA', 1, 'Calcium'],
        ];
        if (! $basic) {
            array_push($rows, ['PHOS', 'PHOS', 'PHOS', 1, 'Phosphorus'], ['MG', 'MG', 'MG', 1, 'Magnesium'], ['FE', 'FE', 'IRON', 1, 'Iron'], ['TIBC', 'TIBC', 'IRON', 1, 'TIBC'], ['CK', 'CK', null, 1, 'CK'], ['CKMB', 'CKMB', null, 1, 'CK-MB'],
                ['LDH', 'LDH', null, 1, 'LDH'], ['AMY', 'AMY', null, 1, 'Amylase'], ['LIP', 'LIP', null, 1, 'Lipase'], ['CRP', 'CRP', 'CRP', 1, 'CRP'], ['HBA1C', 'HBA1C', 'HBA1C', 1, 'HbA1c (enzymatic / turbidimetric)']);
        }

        return $rows;
    }

    /** @return list<array<int, mixed>> */
    public static function immuno(bool $cardiac = true): array
    {
        $rows = [
            ['TSH', 'TSH', 'TSH', 1, 'TSH'], ['FT4', 'FT4', 'FT4', 1, 'Free T4'], ['FT3', 'FT3', 'FT3', 1, 'Free T3'], ['T3', 'T3', 'T3', 1, 'Total T3'], ['T4', 'T4', 'T4', 1, 'Total T4'],
            ['FSH', 'FSH', 'FSH', 1, 'FSH'], ['LH', 'LH', 'LH', 1, 'LH'], ['PRL', 'PRL', 'PRL', 1, 'Prolactin'], ['E2', 'E2', 'E2', 1, 'Estradiol'], ['PROG', 'PROG', 'PROG', 1, 'Progesterone'], ['TESTO', 'TESTO', 'TESTO', 1, 'Testosterone'],
            ['PTH', 'PTH', 'PTH', 1, 'PTH'], ['INS', 'INSF', 'INSF', 1, 'Insulin (fasting)'], ['BHCG', 'BHCG', 'BHCG', 1, 'Beta hCG'], ['PSA', 'PSA', 'PSA', 1, 'Total PSA'], ['FPSA', 'FPSA', 'FPSA', 1, 'Free PSA'],
            ['CEA', 'CEA', 'CEA', 1, 'CEA'], ['AFP', 'AFP', 'AFP', 1, 'AFP'], ['CA125', 'CA125', 'CA125', 1, 'CA 125'], ['CA199', 'CA199', 'CA199', 1, 'CA 19-9'], ['CA153', 'CA153', 'CA153', 1, 'CA 15-3'],
            ['FERR', 'FERR', 'FERR', 1, 'Ferritin'], ['B12', 'B12', 'B12', 1, 'Vitamin B12'], ['FOLATE', 'FOLATE', 'FOLATE', 1, 'Folate'], ['VITD', 'VITD', 'VITD', 1, 'Vitamin D (25-OH)'],
        ];
        if ($cardiac) {
            array_push($rows, ['TNI', 'TROPI', 'TROPI', 1, 'Troponin I'], ['PROBNP', 'PROBNP', 'PROBNP', 1, 'NT-proBNP'], ['HSCRP', 'HSCRP', 'HSCRP', 1, 'hs-CRP']);
        }

        return $rows;
    }

    /** @return list<array<int, mixed>> */
    public static function ise(bool $withCalcium = false): array
    {
        $rows = [['NA', 'NA', 'ELEC', 1, 'Sodium'], ['K', 'K', 'ELEC', 1, 'Potassium'], ['CL', 'CL', 'ELEC', 1, 'Chloride']];
        if ($withCalcium) {
            array_push($rows, ['ICA', 'CAI', 'CAI', 1, 'Ionized calcium'], ['TCO2', 'HCO3', 'ELEC', 1, 'Bicarbonate / total CO2']);
        }

        return $rows;
    }

    /** @return list<array<int, mixed>> */
    public static function coag(bool $extended = true): array
    {
        $rows = [['PT', 'PT-PAT', 'PT', 1, 'PT, patient (seconds)'], ['INR', 'INR', 'PT', 1, 'INR'], ['APTT', 'APTTT', 'APTT', 1, 'APTT, patient (seconds)']];
        if ($extended) {
            array_push($rows, ['PTC', 'PTC', 'PT', 1, 'PT, control (seconds)'], ['APTTC', 'APTTC', 'APTT', 1, 'APTT, control (seconds)'], ['FIB', 'FIBRINO', 'FIBRINO', 1, 'Fibrinogen'], ['TT', 'TT', 'TT', 1, 'Thrombin time'], ['DDIMER', 'DDIMER', 'DDIMER', 1, 'D-dimer']);
        }

        return $rows;
    }

    /** @return list<array<int, mixed>> */
    public static function strip(bool $clinitek = false): array
    {
        $rows = [['LEU', 'UR-LEU', 'URE', 1, 'Leucocytes'], ['NIT', 'UR-NIT', 'URE', 1, 'Nitrite'], ['URO', 'UR-URO', 'URE', 1, 'Urobilinogen'], ['PRO', 'UR-PRO', 'URE', 1, 'Protein'], ['PH', 'UR-PH', 'URE', 1, 'pH'], ['BLD', 'UR-BLD', 'URE', 1, 'Blood'],
            ['SG', 'UR-SG', 'URE', 1, 'Specific gravity'], ['KET', 'UR-KET', 'URE', 1, 'Ketones'], ['BIL', 'UR-BIL', 'URE', 1, 'Bilirubin'], ['GLU', 'UR-GLU', 'URE', 1, 'Glucose']];
        if ($clinitek) {
            array_push($rows, ['COL', 'UR-COL', 'URE', 1, 'Colour'], ['CLA', 'UR-APP', 'URE', 1, 'Clarity']);
        }

        return $rows;
    }

    /** @return list<array<int, mixed>> */
    public static function sediment(): array
    {
        return [['RBC', 'UR-RBC', 'URE', 1, 'Red cells'], ['WBC', 'UR-PUS', 'URE', 1, 'White cells / pus cells'], ['EC', 'UR-EPI', 'URE', 1, 'Epithelial cells'], ['CAST', 'UR-CAST', 'URE', 1, 'Casts'], ['XTL', 'UR-CRY', 'URE', 1, 'Crystals'], ['BACT', 'UR-BAC', 'URE', 1, 'Bacteria'], ['YLC', 'UR-YEA', 'URE', 1, 'Yeast']];
    }

    /** @return list<array<int, mixed>> */
    public static function hba1c(): array
    {
        return [['A1C', 'HBA1C', 'HBA1C', 1, 'HbA1c (NGSP %)'], ['HBA1C', 'HBA1C', 'HBA1C', 1, 'HbA1c (alias, only one code per parameter is applied)'], ['IFCC', 'HBA1CI', 'HBA1C', 1, 'HbA1c (IFCC mmol/mol)'], ['EAG', 'EAG', 'HBA1C', 1, 'Estimated average glucose']];
    }

    /** @return list<array<int, mixed>> */
    public static function gas(): array
    {
        return [['PH', 'PH', 'ABG', 1, 'pH'], ['PCO2', 'PCO2', 'ABG', 1, 'pCO2'], ['PO2', 'PO2', 'ABG', 1, 'pO2'], ['HCO3', 'ABGHCO3', 'ABG', 1, 'Bicarbonate'], ['BE', 'BE', 'ABG', 1, 'Base excess'], ['SO2', 'SAO2', 'ABG', 1, 'O2 saturation'],
            ['NA', 'ABGNA', 'ABG', 1, 'Sodium'], ['K', 'ABGK', 'ABG', 1, 'Potassium'], ['CAI', 'ABGCAI', 'ABG', 1, 'Ionized calcium'], ['LAC', 'ABGLAC', 'ABG', 1, 'Lactate']];
    }

    /** @return list<array<int, mixed>> */
    public static function esr(): array
    {
        return [['ESR', 'ESR', 'ESR', 1, 'ESR 1 hour (mm/h)']];
    }

    /** @return list<array<int, mixed>> */
    public static function molecular(): array
    {
        return [['MTB', 'GXP-MTB', 'GXP', 1, 'M. tuberculosis (DETECTED / NOT DETECTED)'], ['RIF', 'GXP-RIF', 'GXP', 1, 'Rifampicin resistance'], ['HCVRNA', 'HCVQ-V', 'HCVQ', 1, 'HCV RNA viral load (IU/mL)'], ['HBVDNA', 'HBVQ-V', 'HBVQ', 1, 'HBV DNA viral load (IU/mL)'], ['SARS2', 'COV-R', 'COVPCR', 1, 'SARS-CoV-2 RNA']];
    }

    /** @return list<array<int, mixed>> */
    public static function microbiology(): array
    {
        return [['BCRES', 'BC-GRO', 'CS-BLOOD', 1, 'Blood culture result (growth / no growth)'], ['ORG', 'BC-ORG', 'CS-BLOOD', 1, 'Organism isolated (text)']];
    }

    /** @return list<array<int, mixed>> serology by ELISA: the value is the cut-off index, the flag carries the call */
    public static function elisa(): array
    {
        return [['HBSAG', 'HBSAG', 'HBSAG', 1, 'HBsAg (S/CO)'], ['HCV', 'HCVI', 'ANTIHCVC', 1, 'Anti-HCV (S/CO index)'], ['HIV', 'HIV', 'HIV', 1, 'HIV 1/2 (S/CO)'], ['VDRL', 'VDRL', 'VDRL', 1, 'Syphilis'], ['DENGUE', 'DENM', 'DENGUE', 1, 'Dengue IgM']];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function histograms(): array
    {
        return [['WBC_HIST', 'wbc_histogram', 'WBC histogram'], ['RBC_HIST', 'rbc_histogram', 'RBC histogram'], ['PLT_HIST', 'plt_histogram', 'PLT histogram']];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function scatter(): array
    {
        return [['DIFF_SCAT', 'scattergram', 'DIFF scattergram']];
    }
}
