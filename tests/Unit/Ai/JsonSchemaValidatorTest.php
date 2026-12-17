<?php

namespace Tests\Unit\Ai;

use App\Support\Ai\AiSchemas;
use App\Support\Ai\JsonSchemaValidator;
use Tests\TestCase;

class JsonSchemaValidatorTest extends TestCase
{
    public function test_a_complete_answer_is_valid_and_defects_are_named(): void
    {
        $ok = ['summary_en' => 'a', 'summary_ur' => 'ب', 'urgency' => 'routine', 'findings' => [], 'also_consider' => [['en' => 'x', 'ur' => 'y']], 'could_be_wrong' => [['en' => 'x', 'ur' => 'y']]];
        $this->assertSame([], JsonSchemaValidator::validate($ok, AiSchemas::analysis()));

        $bad = $ok;
        unset($bad['summary_ur']);
        $bad['urgency'] = 'panic';
        $bad['also_consider'] = [];
        $bad['findings'] = [['direction' => 'up', 'finding' => ['en' => 'x'], 'cluster' => 'other', 'certainty' => 1.4]];
        $text = implode(' | ', JsonSchemaValidator::validate($bad, AiSchemas::analysis()));
        $this->assertStringContainsString('missing required "summary_ur"', $text);
        $this->assertStringContainsString('$.urgency', $text);
        $this->assertStringContainsString('$.also_consider: needs at least 1', $text);
        $this->assertStringContainsString('findings[0].direction', $text);
        $this->assertStringContainsString('missing required "ur"', $text);
        $this->assertStringContainsString('above 1', $text);
    }

    public function test_types_are_strict(): void
    {
        $this->assertNotEmpty(JsonSchemaValidator::validate('x', ['type' => 'object']));
        $this->assertNotEmpty(JsonSchemaValidator::validate(['a' => 1], ['type' => 'array']));
        $this->assertSame([], JsonSchemaValidator::validate(null, ['type' => ['string', 'null']]));
        $this->assertNotEmpty(JsonSchemaValidator::validate(str_repeat('a', 11), ['type' => 'string', 'maxLength' => 10]));
    }
}
