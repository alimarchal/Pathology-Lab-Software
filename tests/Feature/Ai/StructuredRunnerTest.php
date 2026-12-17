<?php

namespace Tests\Feature\Ai;

use App\Services\Ai\Providers\AiProvider;
use App\Services\Ai\Providers\AiProviderException;
use App\Services\Ai\Providers\AiRequest;
use App\Services\Ai\Providers\AiResponse;
use App\Services\Ai\StructuredRunner;
use App\Support\Ai\AiSchemas;
use App\Support\Ai\UrduGuard;
use Tests\Support\BuildsAiFixtures;
use Tests\TestCase;

/** Structured-output enforcement: parse, schema validation, one repair retry, refusals, oversize, semantic (Urdu) regeneration. */
class StructuredRunnerTest extends TestCase
{
    use BuildsAiFixtures;

    /** @param  list<string|AiProviderException|AiResponse>  $script */
    private function scripted(array $script): AiProvider
    {
        return new class($script) implements AiProvider
        {
            public array $seen = [];

            public function __construct(private array $script) {}

            public function name(): string
            {
                return 'fake';
            }

            public function model(): string
            {
                return 'fake-1';
            }

            public function complete(AiRequest $request): AiResponse
            {
                $this->seen[] = $request->user;
                $next = array_shift($this->script);

                if ($next instanceof AiProviderException) {
                    throw $next;
                }

                return $next instanceof AiResponse ? $next : new AiResponse((string) $next, 100, 50, 10);
            }
        };
    }

    private function req(): AiRequest
    {
        return new AiRequest('sys', 'user', AiSchemas::analysis());
    }

    private function good(): string
    {
        return json_encode($this->answer(), JSON_UNESCAPED_UNICODE);
    }

    public function test_valid_json_passes_first_time_even_inside_code_fences(): void
    {
        $r = (new StructuredRunner)->run($this->scripted(["```json\n".$this->good()."\n```"]), $this->req());

        $this->assertTrue($r->ok);
        $this->assertFalse($r->repaired);
        $this->assertSame('soon', $r->data['urgency']);
        $this->assertSame([100, 50], [$r->tokensIn, $r->tokensOut]);
    }

    public function test_malformed_json_gets_exactly_one_repair_retry_that_names_the_problem(): void
    {
        $p = $this->scripted(['Sure! Here is the analysis: not json', $this->good()]);
        $r = (new StructuredRunner)->run($p, $this->req());

        $this->assertTrue($r->ok);
        $this->assertTrue($r->repaired);
        $this->assertSame([200, 100], [$r->tokensIn, $r->tokensOut], 'tokens of both attempts are counted');
        $this->assertStringContainsString('previous answer was rejected', $p->seen[1]);
        $this->assertStringContainsString('valid JSON object', $p->seen[1]);
    }

    public function test_schema_violations_are_repaired_or_fail_after_the_single_retry(): void
    {
        $bad = $this->answer(['urgency' => 'panic']);
        $bad2 = $bad;
        unset($bad2['summary_en']);

        $fixed = (new StructuredRunner)->run($this->scripted([json_encode($bad), $this->good()]), $this->req());
        $this->assertTrue($fixed->ok && $fixed->repaired);

        $p = $this->scripted([json_encode($bad), json_encode($bad2), $this->good()]);
        $failed = (new StructuredRunner)->run($p, $this->req());
        $this->assertFalse($failed->ok);
        $this->assertStringContainsString('did not match the required format', (string) $failed->error);
        $this->assertCount(2, $p->seen, 'never more than one repair');
    }

    public function test_oversized_output_is_discarded_unparsed_and_not_retried(): void
    {
        config(['ai.max_output_chars' => 500]);
        $p = $this->scripted([str_repeat('x', 501), $this->good()]);
        $r = (new StructuredRunner)->run($p, $this->req());

        $this->assertFalse($r->ok);
        $this->assertStringContainsString('too large', (string) $r->error);
        $this->assertSame('', $r->raw, 'the oversized text is not kept');
        $this->assertCount(1, $p->seen);
    }

    public function test_a_refusal_fails_without_retry(): void
    {
        $r = (new StructuredRunner)->run($this->scripted([new AiResponse('', 10, 0, 5, true)]), $this->req());
        $this->assertFalse($r->ok);
        $this->assertTrue($r->refused);
    }

    public function test_a_provider_exception_becomes_a_failed_outcome_not_a_throw(): void
    {
        $r = (new StructuredRunner)->run($this->scripted([new AiProviderException('HTTP 500: down', 'server', 500, true)]), $this->req());
        $this->assertFalse($r->ok);
        $this->assertSame('HTTP 500: down', $r->error);
    }

    public function test_broken_urdu_triggers_one_regeneration_and_keeps_a_good_second_answer(): void
    {
        $brokenUrdu = $this->answer(['summary_ur' => 'only english text here, no urdu at all in this field']);
        $p = $this->scripted([json_encode($brokenUrdu, JSON_UNESCAPED_UNICODE), $this->good()]);

        $r = (new StructuredRunner)->run($p, $this->req(), fn (array $d) => UrduGuard::checkAnalysis($d));

        $this->assertTrue($r->ok);
        $this->assertSame([], $r->semanticProblems);
        $this->assertTrue($r->semanticRetried);
        $this->assertStringContainsString('summary_ur', $p->seen[1]);
    }

    public function test_urdu_still_broken_after_the_retry_keeps_the_run_but_reports_the_problems(): void
    {
        $broken = json_encode($this->answer(['summary_ur' => 'english only english only english only']), JSON_UNESCAPED_UNICODE);
        $r = (new StructuredRunner)->run($this->scripted([$broken, $broken]), $this->req(), fn (array $d) => UrduGuard::checkAnalysis($d));

        $this->assertTrue($r->ok, 'the English analysis is still usable');
        $this->assertNotSame([], $r->semanticProblems);
    }
}
