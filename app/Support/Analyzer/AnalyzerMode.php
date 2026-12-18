<?php

namespace App\Support\Analyzer;

use App\Models\Inventory\Instrument;
use Illuminate\Support\Facades\DB;

/**
 * How machine values are handled (addendum 20 / 27). Stored on the instrument (NULL = inherit the department default, which itself defaults to
 * manual_only). Changing it never needs code and applies to the next message.
 */
enum AnalyzerMode: string
{
    case ManualOnly = 'manual_only';
    case AutoImportReview = 'auto_import_review';
    case AutoImportDirect = 'auto_import_direct';
    case Off = 'off';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $m) => $m->value, self::cases());
    }

    public static function effective(Instrument $instrument): self
    {
        if ($instrument->analyzer_mode !== null) {
            return self::from($instrument->analyzer_mode);
        }
        $dept = $instrument->department_id === null ? null : DB::table('departments')->forCompany()->where('id', $instrument->department_id)->value('analyzer_mode');

        return self::tryFrom((string) $dept) ?? self::ManualOnly;
    }

    /** Machine values are written to / queued for results. */
    public function imports(): bool
    {
        return $this === self::AutoImportReview || $this === self::AutoImportDirect;
    }
}
