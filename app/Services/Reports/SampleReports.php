<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;

/**
 * Synthetic report documents (invented people, invented values). Used by the branding preview endpoint, the
 * `lab:reports:samples` command and the tests, so a lab can see what its header/footer/logo look like before a real report exists.
 * Document shape = ReportDataBuilder output.
 */
class SampleReports
{
    /** @return list<string> */
    public static function kinds(): array
    {
        return ['cbc', 'lft', 'urine', 'culture', 'ultrasound', 'histopathology', 'semen', 'long'];
    }

    /**
     * @param  array<string, mixed>  $overrides  merged into meta (e.g. ['watermark' => 'PRELIMINARY', 'verify_url' => '...'])
     * @return array<string, mixed>
     */
    public static function make(string $kind = 'cbc', array $overrides = []): array
    {
        $now = CarbonImmutable::now();
        $sections = match ($kind) {
            'lft' => [self::lft()],
            'urine' => [self::urine()],
            'culture' => [self::culture()],
            'ultrasound' => [self::ultrasound()],
            'histopathology' => [self::histo()],
            'semen' => [self::semen()],
            'long' => [self::cbc(), self::lft(), self::urine(), self::lipid(), self::long()],
            default => [self::cbc()],
        };

        return [
            'meta' => $overrides + [
                'report_no' => 'MAIN-ORD-26-000123', 'version' => 1, 'status' => 'final', 'is_partial' => false, 'language' => 'en',
                'generated_at' => $now, 'watermark' => null, 'amendment_reason' => null,
                'verify_url' => 'https://lab.example.test/verify/0198a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b.Zk3sQ8vLx2Pq7TnR4wYb9HcD1mJg6AeU',
            ],
            'patient' => ['name' => 'Ayesha Khan', 'age_text' => '34 Years', 'sex_label' => 'Female', 'mrn' => 'MRN-0001234'],
            'order' => [
                'order_no' => 'ORD-26-000123', 'registered_at' => $now->subHours(5)->format('d-M-Y H:i'), 'collected_at' => $now->subHours(4)->format('d-M-Y H:i'),
                'reported_at' => $now->format('d-M-Y H:i'), 'ref_by' => 'Dr. Imran Qureshi', 'collected_at_place' => 'Main Branch', 'priority' => 'routine',
            ],
            'sections' => $sections,
            'signers' => self::signers($now),
        ];
    }

    /** @return array<string, mixed> */
    public static function style(array $override = []): array
    {
        $profile = null;
        $lab = ['name' => 'Sample Diagnostic Laboratory', 'address' => '12 Jinnah Avenue, Blue Area', 'city' => 'Islamabad', 'phone' => '051-1234567', 'email' => 'info@sample-lab.example', 'branch_name' => 'Main Branch'];

        return array_replace(app(BrandingResolver::class)->resolve($profile, $lab, ['show_trend' => false]), [
            'tagline' => 'Accurate | Caring | Instant', 'footer_cta' => 'Home sample collection: WhatsApp 0300-0000000',
            'accreditation' => 'Quality management aligned with ISO 15189',
        ], $override);
    }

    private static function signers(CarbonImmutable $at): array
    {
        $when = $at->format('d-M-Y H:i');

        return [
            ['name' => 'Ms. Sana Iqbal', 'qualification' => 'BSc (Hons) MLT', 'designation' => 'Medical Lab Technologist', 'registration' => 'PMLTC Reg. No. 4521', 'signature' => null, 'signed_at' => $when],
            ['name' => 'Dr. Farhan Ahmed', 'qualification' => 'MBBS, FCPS (Pathology)', 'designation' => 'Consultant Pathologist', 'registration' => 'PMDC Reg. No. 28771-P', 'signature' => null, 'signed_at' => $when],
            ['name' => 'Dr. Nadia Rauf', 'qualification' => 'MBBS, MCPS', 'designation' => 'Consultant Hematologist', 'registration' => 'PMDC Reg. No. 31102-P', 'signature' => null, 'signed_at' => $when],
        ];
    }

    private static function p(string $name, string $value, string $ref, string $unit, string $flag = 'normal', ?string $method = null, ?array $prev = null): array
    {
        $words = ['normal' => ['', ''], 'high' => ['High', 'f-high'], 'low' => ['Low', 'f-low'], 'borderline' => ['Borderline', 'f-border'], 'critical_high' => ['Critical ↑', 'f-crit'], 'critical_low' => ['Critical ↓', 'f-crit'], 'abnormal' => ['Abnormal', 'f-abn']];

        return ['type' => 'param', 'name' => $name, 'method' => $method, 'value' => $value, 'flag' => $flag, 'flag_word' => $words[$flag][0], 'flag_class' => $words[$flag][1], 'ref' => $ref, 'unit' => $unit, 'prev' => $prev];
    }

    private static function h(string $text): array
    {
        return ['type' => 'heading', 'text' => $text];
    }

    private static function cbc(): array
    {
        $p = fn (...$a) => self::p(...$a);

        return [
            'layout' => 'lab', 'title' => 'COMPLETE BLOOD COUNT (CBC)', 'department' => 'Hematology', 'sample_type' => 'Whole Blood EDTA',
            'rows' => [
                self::h('Hemoglobin'),
                $p('Hemoglobin (Hb)', '10.9', '12.0 - 15.0', 'g/dL', 'low', 'Photometric measurement', ['value' => '11.6', 'date' => '02-Oct-26']),
                self::h('RBC'),
                $p('Total RBC count', '4.12', '3.8 - 4.8', 'mill/cumm', 'normal', 'Electrical impedance'),
                $p('Packed Cell Volume (PCV)', '33.5', '36 - 46', '%', 'low', 'Calculated'),
                self::h('RBC Indices'),
                $p('Mean Corpuscular Volume (MCV)', '81.3', '83 - 101', 'fL', 'low', 'Calculated'),
                $p('Mean Cell Hemoglobin (MCH)', '26.5', '27 - 32', 'pg', 'low', 'Calculated'),
                $p('Mean Cell Hb Concentration (MCHC)', '32.5', '31.5 - 34.5', 'g/dL', 'normal', 'Calculated'),
                $p('Red Cell Distribution Width (RDW-CV)', '15.8', '11.6 - 14.0', '%', 'high', 'Calculated'),
                self::h('WBC'),
                $p('Total WBC count', '17.9', '4.0 - 10.0', 'thou/cumm', 'critical_high', 'Electrical impedance'),
                self::h('Differential Count'),
                $p('Neutrophils', '61', '40 - 80', '%', 'normal', 'Flow cytometry'),
                $p('Lymphocytes', '28', '20 - 40', '%', 'normal', 'Flow cytometry'),
                $p('Eosinophils', '08', '1 - 6', '%', 'high', 'Flow cytometry'),
                $p('Monocytes', '03', '2 - 10', '%', 'normal', 'Flow cytometry'),
                $p('Basophils', '00', '0 - 2', '%', 'normal', 'Flow cytometry'),
                self::h('Platelets'),
                $p('Platelet count', '152', '150 - 410', 'thou/cumm', 'borderline', 'Electrical impedance'),
            ],
            'notes' => [
                ['label' => 'Note', 'body' => 'Please correlate clinically. Critical WBC value was communicated to the referring physician.'],
                ['label' => 'Comments', 'body' => 'Microcytic hypochromic picture; suggest serum ferritin and iron studies.'],
            ],
        ];
    }

    private static function lft(): array
    {
        $p = fn (...$a) => self::p(...$a);

        return [
            'layout' => 'lab', 'title' => 'LIVER FUNCTION TEST (LFT)', 'department' => 'Biochemistry', 'sample_type' => 'Serum',
            'rows' => [
                $p('Bilirubin Total', '1.10', '0.3 - 1.2', 'mg/dL', 'normal', 'Diazo'),
                $p('Bilirubin Direct', '0.42', '0.0 - 0.3', 'mg/dL', 'high', 'Diazo'),
                $p('Bilirubin Indirect', '0.68', '0.0 - 1.1', 'mg/dL', 'normal', 'Calculated'),
                $p('SGOT / AST', '58', '5 - 34', 'U/L', 'high', 'IFCC without P5P'),
                $p('SGPT / ALT', '71', '0 - 55', 'U/L', 'high', 'IFCC without P5P'),
                $p('Alkaline Phosphatase (ALP)', '118', '40 - 150', 'U/L', 'normal', 'IFCC'),
                $p('Gamma GT', '39', '12 - 64', 'U/L', 'normal', 'IFCC'),
                $p('Total Protein', '7.2', '6.4 - 8.3', 'g/dL', 'normal', 'Biuret'),
                $p('Albumin', '3.4', '3.5 - 5.2', 'g/dL', 'low', 'BCG'),
                $p('Globulin', '3.8', '2.0 - 3.5', 'g/dL', 'high', 'Calculated'),
                $p('A/G Ratio', '0.89', '1.0 - 2.1', '', 'low', 'Calculated'),
            ],
            'notes' => [['label' => 'Interpretation', 'body' => 'Raised transaminases with a mildly reduced albumin; correlate with clinical and imaging findings.']],
        ];
    }

    private static function lipid(): array
    {
        $p = fn (...$a) => self::p(...$a);

        return [
            'layout' => 'lab', 'title' => 'LIPID PROFILE', 'department' => 'Biochemistry', 'sample_type' => 'Serum',
            'rows' => [
                $p('Cholesterol Total', '212', '< 200', 'mg/dL', 'high', 'CHOD-PAP'), $p('Triglycerides', '148', '< 150', 'mg/dL', 'normal', 'GPO-PAP'),
                $p('HDL Cholesterol', '41', '> 40', 'mg/dL', 'normal', 'Direct'), $p('LDL Cholesterol', '141', '< 100', 'mg/dL', 'high', 'Direct'),
            ],
            'notes' => [[
                'label' => 'Interpretation', 'body' => 'NLA 2014 risk categories:',
                'table' => ['head' => ['Parameter', 'Desirable', 'Borderline', 'High'], 'rows' => [['LDL Cholesterol', '< 100', '130 - 159', '>= 160'], ['Total Cholesterol', '< 200', '200 - 239', '>= 240'], ['Triglycerides', '< 150', '150 - 199', '>= 200']]],
            ]],
        ];
    }

    private static function urine(): array
    {
        $p = fn (...$a) => self::p(...$a);

        return [
            'layout' => 'lab', 'title' => 'URINE ROUTINE EXAMINATION', 'department' => 'Clinical Pathology', 'sample_type' => 'Urine',
            'rows' => [
                self::h('Physical Examination'),
                $p('Colour', 'Pale yellow', 'Pale yellow', ''), $p('Appearance', 'Slightly turbid', 'Clear', '', 'abnormal'), $p('Specific Gravity', '1.020', '1.005 - 1.030', ''), $p('pH', '6.0', '5.0 - 8.0', ''),
                self::h('Chemical Examination'),
                $p('Protein', '+', 'Negative', '', 'abnormal'), $p('Glucose', 'Negative', 'Negative', ''), $p('Ketones', 'Negative', 'Negative', ''), $p('Blood', 'Negative', 'Negative', ''), $p('Bilirubin', 'Negative', 'Negative', ''), $p('Urobilinogen', 'Normal', 'Normal', ''),
                self::h('Microscopic Examination'),
                $p('Pus cells', '8 - 10', '0 - 5', '/HPF', 'high'), $p('Red blood cells', '1 - 2', '0 - 2', '/HPF'), $p('Epithelial cells', '3 - 4', '0 - 5', '/HPF'), $p('Casts', 'Nil', 'Nil', ''), $p('Crystals', 'Nil', 'Nil', ''), $p('Bacteria', 'Few', 'Nil', '', 'abnormal'),
            ],
            'notes' => [['label' => 'Comments', 'body' => 'Suggest urine culture and sensitivity if symptomatic.']],
        ];
    }

    private static function semen(): array
    {
        $p = fn (...$a) => self::p(...$a);

        return [
            'layout' => 'semen', 'title' => 'SEMEN ANALYSIS', 'department' => 'Clinical Pathology', 'sample_type' => 'Semen',
            'subtitle' => 'Abstinence 4 days | Collected by masturbation | Examined within 30 minutes',
            'rows' => [
                self::h('Physical Examination'), $p('Volume', '3.0', '>= 1.4', 'mL'), $p('Colour', 'Grey opalescent', 'Grey opalescent', ''), $p('Liquefaction', '30', '<= 60', 'min'), $p('pH', '7.8', '>= 7.2', ''),
                self::h('Microscopic Examination'), $p('Sperm concentration', '14', '>= 16', 'million/mL', 'low'), $p('Total sperm number', '42', '>= 39', 'million'), $p('Total motility', '38', '>= 42', '%', 'low'), $p('Progressive motility', '28', '>= 30', '%', 'low'),
                $p('Normal forms', '3', '>= 4', '%', 'low'), $p('Vitality', '62', '>= 54', '%'), $p('Pus cells', '1 - 2', '< 1', 'million/mL', 'high'),
            ],
            'notes' => [['label' => 'Note', 'body' => 'Reference values: WHO laboratory manual, 6th edition (5th percentile).']],
        ];
    }

    private static function culture(): array
    {
        return [
            'layout' => 'culture', 'title' => 'URINE CULTURE & SENSITIVITY', 'department' => 'Microbiology', 'page_break_before' => false,
            'facts' => [['label' => 'Specimen', 'value' => 'Mid-stream urine'], ['label' => 'Method', 'value' => 'Semi-quantitative culture, Kirby-Bauer disk diffusion (CLSI)'], ['label' => 'Incubation', 'value' => '37 °C, aerobic, 24 hours']],
            'organisms' => [[
                'name' => 'Escherichia coli', 'colony_count' => '> 100,000 CFU/mL',
                'sensitivity' => [
                    ['Amoxicillin / Clavulanate', 'S', ''], ['Ampicillin', 'R', ''], ['Cefixime', 'R', ''], ['Ceftriaxone', 'R', ''], ['Ciprofloxacin', 'I', ''], ['Gentamicin', 'S', ''],
                    ['Imipenem', 'S', ''], ['Meropenem', 'S', ''], ['Nitrofurantoin', 'S', ''], ['Piperacillin / Tazobactam', 'S', ''], ['Trimethoprim / Sulfamethoxazole', 'R', ''], ['Amikacin', 'S', ''],
                ],
            ]],
            'impression_label' => 'Comments', 'impression' => 'Significant growth of E. coli (ESBL phenotype suspected). Carbapenems remain active.',
            'notes' => [],
        ];
    }

    private static function ultrasound(): array
    {
        $img = self::syntheticScan();

        return [
            'layout' => 'imaging', 'title' => 'ULTRASOUND ABDOMEN & PELVIS', 'department' => 'Radiology & Imaging', 'page_break_before' => false,
            'subtitle' => 'Indication: right upper quadrant pain | Technique: transabdominal, curvilinear 3.5 MHz',
            'blocks' => [
                ['type' => 'text', 'title' => 'Liver', 'text' => 'Normal in size (13.8 cm) with mildly increased echogenicity of the parenchyma, in keeping with grade I fatty change. No focal lesion. Intrahepatic biliary radicles are not dilated.'],
                ['type' => 'text', 'title' => 'Gall bladder', 'text' => 'Well distended. Multiple small echogenic foci with posterior acoustic shadowing, the largest 6 mm, in keeping with calculi. Wall thickness 2 mm. No pericholecystic fluid.'],
                ['type' => 'measure', 'title' => 'Common bile duct', 'text' => '4 mm (normal)'],
                ['type' => 'text', 'title' => 'Pancreas', 'text' => 'Visualised portions appear normal. Pancreatic duct is not dilated.'],
                ['type' => 'text', 'title' => 'Spleen', 'text' => 'Normal in size and echotexture (10.2 cm).'],
                ['type' => 'measure', 'title' => 'Right kidney', 'text' => '10.4 x 4.6 cm, normal cortical thickness, no hydronephrosis or calculus'],
                ['type' => 'measure', 'title' => 'Left kidney', 'text' => '10.6 x 4.8 cm, normal cortical thickness, no hydronephrosis or calculus'],
                ['type' => 'text', 'title' => 'Urinary bladder', 'text' => 'Normally distended with a smooth wall. No intraluminal lesion.'],
                ['type' => 'text', 'title' => 'Uterus and adnexa', 'text' => 'Anteverted uterus of normal size. Endometrial thickness 7 mm. Both ovaries are normal. No free fluid in the pouch of Douglas.'],
            ],
            'impression' => "1. Grade I fatty liver.\n2. Cholelithiasis without sonographic evidence of acute cholecystitis.\n3. Rest of the abdominal and pelvic organs are unremarkable.",
            'recommendation' => 'Clinical correlation and liver function tests. Follow-up ultrasound in 6 months if symptoms persist.',
            'images' => [['uri' => $img, 'caption' => 'Gall bladder, long axis'], ['uri' => $img, 'caption' => 'Liver, right lobe']],
            'notes' => [],
        ];
    }

    /** A grey fan-shaped synthetic "scan" picture (no patient data) for previews. */
    private static function syntheticScan(): string
    {
        $im = imagecreatetruecolor(360, 270);
        imagefill($im, 0, 0, imagecolorallocate($im, 8, 8, 8));

        for ($i = 0; $i < 2500; $i++) {
            $g = random_int(30, 150);
            $x = random_int(60, 300);
            $y = random_int(10, 260);
            imagefilledellipse($im, $x, $y, random_int(3, 14), random_int(2, 8), imagecolorallocate($im, $g, $g, $g));
        }

        imagefilledellipse($im, 180, 150, 90, 60, imagecolorallocate($im, 12, 12, 12));
        ob_start();
        imagejpeg($im, null, 80);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }

    private static function histo(): array
    {
        return [
            'layout' => 'histopath', 'title' => 'HISTOPATHOLOGY REPORT', 'department' => 'Histopathology', 'page_break_before' => true,
            'subtitle' => 'Specimen: Gall bladder, cholecystectomy | Lab No: H-26-0456',
            'blocks' => [
                ['type' => 'text', 'title' => 'Clinical history', 'text' => '34-year-old female with recurrent biliary colic and gallstones on ultrasound.'],
                ['type' => 'text', 'title' => 'Gross', 'text' => 'Received in formalin a gall bladder measuring 8 x 3 cm, wall thickness 0.3 cm. Contains multiple faceted yellow stones. Representative sections submitted in 3 cassettes.'],
                ['type' => 'text', 'title' => 'Microscopy', 'text' => 'Sections show gall bladder wall with chronic inflammatory infiltrate, Rokitansky-Aschoff sinuses and mild muscular hypertrophy. No dysplasia or malignancy.'],
            ],
            'impression_label' => 'Diagnosis', 'impression' => 'Chronic calculous cholecystitis. No evidence of dysplasia or malignancy.',
            'notes' => [],
        ];
    }

    private static function long(): array
    {
        $rows = [];

        foreach (['Sodium', 'Potassium', 'Chloride', 'Calcium', 'Phosphorus', 'Magnesium', 'Uric Acid', 'Urea', 'Creatinine', 'Fasting Glucose', 'HbA1c', 'TSH', 'Free T4', 'Vitamin D', 'Vitamin B12', 'Ferritin', 'Iron', 'TIBC', 'CRP', 'ESR'] as $i => $name) {
            $rows[] = self::p($name, (string) (10 + $i * 3.7), '5 - 40', 'units', $i % 6 === 0 ? 'high' : 'normal', 'Photometric');
        }

        return ['layout' => 'lab', 'title' => 'EXTENDED CHEMISTRY & ENDOCRINE PANEL', 'department' => 'Biochemistry', 'sample_type' => 'Serum', 'rows' => $rows, 'notes' => [['label' => 'Note', 'body' => 'Panel reported on a single serum sample.']]];
    }
}
