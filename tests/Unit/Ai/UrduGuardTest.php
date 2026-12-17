<?php

namespace Tests\Unit\Ai;

use App\Support\Ai\UrduGuard;
use PHPUnit\Framework\TestCase;

class UrduGuardTest extends TestCase
{
    private const EN = 'Haemoglobin is low at 7.9 g/dL, which suggests anaemia.';

    public function test_natural_urdu_with_inline_english_terms_passes(): void
    {
        $this->assertSame([], UrduGuard::check('Hb کی سطح 7.9 g/dL ہے جو معمول سے کم ہے اور anaemia کی طرف اشارہ کرتی ہے۔', self::EN, 'HB'));
    }

    public function test_english_only_text_fails_the_script_ratio(): void
    {
        $this->assertContains('script_ratio', UrduGuard::check('Haemoglobin is low at 7.9 g/dL which suggests anaemia.', self::EN));
    }

    public function test_hindi_devanagari_is_garbled(): void
    {
        $this->assertContains('garbled', UrduGuard::check('हीमोग्लोबिन کم ہے اور یہ بہت کم ہے اس لیے دیکھیں', self::EN));
    }

    public function test_too_short_or_empty_fails_length(): void
    {
        $this->assertContains('length', UrduGuard::check('کم ہے', self::EN));
        $this->assertSame(['empty'], UrduGuard::check('   ', self::EN));
    }

    public function test_degenerate_repetition_and_json_residue_are_garbled(): void
    {
        $this->assertContains('garbled', UrduGuard::check('ہیمو'.str_repeat('ا', 12).'گلوبن کم ہے اور اس کی سطح کم ہے', self::EN));
        $this->assertContains('garbled', UrduGuard::check('{"text": "ہیموگلوبن کم ہے اور اس کی سطح کم ہے"}', self::EN));
    }

    public function test_the_parameter_code_must_stay_inline(): void
    {
        $this->assertContains('missing_term:MCV', UrduGuard::check('ہیموگلوبن کی سطح معمول سے کم ہے اور مریض کو جائزے کی ضرورت ہے۔', self::EN, 'MCV'));
    }

    public function test_analysis_level_check_reports_where_the_problem_is(): void
    {
        $data = ['summary_en' => self::EN, 'summary_ur' => 'English only text here for testing purposes', 'findings' => [['parameter_code' => 'HB', 'finding' => ['en' => 'Low.', 'ur' => 'کم ہے جی بالکل کم ہے']]], 'also_consider' => [], 'could_be_wrong' => []];
        $problems = UrduGuard::checkAnalysis($data);
        $this->assertNotEmpty(array_filter($problems, fn ($p) => str_starts_with($p, 'summary_ur')));
        $this->assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'findings[0]') && str_contains($p, 'missing_term:HB')));
    }
}
