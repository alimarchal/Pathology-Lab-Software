<?php

namespace App\Support\Lab;

use Illuminate\Support\Facades\DB;

/**
 * Printed report footnote "Reference ranges: ..." built from the provenance of the ranges actually used on the report.
 * One query. Shown only when the company setting `reports.show_range_source` is on (default off) or when $force is true.
 * Report builders call: ReferenceRangeFootnote::forRanges($companyId, $rangeIds).
 */
final class ReferenceRangeFootnote
{
    /** @param  iterable<string|null>  $rangeIds  reference_range_id values of the report's results (nulls ignored) */
    public static function forRanges(string $companyId, iterable $rangeIds, bool $force = false): ?string
    {
        if (! $force && ! LabSettings::get('reports.show_range_source', false)) {
            return null;
        }

        $ids = array_values(array_unique(array_filter([...$rangeIds])));
        if ($ids === []) {
            return null;
        }

        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select(
            "SELECT DISTINCT source_type, source_year, verified_from_primary_source AS verified FROM reference_ranges
             WHERE company_id = ? AND id IN ($marks) ORDER BY source_type, source_year NULLS FIRST",
            [$companyId, ...$ids],
        );
        if ($rows === []) {
            return null;
        }

        $parts = array_values(array_unique(array_map(fn ($r) => RangeProvenance::badge($r->source_type, $r->source_year === null ? null : (int) $r->source_year, (bool) $r->verified), $rows)));

        return 'Reference ranges: '.implode('; ', $parts).'.';
    }
}
