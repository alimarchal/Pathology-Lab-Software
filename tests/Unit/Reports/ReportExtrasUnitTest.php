<?php

namespace Tests\Unit\Reports;

use App\Services\Reports\Pdf\RangeBar;
use App\Services\Reports\Pdf\TrendChart;
use App\Support\Reports\ParameterGlossary;
use PHPUnit\Framework\TestCase;

/** Pure pieces of the report extras: SVG builders and the draft glossary. No database. */
class ReportExtrasUnitTest extends TestCase
{
    private function svg(?string $uri): string
    {
        $this->assertNotNull($uri);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
        $this->assertNotFalse($svg);
        $this->assertNotFalse(simplexml_load_string($svg), 'the SVG is well-formed XML');
        $this->assertStringNotContainsString('<script', $svg);
        $this->assertStringNotContainsString('<text', $svg, 'no text inside the image: labels are normal HTML');

        return $svg;
    }

    public function test_range_bar_marker_follows_the_value(): void
    {
        $inside = $this->svg(RangeBar::dataUri(13.0, 12.0, 15.0, 'normal'));
        $below = $this->svg(RangeBar::dataUri(6.0, 12.0, 15.0, 'low'));
        $this->assertStringContainsString('#15803D', $inside);
        $this->assertStringContainsString('#B45309', $below);
        $this->assertStringContainsString('#B91C1C', $this->svg(RangeBar::dataUri(3.0, 12.0, 15.0, 'critical_low')));

        preg_match('/polygon points="([\d.\-]+),/', $inside, $a);
        preg_match('/polygon points="([\d.\-]+),/', $below, $b);
        $this->assertGreaterThan((float) $b[1], (float) $a[1], 'the in-range marker sits to the right of the low one');
    }

    public function test_range_bar_handles_one_sided_ranges_extremes_and_nothing_to_draw(): void
    {
        $this->svg(RangeBar::dataUri(4.0, null, 5.7, 'normal'));       // "< 5.7"
        $this->svg(RangeBar::dataUri(60.0, 30.0, null, 'normal'));     // "> 30"
        $this->svg(RangeBar::dataUri(9999.0, 12.0, 15.0, 'critical_high')); // far outside stays inside the drawing
        $this->assertNull(RangeBar::dataUri(null, 12.0, 15.0));
        $this->assertNull(RangeBar::dataUri(13.0, null, null));
        $this->assertNull(RangeBar::dataUri(13.0, 15.0, 12.0), 'an inverted range is never drawn');
        $this->assertNull(RangeBar::dataUri(NAN, 12.0, 15.0));
    }

    public function test_trend_chart_needs_two_points_and_places_time_proportionally(): void
    {
        $this->assertNull(TrendChart::dataUri([['value' => 7.0, 'at' => 1]], 4.0, 5.6));
        $day = 86400;
        $svg = $this->svg(TrendChart::dataUri([
            ['value' => 9.1, 'flag' => 'high', 'at' => 0], ['value' => 8.4, 'flag' => 'high', 'at' => 30 * $day], ['value' => 6.8, 'flag' => 'high', 'at' => 60 * $day], ['value' => 5.4, 'flag' => 'normal', 'at' => 720 * $day],
        ], 4.0, 5.6));
        preg_match_all('/<circle cx="([\d.]+)"/', $svg, $m);
        $this->assertCount(4, $m[1]);
        $this->assertLessThan(($m[1][3] - $m[1][0]) / 4, $m[1][2] - $m[1][1], 'two months apart is a small step next to two years');
        $this->assertStringContainsString('#DDF0E2', $svg, 'reference band');
        $this->assertSame(1, substr_count($svg, '#15803D'), 'only the last (normal) dot is green');
    }

    public function test_trend_chart_survives_identical_values_and_a_one_sided_range(): void
    {
        $this->svg(TrendChart::dataUri([['value' => 5.0, 'at' => 1], ['value' => 5.0, 'at' => 2]], null, 5.6));
        $this->svg(TrendChart::dataUri([['value' => 5.0], ['value' => 6.0]], 4.0, null));
    }

    public function test_glossary_is_a_draft_with_enough_entries_in_both_languages(): void
    {
        $this->assertGreaterThanOrEqual(60, ParameterGlossary::count());
        $s = ParameterGlossary::status();
        $this->assertSame('needs_clinician_review', $s['status']);
        $this->assertNull($s['reviewed_by'] ?? null);

        foreach (['HBA1C' => 'HbA1c', 'GLU' => 'Glucose', 'HB' => 'Hemoglobin', 'WBC' => 'WBC'] as $code => $name) {
            $g = ParameterGlossary::find($code, $name);
            $this->assertNotNull($g, $code);
            $this->assertNotSame('', $g['en']);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $g['ur'], 'Urdu text is Arabic script');
        }

        $this->assertNull(ParameterGlossary::find('ZZZ-UNKNOWN', 'Unknown thing'), 'no invented explanations');
        $this->assertSame(ParameterGlossary::find('HBA1C', 'x')['key'], ParameterGlossary::find(null, 'Hemoglobin A1c')['key'], 'A1c is not mistaken for haemoglobin');
    }

    public function test_glossary_wording_is_conservative(): void
    {
        $banned = '/\b(diagnos(is|e|ed)|you have|you are suffering|cancer|treat(ment)?|cure|take (a )?(medicine|medication)|stop taking)\b/i';

        foreach (ParameterGlossary::entries() as $key => [, , $en, $ur]) {
            $this->assertDoesNotMatchRegularExpression($banned, $en, "glossary entry {$key} must describe what a test measures, not diagnose or advise");
            $this->assertLessThan(260, mb_strlen($en), "{$key} stays short");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ur, "{$key} has Urdu text");
        }
    }
}
