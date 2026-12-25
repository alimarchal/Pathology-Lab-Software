<?php

namespace App\Support\Lab;

use App\Support\Database\Engine;
use Illuminate\Support\Facades\DB;

/**
 * Conservative default repeat-warning windows (days) per test, matched on "code name" with a PostgreSQL regex. First matching rule wins.
 * Only tests whose repeat_warning_days is still NULL are filled in, so a lab's own value (including 0 = no warning) is never overwritten.
 * These are reminders for the counter, not clinical rules: every lab edits them in the test editor.
 */
class RepeatWindows
{
    /** @var list<array{0: string, 1: int}> */
    public const RULES = [
        ['\yhba1c\y|glycated|glycosylated', 60],
        ['\ylipid\y|cholesterol|triglycerid|\yldl\y|\yhdl\y', 30],
        ['\ycbc\y|complete blood count|haemogram|hemogram|\ydlc\y|platelet count|\ytlc\y', 3],
        ['\yesr\y|\ycrp\y|c-reactive', 3],
        ['vitamin d|25-oh|\yvitd\y', 90],
        ['\ytsh\y|\ytft\y|thyroid function|thyroid profile|\yft3\y|\yft4\y|\yt3\y|\yt4\y', 60],
        ['vitamin b12|\yb12\y|folate|ferritin|iron stud|\yiron\y|\ytibc\y', 60],
        ['\ylft\y|liver function|\yalt\y|\yast\y|bilirubin', 14],
        ['\yrft\y|\ykft\y|renal function|kidney function|creatinine|\yurea\y|\ybun\y|uric acid|electrolyte', 7],
        ['\yfbs\y|\yrbs\y|\yppbs\y|blood sugar|glucose|\yogtt\y|\ygct\y', 1],
        ['\ypsa\y|testosterone|prolactin|\yfsh\y|\ylh\y|estradiol|progesterone', 30],
        ['hbsag|anti-hcv|\yhcv\y|\yhiv\y|hepatitis|\yhbv\y', 30],
        ['\ypcr\y|viral load|\yrna\y|\ydna\y', 30],
        ['culture|sensitivity|urine complete|urine r/e|stool complete|stool r/e|\yure\y|\ystre\y', 3],
        ['dengue|malaria|typhidot|widal|\ymp\y', 3],
        ['prothrombin|\ypt\y|\yinr\y|\yaptt\y', 3],
        ['cortisol|beta-hcg|\yhcg\y', 7],
        ['calcium|phosph|magnesium|sodium|potassium', 7],
    ];

    /** Fill every still-empty window (one company, or all companies of the database). Returns the rows updated. */
    public static function applyDefaults(?string $companyId = null): int
    {
        $total = 0;
        foreach (self::RULES as [$pattern, $days]) {
            $total += DB::table('tests')->whereNull('repeat_warning_days')->whereNull('deleted_at')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->whereRaw("(code || ' ' || name) ~* ?", [Engine::isMariaDb() ? str_replace('\y', '\b', $pattern) : $pattern])
                ->update(['repeat_warning_days' => $days]);
        }

        return $total;
    }
}
