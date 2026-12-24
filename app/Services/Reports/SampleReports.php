<?php

namespace App\Services\Reports;

use App\Support\Ai\AiWarning;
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
        return ['cbc', 'lft', 'lipid', 'urine', 'stool', 'culture', 'ultrasound', 'xray', 'ecg', 'histopathology', 'semen', 'long'];
    }

    /**
     * @param  array<string, mixed>  $overrides  merged into meta (e.g. ['watermark' => 'PRELIMINARY', 'verify_url' => '...'])
     * @return array<string, mixed>
     */
    public static function make(string $kind = 'cbc', array $overrides = [], bool $history = false, bool $images = false): array
    {
        $now = CarbonImmutable::now();
        $sections = match ($kind) {
            'lft' => [self::lft()],
            'lipid' => [self::lipid()],
            'urine' => [self::urine()],
            'stool' => [self::stool()],
            'culture' => [self::culture()],
            'ultrasound' => [self::ultrasound()],
            'xray' => [self::xray()],
            'ecg' => [self::ecg()],
            'histopathology' => [self::histo()],
            'semen' => [self::semen()],
            'long' => [self::cbc(), self::lft(), self::urine(), self::lipid(), self::long()],
            default => [self::cbc()],
        };

        if ($images) {
            $sections = array_map(fn ($s) => ($s['department'] ?? '') === 'Hematology' ? $s + ['analyzer_images' => self::analyzerImages()] : $s, $sections);
        }

        if ($history) {
            $sections = array_map(fn ($s) => self::withHistory($s, $now), $sections);
        }

        return [
            'meta' => $overrides + [
                'report_no' => 'MAIN-ORD-26-000123', 'version' => 1, 'status' => 'final', 'is_partial' => false, 'language' => 'en',
                'generated_at' => $now, 'watermark' => null, 'amendment_reason' => null,
                'verify_url' => 'https://lab.example.test/v/AZihssPUfl-Kmwwdby4-Sg.Zk3sQ8vLx2Pq7TnR4wYb9HcD',
            ],
            'patient' => $kind === 'semen'
                ? ['name' => 'Bilal Ahmed', 'age_text' => '36 Years', 'sex_label' => 'Male', 'mrn' => 'MRN-0001877']
                : ['name' => 'Ayesha Khan', 'age_text' => '34 Years', 'sex_label' => 'Female', 'mrn' => 'MRN-0001234'],
            'order' => [
                'order_no' => 'ORD-26-000123', 'registered_at' => $now->subHours(5)->format('d-M-Y H:i'), 'collected_at' => $now->subHours(4)->format('d-M-Y H:i'),
                'reported_at' => $now->format('d-M-Y H:i'), 'ref_by' => 'Dr. Imran Qureshi', 'collected_at_place' => 'Main Branch', 'priority' => 'routine',
            ],
            'sections' => $sections,
            'signers' => self::signers($now),
        ];
    }

    /** Synthetic accepted AI interpretation (same shape as AiAnalysisPresenter::printable), for the samples and the layout tests. */
    public static function withAi(array $doc, bool $urdu = true): array
    {
        $doc['ai'] = [
            'analysis_id' => 'sample', 'warning' => AiWarning::payload(), 'languages' => ['en' => true, 'ur' => $urdu],
            'text' => [
                'en' => 'Low hemoglobin with small red cells (low MCV and MCH) and a high red cell distribution width is most often seen in iron deficiency. The raised white cell count with a high neutrophil share can go with an infection or inflammation.',
                'ur' => $urdu ? 'ہیموگلوبن کم ہے اور سرخ خلیے چھوٹے ہیں (MCV اور MCH کم)، ساتھ RDW زیادہ ہے؛ یہ تصویر اکثر آئرن کی کمی میں ملتی ہے۔ سفید خلیوں کی زیادہ تعداد انفیکشن یا سوزش کی طرف اشارہ ہو سکتی ہے۔' : null,
            ],
            'doctor_note' => ['en' => 'Correlate with ferritin and iron studies.', 'ur' => $urdu ? 'فیریٹن اور آئرن سٹڈیز سے ملا کر دیکھیں۔' : null],
            'also_consider' => [
                ['en' => 'Thalassemia trait (check HbA2)', 'ur' => $urdu ? 'تھیلیسیمیا ٹریٹ (HbA2 دیکھیں)' : null],
                ['en' => 'Chronic blood loss', 'ur' => $urdu ? 'مسلسل خون کا ضیاع' : null],
            ],
            'could_be_wrong' => [
                ['en' => 'Sample clotting or delay can alter the counts', 'ur' => $urdu ? 'نمونے کے جمنے یا تاخیر سے گنتی بدل سکتی ہے' : null],
                ['en' => 'Recent transfusion', 'ur' => $urdu ? 'حال ہی میں خون کی منتقلی' : null],
            ],
            'confidence' => ['percent' => 68, 'label' => 'medium', 'models_disagree' => false],
            'reviewed_by' => 'Dr. Farhan Ahmed', 'reviewed_at' => now()->toIso8601String(), 'decision' => 'accepted',
        ];

        return $doc;
    }

    /** @return array<string, mixed> */
    public static function style(array $override = []): array
    {
        $profile = null;
        $lab = ['name' => 'Sample Diagnostic Laboratory', 'address' => '12 Jinnah Avenue, Blue Area', 'city' => 'Islamabad', 'phone' => '051-1234567', 'email' => 'info@sample-lab.example', 'branch_name' => 'Main Branch'];

        $layout = ['show_trend' => (bool) ($override['show_trend'] ?? false)] + (isset($override['preset']) ? ['kind' => $override['preset']] : []);

        return array_replace(app(BrandingResolver::class)->resolve($profile, $lab, $layout), [
            'tagline' => 'Accurate | Caring | Instant', 'footer_cta' => 'Home sample collection: WhatsApp 0300-0000000',
            'accreditation' => 'Quality management aligned with ISO 15189',
        ], $override);
    }

    /**
     * An invented lab with every field of the letterhead and footer filled to the brim: shows how much a template can carry. No real laboratory, number,
     * licence or address: a sample report must never pass for one of a real lab.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    public static function fullStyle(array $override = []): array
    {
        return self::style($override + [
            'lab_name' => 'Mehrgarh Clinical Laboratories',
            'tagline' => 'Pathology | Radiology | Molecular Diagnostics',
            'logo' => self::sampleLogo(),
            'header_left' => ['Head Office: 14-B Sample Avenue, Block 5, Gulberg III, Lahore 54000', 'Open 24 hours, 7 days a week'],
            'header_center' => [],
            'header_right' => ['UAN: 042-000 000 000', 'WhatsApp: 0300-0000000', 'info@mehrgarh-labs.example', 'www.mehrgarh-labs.example'],
            'footer_left' => ['Branches: Gulberg 042-0000001 | DHA Phase 5 042-0000002 | Johar Town 042-0000003', 'Faisalabad 041-0000004 | Rawalpindi 051-0000005 | Multan 061-0000006'],
            'footer_center' => ['Healthcare Commission Reg. No. R-00000 | NTN 0000000-0'],
            'footer_right' => ['Complaints: 042-0000009'],
            'accreditation' => 'Quality management aligned with ISO 15189:2022',
            'branch_line' => 'Collected at: Main Branch, Gulberg III, Lahore',
            'footer_cta' => 'Free home sample collection: WhatsApp 0300-0000000',
            'disclaimer' => 'Results relate only to the sample received. Clinical correlation is advised. Please contact the laboratory within 24 hours if a result is unexpected.',
        ]);
    }

    /** A drawn emblem (a drop in a ring), not anybody's trademark. */
    private static function sampleLogo(): string
    {
        $im = imagecreatetruecolor(400, 400);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        $blue = imagecolorallocate($im, 11, 95, 165);
        $white = imagecolorallocate($im, 255, 255, 255);
        imagefilledellipse($im, 200, 200, 380, 380, $blue);
        imagefilledellipse($im, 200, 200, 340, 340, $white);
        imagefilledellipse($im, 200, 240, 150, 150, $blue);
        imagefilledpolygon($im, [200, 70, 132, 212, 268, 212], $blue);
        imagefilledrectangle($im, 188, 205, 212, 285, $white);
        imagefilledrectangle($im, 160, 233, 240, 257, $white);
        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private static function signers(CarbonImmutable $at): array
    {
        $when = $at->format('d-M-Y H:i');

        return [
            ['name' => 'Ms. Sana Iqbal', 'qualification' => 'BSc (Hons) MLT', 'designation' => 'Medical Lab Technologist', 'registration' => 'PMLTC Reg. No. 4521', 'signature' => null, 'signed_at' => $when],
            ['name' => 'Dr. Farhan Ahmed', 'qualification' => 'MBBS, FCPS (Pathology)', 'designation' => 'Consultant Pathologist', 'registration' => 'PMDC Reg. No. 28771-P', 'signature' => self::sampleSignature(), 'stamped' => true, 'ref' => 'A1B2C3D4', 'signed_at' => $when],
            ['name' => 'Dr. Nadia Rauf', 'qualification' => 'MBBS, MCPS', 'designation' => 'Consultant Hematologist', 'registration' => 'PMDC Reg. No. 31102-P', 'signature' => null, 'signed_at' => $when],
        ];
    }

    /** A synthetic scribble (never a real person's signature) so the sample report shows how a digital stamp looks. */
    private static function sampleSignature(): string
    {
        $im = imagecreatetruecolor(300, 100);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagesetthickness($im, 3);
        $ink = imagecolorallocate($im, 20, 40, 120);
        $pts = [[10, 70], [30, 30], [50, 75], [70, 25], [95, 72], [120, 40], [150, 68], [175, 30], [205, 70], [240, 45], [290, 55]];

        foreach ($pts as $i => $pt) {
            if ($i > 0) {
                imageline($im, $pts[$i - 1][0], $pts[$i - 1][1], $pt[0], $pt[1], $ink);
            }
        }

        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private static function p(string $name, string $value, string $ref, string $unit, string $flag = 'normal', ?string $method = null, ?array $prev = null): array
    {
        $words = ['normal' => ['', ''], 'high' => ['High', 'f-high'], 'low' => ['Low', 'f-low'], 'borderline' => ['Borderline', 'f-border'], 'critical_high' => ['CRITICAL HIGH', 'f-crit'], 'critical_low' => ['CRITICAL LOW', 'f-crit'], 'abnormal' => ['Abnormal', 'f-abn']];

        $numeric = is_numeric($value) ? (float) $value : null;
        $low = $high = null;

        if (preg_match('/^\s*([\d.]+)\s*-\s*([\d.]+)\s*$/', $ref, $m)) {
            [$low, $high] = [(float) $m[1], (float) $m[2]];
        } elseif (preg_match('/^\s*<=?\s*([\d.]+)\s*$/', $ref, $m)) {
            $high = (float) $m[1];
        } elseif (preg_match('/^\s*>=?\s*([\d.]+)\s*$/', $ref, $m)) {
            $low = (float) $m[1];
        }

        return ['type' => 'param', 'name' => $name, 'method' => $method, 'value' => $value, 'flag' => $flag, 'flag_word' => $words[$flag][0], 'flag_class' => $words[$flag][1], 'ref' => $ref, 'unit' => $unit, 'prev' => $prev,
            'numeric' => $numeric, 'low' => $low, 'high' => $high, 'history' => []];
    }

    /**
     * A repeat visit: every numeric row gets three earlier RELEASED values with dates (oldest first), so the trend column and the
     * "previous vs new" layout can be seen without a database.
     *
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private static function withHistory(array $section, CarbonImmutable $now): array
    {
        if (($section['layout'] ?? '') !== 'lab' && ($section['layout'] ?? '') !== 'semen') {
            return $section;
        }

        $dates = [$now->subMonths(6)->format('d-M-y'), $now->subMonths(3)->format('d-M-y'), $now->subWeeks(6)->format('d-M-y')];
        $factors = [1.07, 0.96, 1.03];
        $n = 0;

        foreach ($section['rows'] as &$r) {
            if (($r['type'] ?? '') !== 'param' || $r['numeric'] === null) {
                continue;
            }

            $n++;
            $dec = str_contains($r['value'], '.') ? strlen(substr(strrchr($r['value'], '.'), 1)) : 0;
            $hist = [];

            foreach ($factors as $i => $f) {
                // alternate the direction a little so both rising and falling trends appear
                $f = $n % 3 === 0 ? 2 - $f : $f;
                $v = $r['numeric'] * $f * (1 + 0.012 * $i);
                $hist[] = ['value' => number_format($v, $dec, '.', ''), 'numeric' => round($v, $dec), 'flag' => 'normal', 'date' => $dates[$i]];
            }

            $r['history'] = $hist;
        }

        unset($r);

        return $section;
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
                self::h('Microscopic Examination'), $p('Sperm concentration', '14', '>= 16', 'million/mL', 'low'), $p('Total sperm number', '42', '>= 39', 'million/ejaculate'), $p('Total motility', '38', '>= 42', '%', 'low'), $p('Progressive motility', '28', '>= 30', '%', 'low'),
                $p('Normal forms', '3', '>= 4', '%', 'low'), $p('Vitality', '62', '>= 54', '%'), $p('Pus cells', '1 - 2', '< 1', 'million/mL', 'high'), $p('Round cells', '0.8', '< 5', 'million/mL'),
            ],
            'notes' => [['label' => 'Note', 'body' => 'Reference values: WHO laboratory manual, 6th edition (5th percentile).'], ['label' => 'Comments', 'body' => 'Oligoasthenoteratozoospermia pattern; suggest repeat analysis after 2 - 3 months.']],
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

    private static function stool(): array
    {
        $p = fn (...$a) => self::p(...$a);

        return [
            'layout' => 'lab', 'title' => 'STOOL ROUTINE EXAMINATION', 'department' => 'Clinical Pathology', 'sample_type' => 'Stool',
            'rows' => [
                self::h('Physical Examination'),
                $p('Colour', 'Brown', 'Brown', ''), $p('Consistency', 'Semi-solid', 'Formed', '', 'abnormal'), $p('Mucus', 'Present', 'Absent', '', 'abnormal'), $p('Visible blood', 'Absent', 'Absent', ''), $p('Adult worms', 'Not seen', 'Not seen', ''),
                self::h('Microscopic Examination'),
                $p('Pus cells', '4 - 6', '0 - 2', '/HPF', 'high'), $p('Red blood cells', 'Nil', 'Nil', '/HPF'), $p('Ova', 'Not seen', 'Not seen', ''), $p('Cysts', 'Giardia cysts seen', 'Not seen', '', 'abnormal'), $p('Undigested food', 'Few', 'Few', ''), $p('Fat globules', 'Nil', 'Nil', ''),
                self::h('Chemical Examination'),
                $p('Occult blood', 'Negative', 'Negative', ''), $p('Reducing substances', 'Negative', 'Negative', ''), $p('Reaction (pH)', 'Acidic', 'Alkaline / neutral', ''),
            ],
            'notes' => [['label' => 'Comments', 'body' => 'Giardia lamblia cysts seen. Clinical correlation advised.']],
        ];
    }

    private static function xray(): array
    {
        return [
            'layout' => 'imaging', 'title' => 'X-RAY CHEST (PA VIEW)', 'department' => 'Radiology & Imaging', 'page_break_before' => false,
            'subtitle' => 'Indication: cough for 3 weeks | Technique: erect, PA, full inspiration',
            'blocks' => [
                ['type' => 'text', 'title' => 'Lungs', 'text' => 'Both lung fields are clear. No focal consolidation, mass or cavitation. Vascular markings are within normal limits.'],
                ['type' => 'text', 'title' => 'Pleura', 'text' => 'Costophrenic angles are sharp. No pleural effusion or pneumothorax.'],
                ['type' => 'text', 'title' => 'Heart and mediastinum', 'text' => 'Cardiac silhouette is normal in size. Mediastinum is central. Hila are normal.'],
                ['type' => 'measure', 'title' => 'Cardiothoracic ratio', 'text' => '0.46 (normal)'],
                ['type' => 'text', 'title' => 'Bones and soft tissues', 'text' => 'Visualised ribs, clavicles and soft tissues are unremarkable.'],
            ],
            'impression' => 'Normal chest radiograph.', 'recommendation' => 'Clinical correlation. Further imaging only if symptoms persist.',
            'images' => [['uri' => self::syntheticScan(), 'caption' => 'PA view']], 'notes' => [],
        ];
    }

    private static function ecg(): array
    {
        return [
            'layout' => 'imaging', 'title' => 'ELECTROCARDIOGRAM (ECG)', 'department' => 'Cardiology', 'page_break_before' => false,
            'subtitle' => '12 lead resting ECG | Paper speed 25 mm/s | 10 mm/mV',
            'blocks' => [
                ['type' => 'measure', 'title' => 'Heart rate', 'text' => '78 beats/min'],
                ['type' => 'measure', 'title' => 'Rhythm', 'text' => 'Sinus rhythm, regular'],
                ['type' => 'measure', 'title' => 'PR interval', 'text' => '160 ms (normal)'],
                ['type' => 'measure', 'title' => 'QRS duration', 'text' => '88 ms (normal)'],
                ['type' => 'measure', 'title' => 'QT / QTc', 'text' => '380 / 412 ms (normal)'],
                ['type' => 'measure', 'title' => 'Axis', 'text' => 'Normal (+60 degrees)'],
                ['type' => 'text', 'title' => 'ST-T segments', 'text' => 'No ST elevation or depression. T waves are upright in the lateral leads.'],
            ],
            'impression' => 'Normal ECG. Sinus rhythm, no acute ischaemic changes.', 'recommendation' => null,
            'images' => [['uri' => self::syntheticEcg(), 'caption' => 'Lead II rhythm strip']], 'notes' => [],
        ];
    }

    /** A synthetic ECG strip on a grid (no patient data). */
    private static function syntheticEcg(): string
    {
        $w = 720;
        $h = 200;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        $minor = imagecolorallocate($im, 225, 225, 225);
        $major = imagecolorallocate($im, 170, 170, 170);

        for ($x = 0; $x < $w; $x += 10) {
            imageline($im, $x, 0, $x, $h, $x % 50 === 0 ? $major : $minor);
        }

        for ($y = 0; $y < $h; $y += 10) {
            imageline($im, 0, $y, $w, $y, $y % 50 === 0 ? $major : $minor);
        }

        $ink = imagecolorallocate($im, 20, 20, 20);
        imagesetthickness($im, 2);
        $base = 110;
        $prev = [0, $base];

        for ($x = 0; $x < $w; $x++) {
            $t = $x % 90;
            $y = $base;
            $y -= match (true) {
                $t >= 10 && $t < 22 => (int) (8 * sin(($t - 10) / 12 * M_PI)),
                $t >= 30 && $t < 33 => -(($t - 30) * 4),
                $t >= 33 && $t < 37 => (int) (80 - ($t - 33) * 22),
                $t >= 37 && $t < 41 => (int) (-8 + ($t - 37) * 2),
                $t >= 55 && $t < 75 => (int) (14 * sin(($t - 55) / 20 * M_PI)),
                default => 0,
            };
            imageline($im, $prev[0], $prev[1], $x, $y, $ink);
            $prev = [$x, $y];
        }

        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** A synthetic analyzer histogram (smooth bell curves on a framed grid) as a PNG data URI. */
    public static function histogram(string $kind): string
    {
        $w = 420;
        $h = 200;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        $ink = imagecolorallocate($im, 40, 40, 40);
        $grid = imagecolorallocate($im, 220, 220, 220);

        for ($x = 40; $x < $w; $x += 76) {
            imageline($im, $x, 10, $x, $h - 20, $grid);
        }

        $peaks = match ($kind) {
            'wbc_histogram' => [[70, 22, 0.8], [150, 34, 0.5], [270, 60, 0.9]],
            'plt_histogram' => [[90, 38, 1.0]],
            default => [[190, 50, 1.0]],
        };
        imagesetthickness($im, 2);
        $prev = null;

        for ($x = 30; $x < $w - 10; $x++) {
            $v = 0.0;

            foreach ($peaks as [$mu, $sd, $a]) {
                $v += $a * exp(-(($x - $mu) ** 2) / (2 * $sd * $sd));
            }

            $y = (int) (($h - 21) - min(1.0, $v) * ($h - 50));

            if ($prev !== null) {
                imageline($im, $prev[0], $prev[1], $x, $y, $ink);
            }

            $prev = [$x, $y];
        }

        imageline($im, 30, $h - 20, $w - 10, $h - 20, $ink);
        imageline($im, 30, 10, 30, $h - 20, $ink);
        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** @return list<array<string, mixed>> same shape as ReportImageProvider::forOrderItems */
    public static function analyzerImages(): array
    {
        $out = [];

        foreach ([['wbc_histogram', 'WBC Histogram'], ['rbc_histogram', 'RBC Histogram'], ['plt_histogram', 'Platelet Histogram']] as $i => [$kind, $label]) {
            $out[] = ['id' => 'sample-'.$i, 'kind' => $kind, 'caption' => $label, 'label' => $label, 'order_item_id' => 'sample', 'mime' => 'image/png', 'width' => 420, 'height' => 200, 'data_uri' => self::histogram($kind)];
        }

        return $out;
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
