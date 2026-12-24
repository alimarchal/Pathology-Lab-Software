<?php

namespace App\Services\Reports;

/**
 * Ready-made report templates: how the letterhead and the footer are arranged. The lab's own words, logo and colour stay the same in every template, so
 * switching is safe; the results table has its own setting (layout_preset). Views: resources/views/reports/pdf/designs/{id}-header and {id}-footer.
 * `standard` is the original letterhead (header-first / footer) and the default.
 *
 * All of them are drawn with thin lines only: no filled bands, so nothing costs a laser printer extra toner.
 */
final class ReportDesigns
{
    public const DEFAULT = 'standard';

    /** id => [English name, Urdu name] */
    public const ALL = [
        'standard' => ['Standard', 'معیاری'],
        'centered' => ['Centred', 'درمیان میں'],
        'corporate' => ['Corporate', 'کارپوریٹ'],
        'elegant' => ['Elegant', 'نفیس'],
        'split' => ['Two columns', 'دو کالم'],
        'boxed' => ['Boxed', 'خانے دار'],
        'hospital' => ['Hospital', 'ہسپتال'],
        'slim' => ['Slim', 'مختصر'],
    ];

    public static function normalise(?string $id): string
    {
        return isset(self::ALL[$id]) ? (string) $id : self::DEFAULT;
    }

    /** @return list<array{id: string, label: string, label_ur: string}> */
    public static function catalog(): array
    {
        return array_map(fn (string $id) => ['id' => $id, 'label' => self::ALL[$id][0], 'label_ur' => self::ALL[$id][1]], array_keys(self::ALL));
    }
}
