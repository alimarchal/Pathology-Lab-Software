<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Tests\TestCase;

/** Batch G (database/seeders/Catalog/sourced_ranges_g.php): whatever it holds must be needs_review-safe, two-source, low <= high. Currently empty by design. */
class SourcedRangesGTest extends TestCase
{
    public function test_every_entry_has_two_source_urls_valid_type_and_ordered_limits(): void
    {
        $d = require database_path('seeders/Catalog/sourced_ranges_g.php');
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertGreaterThanOrEqual(2, preg_match_all('#https?://\S+#', $s['citation']), "$k needs at least two source URLs");
            $this->assertStringContainsString('each lab must verify with its own method', $s['citation'], $k);
        }
        $used = [];
        foreach ($d['ranges'] as $key => $list) {
            foreach ($list as [$spec, $src]) {
                $used[$src] = true;
                $this->assertArrayHasKey($src, $d['sources'], $key);
                $this->assertMatchesRegularExpression('/^[AMF] \d+[dmy]-(\d+[dmy])? (\S+) (\S+)$/', $spec, "$key: $spec");
                [, , $lo, $hi] = explode(' ', $spec);
                if ($lo !== '-' && $hi !== '-') {
                    $this->assertLessThanOrEqual((float) $hi, (float) $lo, "$key low > high");
                }
            }
        }
        $this->assertSame(array_keys($d['sources']), array_keys($used));
    }
}
