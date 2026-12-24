<?php

namespace App\Services\Ai;

/**
 * The specialist the model works as, chosen from the departments of the results it is asked about: a blood count is read by a haematologist's assistant,
 * liver tests by a chemical pathologist's. One short brief per specialist is added to the common rules (resources/ai/prompts), which always win.
 */
final class Specialist
{
    /** key => [label en, label ur, words found in the department's code or name, what this specialist looks at] */
    private const ALL = [
        'haematology' => ['Haematologist', 'ماہرِ امراضِ خون', ['haemat', 'hemat', 'hem', 'coag', 'blood bank'], 'Read the red cell indices together (Hb, MCV, MCH, RDW), then the white cell differential, then platelets. Name the anaemia pattern, not a disease. Say when a blood film, ferritin or reticulocyte count would settle it.'],
        'chemistry' => ['Chemical pathologist', 'کیمیکل پیتھالوجسٹ', ['chem', 'biochem', 'toxic', 'tumor', 'tumour'], 'Read the results as organ profiles: liver (hepatocellular or cholestatic pattern, synthetic function), kidney, glucose, lipids, electrolytes. Judge how large the change is, not only whether it is outside the range.'],
        'endocrinology' => ['Endocrinologist', 'ماہرِ ہارمونز', ['endocr', 'hormon', 'thyroid'], 'Read each hormone with the hormone that controls it (TSH with T4 and T3, for example). Consider time of day, cycle, pregnancy and medicines such as biotin.'],
        'microbiology' => ['Microbiologist', 'مائیکروبائیولوجسٹ', ['micro', 'bacter', 'cultur', 'parasit'], 'Separate infection from colonisation and contamination. Never recommend a specific antibiotic or dose.'],
        'immunology' => ['Immunologist', 'ماہرِ امیونولوجی', ['immun', 'serol', 'virol'], 'Say whether a marker suggests past, present or resolved infection or an autoimmune process, mention the window period and that a reactive screen needs a confirmatory test.'],
        'molecular' => ['Molecular pathologist', 'مالیکیولر پیتھالوجسٹ', ['molec', 'pcr', 'genet'], 'Read detected or not detected with the viral load where given. Below the detection limit is not proof of absence.'],
        'clinical' => ['Clinical pathologist', 'کلینیکل پیتھالوجسٹ', ['urine', 'stool', 'clinical path', 'body fluid'], 'Read the results as one picture across the tests, the most important abnormality first.'],
    ];

    public const DEFAULT = 'clinical';

    /** @param  list<string>  $departments  code and name of every department the results belong to */
    public static function keyFor(array $departments): string
    {
        $found = [];

        foreach ($departments as $d) {
            $d = strtolower($d);
            $key = self::DEFAULT;
            foreach (self::ALL as $k => [, , $words]) {
                foreach ($words as $w) {
                    if (preg_match('/\b'.preg_quote($w, '/').'/', $d) === 1) { // start of a word: "hem" is not in "chemistry"
                        $key = $k;
                        break 2;
                    }
                }
            }
            $found[$key] = true;
        }

        return count($found) === 1 ? (string) array_key_first($found) : self::DEFAULT; // several fields at once: the generalist
    }

    /** @return array{en: string, ur: string}|null */
    public static function label(?string $key): ?array
    {
        return isset(self::ALL[$key]) ? ['en' => self::ALL[$key][0], 'ur' => self::ALL[$key][1]] : null;
    }

    public static function brief(?string $key): string
    {
        [$label, , , $focus] = self::ALL[isset(self::ALL[$key]) ? $key : self::DEFAULT];

        return 'YOUR ROLE NOW: assistant to a consultant '.strtolower($label).". {$focus}";
    }
}
