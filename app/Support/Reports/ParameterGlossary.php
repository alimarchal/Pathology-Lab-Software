<?php

namespace App\Support\Reports;

/**
 * "What this test measures" for the common laboratory parameters, in plain English and Urdu, for the optional patient-friendly (smart) report page.
 * Static data, no network: it works offline.
 *
 * CLINICAL REVIEW STATUS: DRAFT. Every sentence was written for general education, kept deliberately short, conservative and non-diagnostic (it says what a
 * test measures, never what a result means for one person), and has NOT been reviewed by a pathologist or clinician. A qualified clinician must approve
 * or edit the wording (English and Urdu) before a laboratory switches the smart page on; the Report extras screen makes the lab confirm exactly that.
 * Change REVIEWED_BY / REVIEWED_ON only after a real review, and bump VERSION whenever a sentence changes.
 */
final class ParameterGlossary
{
    public const VERSION = '2026-12-draft-1';

    public const REVIEW_STATUS = 'needs_clinician_review';

    public const REVIEWED_BY = null;

    public const REVIEWED_ON = null;

    /**
     * key => [codes (upper-case parameter codes), name pattern (fallback for lab-defined parameters), English, Urdu].
     * Order matters for the name fallback: the first entry whose pattern matches wins, so specific names come before general ones.
     *
     * @return array<string, array{0: list<string>, 1: ?string, 2: string, 3: string}>
     */
    public static function entries(): array
    {
        return [
            'hba1c' => [['HBA1C', 'A1C'], '/hba1c|glyc(?:o|a)?ted h(?:a)?emoglobin|a1c/i', 'Shows your average blood sugar level over roughly the last three months.', 'پچھلے تقریباً تین مہینوں میں آپ کے خون میں شوگر کی اوسط سطح بتاتا ہے۔'],
            'fbs' => [['FBS', 'FPG', 'GLUF', 'OG0', 'GD0', 'HG'], '/fasting.*(glucose|sugar)|glucose.*fasting|\bfbs\b/i', 'Measures the sugar (glucose) in your blood after not eating for several hours.', 'کئی گھنٹے کچھ کھائے بغیر رہنے کے بعد آپ کے خون میں شوگر (گلوکوز) کی مقدار ناپتا ہے۔'],
            'ppbs' => [['PPBS', 'PPG', '2HPP'], '/post.?prandial|\bppbs\b|2.?h(ou)?r.*glucose/i', 'Measures the sugar (glucose) in your blood about two hours after a meal.', 'کھانے کے تقریباً دو گھنٹے بعد آپ کے خون میں شوگر (گلوکوز) کی مقدار ناپتا ہے۔'],
            'rbs' => [['RBS', 'GLU', 'GLUR'], '/random.*(glucose|sugar)|\brbs\b/i', 'Measures the sugar (glucose) in your blood at the time the sample was taken.', 'نمونہ لیتے وقت آپ کے خون میں شوگر (گلوکوز) کی مقدار ناپتا ہے۔'],
            'hb' => [['HB', 'HGB'], '/^(?!.*a1c)(?!.*glyc).*\b(h(?:a)?emoglobin|hb|hgb)\b/i', 'Measures the protein in red blood cells that carries oxygen around the body.', 'سرخ خلیوں میں موجود اس پروٹین کی مقدار ناپتا ہے جو جسم میں آکسیجن پہنچاتا ہے۔'],
            'rbc' => [['RBC'], '/\brbc\b|red (blood )?cell count/i', 'Counts the red blood cells, which carry oxygen.', 'سرخ خلیوں کی تعداد گنتا ہے جو آکسیجن لے کر چلتے ہیں۔'],
            'hct' => [['HCT', 'PCV'], '/h(?:a)?ematocrit|\bpcv\b|packed cell/i', 'Shows what share of your blood is made up of red blood cells.', 'بتاتا ہے کہ آپ کے خون کا کتنا حصہ سرخ خلیوں پر مشتمل ہے۔'],
            'mcv' => [['MCV'], '/\bmcv\b|mean cell volume|mean corpuscular volume/i', 'Shows the average size of your red blood cells.', 'آپ کے سرخ خلیوں کا اوسط سائز بتاتا ہے۔'],
            'mchc' => [['MCHC'], '/\bmchc\b/i', 'Shows the average concentration of haemoglobin inside your red blood cells.', 'سرخ خلیوں کے اندر ہیموگلوبن کی اوسط مقدار بتاتا ہے۔'],
            'mch' => [['MCH'], '/\bmch\b/i', 'Shows the average amount of haemoglobin in each red blood cell.', 'ہر سرخ خلیے میں ہیموگلوبن کی اوسط مقدار بتاتا ہے۔'],
            'rdw' => [['RDWCV', 'RDWSD', 'RDW'], '/\brdw/i', 'Shows how much the sizes of your red blood cells differ from one another.', 'بتاتا ہے کہ آپ کے سرخ خلیوں کے سائز ایک دوسرے سے کتنے مختلف ہیں۔'],
            'wbc' => [['WBC', 'TLC'], '/\bwbc\b|\btlc\b|leu[ck]ocyte count|white (blood )?cell/i', 'Counts the white blood cells, which help the body fight infection.', 'سفید خلیوں کی تعداد گنتا ہے جو جسم کو انفیکشن سے لڑنے میں مدد دیتے ہیں۔'],
            'neut' => [['NEUP', 'NEUA', 'NEU'], '/neutrophil/i', 'Measures neutrophils, a type of white blood cell that is often the first to respond to infection.', 'نیوٹروفِلز ناپتا ہے، یہ سفید خلیوں کی ایک قسم ہے جو اکثر انفیکشن کے خلاف سب سے پہلے کام کرتی ہے۔'],
            'lymph' => [['LYMP', 'LYMA', 'LYM'], '/lymphocyte/i', 'Measures lymphocytes, a type of white blood cell involved in the body\'s defence.', 'لمفوسائٹس ناپتا ہے، یہ سفید خلیوں کی ایک قسم ہے جو جسم کے دفاع میں شامل ہے۔'],
            'mono' => [['MONP', 'MONA', 'MON'], '/monocyte/i', 'Measures monocytes, a type of white blood cell.', 'مونوسائٹس ناپتا ہے، یہ سفید خلیوں کی ایک قسم ہے۔'],
            'eos' => [['EOSP', 'EOSA', 'EOS'], '/eosinophil/i', 'Measures eosinophils, a type of white blood cell linked with allergic responses and some infections.', 'ایوسینوفِلز ناپتا ہے، یہ سفید خلیوں کی ایک قسم ہے جو الرجی کے ردِعمل اور بعض انفیکشنز سے تعلق رکھتی ہے۔'],
            'baso' => [['BASP', 'BASA', 'BAS'], '/basophil/i', 'Measures basophils, a small group of white blood cells.', 'بیسوفِلز ناپتا ہے، یہ سفید خلیوں کا ایک چھوٹا گروہ ہے۔'],
            'plt' => [['PLT'], '/platelet count|\bplt\b|thrombocyte/i', 'Counts platelets, the tiny cells that help your blood to clot.', 'پلیٹ لیٹس کی تعداد گنتا ہے، یہ چھوٹے خلیے ہیں جو خون جمنے میں مدد دیتے ہیں۔'],
            'mpv' => [['MPV', 'PDW'], '/\bmpv\b|\bpdw\b|mean platelet volume/i', 'Describes the size of your platelets.', 'آپ کے پلیٹ لیٹس کا سائز بتاتا ہے۔'],
            'esr' => [['ESR'], '/\besr\b|sedimentation/i', 'Shows how quickly red blood cells settle in a tube, a general sign that something in the body may need looking into.', 'بتاتا ہے کہ ایک نلکی میں سرخ خلیے کتنی تیزی سے نیچے بیٹھتے ہیں؛ یہ عمومی اشارہ ہے کہ جسم میں کسی چیز کو دیکھنے کی ضرورت ہو سکتی ہے۔'],
            'crp' => [['CRP', 'HSCRP'], '/c.?reactive|\bcrp\b/i', 'Measures a protein that rises in the blood when there is inflammation in the body.', 'خون میں اس پروٹین کی مقدار ناپتا ہے جو جسم میں سوزش ہونے پر بڑھ جاتا ہے۔'],
            'pt' => [['PT', 'PTT'], '/prothrombin time|\bpt\b(?!t)/i', 'Measures how long your blood takes to clot.', 'ناپتا ہے کہ آپ کے خون کو جمنے میں کتنا وقت لگتا ہے۔'],
            'inr' => [['INR'], '/\binr\b/i', 'A standard way of reporting how long blood takes to clot, used to follow some blood-thinning medicines.', 'خون جمنے کے وقت کو بتانے کا معیاری طریقہ ہے، جو خون پتلا کرنے والی بعض دواؤں کی نگرانی میں استعمال ہوتا ہے۔'],
            'aptt' => [['APTT'], '/aptt|partial thromboplastin/i', 'Measures how long your blood takes to clot through a different pathway from the PT test.', 'پی ٹی ٹیسٹ سے مختلف راستے سے خون کے جمنے کا وقت ناپتا ہے۔'],
            'tbil' => [['TBIL', 'BILT'], '/bilirubin.*total|total.*bilirubin|\btbil\b/i', 'Measures bilirubin, a yellow substance made when old red blood cells are broken down and cleared by the liver.', 'بلیروبن ناپتا ہے، یہ ایک زرد مادہ ہے جو پرانے سرخ خلیے ٹوٹنے پر بنتا ہے اور جگر اسے صاف کرتا ہے۔'],
            'dbil' => [['DBIL', 'BILD'], '/bilirubin.*(direct|conjugated)|direct.*bilirubin|\bdbil\b/i', 'Measures the part of bilirubin that the liver has already processed.', 'بلیروبن کا وہ حصہ ناپتا ہے جسے جگر پہلے ہی پروسیس کر چکا ہو۔'],
            'alt' => [['ALT', 'SGPT'], '/\balt\b|sgpt|alanine/i', 'Measures an enzyme found mostly in the liver.', 'ایک انزائم ناپتا ہے جو زیادہ تر جگر میں پایا جاتا ہے۔'],
            'ast' => [['AST', 'SGOT'], '/\bast\b|sgot|aspartate/i', 'Measures an enzyme found in the liver, heart and muscles.', 'ایک انزائم ناپتا ہے جو جگر، دل اور پٹھوں میں پایا جاتا ہے۔'],
            'alp' => [['ALP'], '/alkaline phosphatase|\balp\b/i', 'Measures an enzyme found in the liver and bones.', 'ایک انزائم ناپتا ہے جو جگر اور ہڈیوں میں پایا جاتا ہے۔'],
            'ggt' => [['GGT'], '/\bggt\b|gamma.?glutamyl/i', 'Measures an enzyme found mainly in the liver and bile ducts.', 'ایک انزائم ناپتا ہے جو بنیادی طور پر جگر اور پتے کی نالیوں میں پایا جاتا ہے۔'],
            'alb' => [['ALB'], '/albumin/i', 'Measures albumin, the main protein in the liquid part of blood, made by the liver.', 'البومن ناپتا ہے، یہ خون کے مائع حصے کا اہم پروٹین ہے جو جگر بناتا ہے۔'],
            'tp' => [['TP'], '/total protein/i', 'Measures the total amount of protein in the liquid part of your blood.', 'آپ کے خون کے مائع حصے میں پروٹین کی کل مقدار ناپتا ہے۔'],
            'urea' => [['UREA', 'BUN'], '/\burea\b|\bbun\b|blood urea/i', 'Measures urea, a waste product that the kidneys remove from the blood.', 'یوریا ناپتا ہے، یہ ایک فضلہ ہے جسے گردے خون سے خارج کرتے ہیں۔'],
            'creat' => [['CREAT', 'CREA'], '/creatinine/i', 'Measures creatinine, a waste product from muscles that the kidneys remove; it is used to judge how well the kidneys are working.', 'کریٹینن ناپتا ہے، یہ پٹھوں سے بننے والا فضلہ ہے جسے گردے خارج کرتے ہیں؛ اس سے گردوں کی کارکردگی کا اندازہ لگایا جاتا ہے۔'],
            'uric' => [['URIC', 'UA'], '/uric acid/i', 'Measures uric acid, a waste product made when the body breaks down certain foods and cells.', 'یورک ایسڈ ناپتا ہے، یہ ایک فضلہ ہے جو جسم میں بعض غذاؤں اور خلیوں کے ٹوٹنے سے بنتا ہے۔'],
            'na' => [['NA'], '/sodium|\bna\b/i', 'Measures sodium, a salt that helps control the body\'s water balance.', 'سوڈیم ناپتا ہے، یہ ایک نمک ہے جو جسم میں پانی کا توازن قائم رکھنے میں مدد دیتا ہے۔'],
            'k' => [['K'], '/potassium|^k$/i', 'Measures potassium, a salt that is important for the heart and muscles.', 'پوٹاشیم ناپتا ہے، یہ ایک نمک ہے جو دل اور پٹھوں کے لیے اہم ہے۔'],
            'cl' => [['CL'], '/chloride/i', 'Measures chloride, a salt that helps keep the body\'s fluid balance.', 'کلورائیڈ ناپتا ہے، یہ ایک نمک ہے جو جسم کے مائعات کا توازن رکھنے میں مدد دیتا ہے۔'],
            'hco3' => [['HCO3', 'BICARB'], '/bicarbonate|hco3/i', 'Measures bicarbonate, which helps keep the acid balance of the blood steady.', 'بائی کاربونیٹ ناپتا ہے، جو خون میں تیزابیت کا توازن برقرار رکھنے میں مدد دیتا ہے۔'],
            'ca' => [['CA'], '/calcium/i', 'Measures calcium, a mineral needed for bones, nerves and muscles.', 'کیلشیم ناپتا ہے، یہ ایک معدن ہے جو ہڈیوں، اعصاب اور پٹھوں کے لیے ضروری ہے۔'],
            'phos' => [['PHOS', 'PO4'], '/phosph/i', 'Measures phosphorus, a mineral that works with calcium in the bones.', 'فاسفورس ناپتا ہے، یہ ایک معدن ہے جو ہڈیوں میں کیلشیم کے ساتھ مل کر کام کرتا ہے۔'],
            'mg' => [['MG'], '/magnesium/i', 'Measures magnesium, a mineral needed by muscles, nerves and the heart.', 'میگنیشیم ناپتا ہے، یہ ایک معدن ہے جس کی پٹھوں، اعصاب اور دل کو ضرورت ہوتی ہے۔'],
            'tc' => [['TC', 'CHOL'], '/total cholesterol|^cholesterol$|\btc\b/i', 'Measures all the cholesterol (a fatty substance) in your blood.', 'آپ کے خون میں کولیسٹرول (ایک چکنائی والا مادہ) کی کل مقدار ناپتا ہے۔'],
            'hdl' => [['HDL'], '/\bhdl\b/i', 'Measures HDL cholesterol, often called the "good" cholesterol.', 'ایچ ڈی ایل کولیسٹرول ناپتا ہے، جسے اکثر "اچھا" کولیسٹرول کہا جاتا ہے۔'],
            'ldl' => [['LDL'], '/\bldl\b/i', 'Measures LDL cholesterol, often called the "bad" cholesterol.', 'ایل ڈی ایل کولیسٹرول ناپتا ہے، جسے اکثر "برا" کولیسٹرول کہا جاتا ہے۔'],
            'tg' => [['TG', 'TRIG'], '/triglycerid|\btg\b/i', 'Measures triglycerides, a type of fat in the blood.', 'ٹرائی گلیسرائیڈز ناپتا ہے، یہ خون میں چکنائی کی ایک قسم ہے۔'],
            'tsh' => [['TSH'], '/\btsh\b|thyroid stimulating/i', 'Measures the hormone from the brain that tells the thyroid gland how much hormone to make.', 'دماغ سے نکلنے والا وہ ہارمون ناپتا ہے جو تھائیرائیڈ غدود کو بتاتا ہے کہ کتنا ہارمون بنانا ہے۔'],
            'ft4' => [['FT4', 'T4'], '/free t4|\bft4\b|thyroxine|total t4/i', 'Measures thyroxine (T4), a hormone made by the thyroid gland.', 'تھائیروکسن (ٹی 4) ناپتا ہے، یہ تھائیرائیڈ غدود کا بنایا ہوا ہارمون ہے۔'],
            'ft3' => [['FT3', 'T3'], '/free t3|\bft3\b|triiodothyronine|total t3/i', 'Measures triiodothyronine (T3), an active hormone made by the thyroid gland.', 'ٹرائی آیوڈوتھائیرونین (ٹی 3) ناپتا ہے، یہ تھائیرائیڈ غدود کا بنایا ہوا فعال ہارمون ہے۔'],
            'vitd' => [['VITD', 'VD25', 'D25'], '/vitamin d|25.?(oh|hydroxy)/i', 'Measures vitamin D, which the body needs to keep bones strong.', 'وٹامن ڈی ناپتا ہے، جو جسم کو ہڈیاں مضبوط رکھنے کے لیے درکار ہوتا ہے۔'],
            'b12' => [['B12', 'VITB12'], '/b.?12|cobalamin/i', 'Measures vitamin B12, needed for healthy blood and nerves.', 'وٹامن بی 12 ناپتا ہے، جو صحت مند خون اور اعصاب کے لیے ضروری ہے۔'],
            'folate' => [['FOL', 'FOLATE'], '/folate|folic/i', 'Measures folate (vitamin B9), needed to make healthy blood cells.', 'فولیٹ (وٹامن بی 9) ناپتا ہے، جو صحت مند خون کے خلیے بنانے کے لیے ضروری ہے۔'],
            'ferritin' => [['FERR', 'FERRITIN'], '/ferritin/i', 'Measures ferritin, a protein that stores iron in the body.', 'فیریٹن ناپتا ہے، یہ ایک پروٹین ہے جو جسم میں آئرن ذخیرہ کرتا ہے۔'],
            'iron' => [['FE', 'IRON'], '/^(serum )?iron$/i', 'Measures the amount of iron circulating in your blood.', 'آپ کے خون میں گردش کرنے والے آئرن کی مقدار ناپتا ہے۔'],
            'tibc' => [['TIBC'], '/tibc|iron.binding/i', 'Measures how much iron your blood could carry.', 'ناپتا ہے کہ آپ کا خون کتنا آئرن اٹھا سکتا ہے۔'],
            'amylase' => [['AMY'], '/amylase/i', 'Measures an enzyme made mainly by the pancreas and the salivary glands.', 'ایک انزائم ناپتا ہے جو بنیادی طور پر لبلبے اور لعابی غدود میں بنتا ہے۔'],
            'lipase' => [['LIP'], '/lipase/i', 'Measures an enzyme made by the pancreas that helps digest fat.', 'لبلبے میں بننے والا وہ انزائم ناپتا ہے جو چکنائی ہضم کرنے میں مدد دیتا ہے۔'],
            'ldh' => [['LDH'], '/\bldh\b|lactate dehydrogenase/i', 'Measures an enzyme found in many tissues of the body.', 'ایک انزائم ناپتا ہے جو جسم کے کئی بافتوں میں پایا جاتا ہے۔'],
            'ck' => [['CK', 'CPK', 'CKMB'], '/\bcpk\b|creatine kinase|\bck.?mb\b/i', 'Measures an enzyme found mainly in muscles, including the heart muscle.', 'ایک انزائم ناپتا ہے جو بنیادی طور پر پٹھوں بشمول دل کے پٹھوں میں پایا جاتا ہے۔'],
            'trop' => [['TROP', 'TROPI', 'TNI', 'TNT'], '/troponin/i', 'Measures a protein that is released into the blood when the heart muscle is under strain or damaged.', 'ایک پروٹین ناپتا ہے جو دل کے پٹھوں پر دباؤ یا نقصان ہونے پر خون میں خارج ہوتا ہے۔'],
            'psa' => [['PSA', 'TPSA'], '/\bpsa\b|prostate.?specific/i', 'Measures a protein made by the prostate gland.', 'پروسٹیٹ غدود کا بنایا ہوا پروٹین ناپتا ہے۔'],
            'hbsag' => [['HBSAG'], '/hbsag|hepatitis b surface/i', 'Looks for a part of the hepatitis B virus in the blood.', 'خون میں ہیپاٹائٹس بی وائرس کا ایک حصہ تلاش کرتا ہے۔'],
        ];
    }

    /** @return array{key: string, en: string, ur: string}|null the entry for a parameter, matched by its code first and by its printed name second */
    public static function find(?string $code, ?string $name): ?array
    {
        $entries = self::entries();
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code) ?? '');

        if ($c !== '') {
            foreach ($entries as $key => [$codes, , $en, $ur]) {
                if (in_array($c, $codes, true)) {
                    return ['key' => $key, 'en' => $en, 'ur' => $ur];
                }
            }
        }

        $n = trim((string) $name);

        if ($n !== '') {
            foreach ($entries as $key => [, $pattern, $en, $ur]) {
                if ($pattern !== null && preg_match($pattern, $n) === 1) {
                    return ['key' => $key, 'en' => $en, 'ur' => $ur];
                }
            }
        }

        return null;
    }

    public static function count(): int
    {
        return count(self::entries());
    }

    /** @return array{status: string, version: string, reviewed_by: ?string, reviewed_on: ?string, entries: int} */
    public static function status(): array
    {
        return ['status' => self::REVIEW_STATUS, 'version' => self::VERSION, 'reviewed_by' => self::REVIEWED_BY, 'reviewed_on' => self::REVIEWED_ON, 'entries' => self::count()];
    }
}
