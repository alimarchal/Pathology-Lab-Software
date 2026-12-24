<?php

namespace Tests\Feature\Ai;

use App\Services\Ai\AiProviderFactory;
use App\Services\Ai\Providers\AiProvider;
use App\Services\Ai\Providers\AiProviderException;
use App\Services\Ai\Providers\AiRequest;
use App\Services\Ai\Providers\GeminiProvider;
use App\Support\Ai\AiSchemas;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Each driver's request/response shape, retries and failure modes. No real network: Http::fake + preventStrayRequests. */
class ProviderDriversTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['ai.http.backoff_ms' => [10, 20, 30], 'ai.http.tries' => 3]);
    }

    private function make(string $name, array $over = []): AiProvider
    {
        $cfg = config("ai.providers.{$name}") + ['name' => $name];

        return app(AiProviderFactory::class)->make($over + ['key' => 'secret-key', 'model' => $cfg['model'] ?: 'm1', 'base_url' => $cfg['base_url'] ?: 'https://llm.example.com/v1'] + $cfg);
    }

    private function req(): AiRequest
    {
        return new AiRequest('SYSTEM PROMPT', 'USER DATA', AiSchemas::analysis(), 'lab_analysis', 1234);
    }

    public function test_anthropic_forces_a_tool_with_the_schema_and_reads_tool_input(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok'], ['type' => 'tool_use', 'name' => 'record_analysis', 'input' => ['summary_en' => 'x']]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]])]);

        $r = $this->make('anthropic')->complete($this->req());

        Http::assertSent(function (Request $q) {
            $b = $q->data();

            return $q->url() === 'https://api.anthropic.com/v1/messages' && $q->hasHeader('x-api-key', 'secret-key') && $q->hasHeader('anthropic-version', '2023-06-01')
                && $b['system'] === 'SYSTEM PROMPT' && $b['messages'][0] === ['role' => 'user', 'content' => 'USER DATA'] && $b['max_tokens'] === 1234
                && $b['tool_choice'] === ['type' => 'tool', 'name' => 'record_analysis'] && $b['tools'][0]['input_schema']['type'] === 'object' && $b['temperature'] === 0;
        });
        $this->assertSame(['summary_en' => 'x'], json_decode($r->text, true));
        $this->assertSame([11, 7, false], [$r->tokensIn, $r->tokensOut, $r->refused]);
    }

    public function test_anthropic_refusal_is_flagged(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [], 'stop_reason' => 'refusal', 'usage' => []])]);
        $this->assertTrue($this->make('anthropic')->complete($this->req())->refused);
    }

    public function test_openai_uses_json_schema_response_format_and_max_completion_tokens(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => '{"a":1}'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3]])]);

        $r = $this->make('openai')->complete($this->req());

        Http::assertSent(function (Request $q) {
            $b = $q->data();

            return $q->url() === 'https://api.openai.com/v1/chat/completions' && $q->hasHeader('Authorization', 'Bearer secret-key')
                && $b['response_format']['type'] === 'json_schema' && $b['response_format']['json_schema']['schema']['type'] === 'object'
                && $b['max_completion_tokens'] === 1234 && ! isset($b['max_tokens']) && ! isset($b['temperature'])
                && $b['messages'][0] === ['role' => 'system', 'content' => 'SYSTEM PROMPT'];
        });
        $this->assertSame('{"a":1}', $r->text);
        $this->assertSame([5, 3], [$r->tokensIn, $r->tokensOut]);
    }

    public function test_openai_refusal_and_content_filter_are_flagged(): void
    {
        Http::fakeSequence('api.openai.com/*')
            ->push(['choices' => [['message' => ['content' => null, 'refusal' => 'I cannot help'], 'finish_reason' => 'stop']]])
            ->push(['choices' => [['message' => ['content' => ''], 'finish_reason' => 'content_filter']]]);

        $p = $this->make('openai');
        $this->assertTrue($p->complete($this->req())->refused);
        $this->assertTrue($p->complete($this->req())->refused);
    }

    public function test_deepseek_is_openai_compatible_json_object_with_schema_in_the_prompt(): void
    {
        Http::fake(['api.deepseek.com/*' => Http::response(['choices' => [['message' => ['content' => '{"a":1}'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 2]])]);

        $this->make('deepseek')->complete($this->req());

        Http::assertSent(function (Request $q) {
            $b = $q->data();

            return $q->url() === 'https://api.deepseek.com/chat/completions' && $b['response_format'] === ['type' => 'json_object'] && $b['max_tokens'] === 1234 && $b['temperature'] === 0 && $b['thinking'] === ['type' => 'disabled']
                && str_contains($b['messages'][0]['content'], 'JSON Schema') && str_contains($b['messages'][0]['content'], 'summary_en');
        });
    }

    public function test_custom_endpoint_uses_the_given_base_url_and_may_have_no_key(): void
    {
        Http::fake(['llm.example.com/*' => Http::response(['choices' => [['message' => ['content' => '{}']]], 'usage' => []])]);

        $this->make('custom', ['key' => '', 'model' => 'med-llm-1', 'base_url' => 'https://llm.example.com/v1', 'json_mode' => 'none'])->complete($this->req());

        Http::assertSent(fn (Request $q) => $q->url() === 'https://llm.example.com/v1/chat/completions' && ! $q->hasHeader('Authorization') && $q->data()['model'] === 'med-llm-1' && ! isset($q->data()['response_format']));
    }

    public function test_gemini_sends_system_instruction_and_a_converted_response_schema(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"a":'], ['text' => '1}']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 21, 'candidatesTokenCount' => 8]])]);

        $r = $this->make('gemini')->complete($this->req());

        Http::assertSent(function (Request $q) {
            $b = $q->data();
            $schema = $b['generationConfig']['responseSchema'];

            return str_starts_with($q->url(), 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-pro:generateContent') && $q->hasHeader('x-goog-api-key', 'secret-key')
                && ! str_contains($q->url(), 'secret-key') && $b['systemInstruction']['parts'][0]['text'] === 'SYSTEM PROMPT' && $b['contents'][0]['parts'][0]['text'] === 'USER DATA'
                && $b['generationConfig']['responseMimeType'] === 'application/json' && $schema['type'] === 'OBJECT' && $schema['properties']['findings']['items']['properties']['parameter_code']['nullable'] === true
                && $schema['properties']['findings']['items']['properties']['parameter_code']['type'] === 'STRING' && ! isset($schema['properties']['summary_en']['maxLength']);
        });
        $this->assertSame('{"a":1}', $r->text);
        $this->assertSame([21, 8], [$r->tokensIn, $r->tokensOut]);
    }

    public function test_gemini_safety_block_is_a_refusal(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['finishReason' => 'SAFETY']], 'promptFeedback' => ['blockReason' => 'SAFETY']])]);
        $this->assertTrue($this->make('gemini')->complete($this->req())->refused);
        $this->assertEquals(['type' => 'OBJECT', 'properties' => ['a' => ['type' => 'STRING', 'nullable' => true]], 'required' => ['a']], GeminiProvider::toGeminiSchema(['type' => 'object', 'additionalProperties' => false, 'required' => ['a'], 'properties' => ['a' => ['type' => ['string', 'null'], 'maxLength' => 3]]]));
    }

    public function test_429_and_5xx_are_retried_with_backoff_then_succeed(): void
    {
        Http::fakeSequence('api.openai.com/*')
            ->push(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '2'])
            ->push('boom', 503)
            ->push(['choices' => [['message' => ['content' => '{}']]], 'usage' => []], 200);

        $r = $this->make('openai')->complete($this->req());

        $this->assertSame(3, $r->attempts);
        Http::assertSentCount(3);
        Sleep::assertSleptTimes(2);
        Sleep::assertSequence([Sleep::for(2000)->milliseconds(), Sleep::for(20)->milliseconds()]);
    }

    public function test_retries_are_bounded_and_the_error_is_sanitised_and_retryable(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => "overloaded   \n user data should not be here but is cut"]], 500)]);

        try {
            $this->make('openai')->complete($this->req());
            $this->fail('expected exception');
        } catch (AiProviderException $e) {
            $this->assertTrue($e->retryable);
            $this->assertSame(500, $e->status);
            $this->assertStringStartsWith('HTTP 500: overloaded user data', $e->getMessage());
            $this->assertStringNotContainsString("\n", $e->getMessage());
        }

        Http::assertSentCount(3);
    }

    public function test_auth_and_bad_request_are_not_retried(): void
    {
        Http::fakeSequence('api.anthropic.com/*')->push(['error' => ['message' => 'invalid x-api-key']], 401)->push(['error' => 'bad'], 400);

        foreach ([401 => 'auth', 400 => 'http'] as $status => $kind) {
            try {
                $this->make('anthropic')->complete($this->req());
                $this->fail('expected exception');
            } catch (AiProviderException $e) {
                $this->assertSame([$status, $kind, false], [$e->status, $e->kind, $e->retryable]);
            }
        }

        Http::assertSentCount(2);
    }

    public function test_a_missing_key_fails_before_any_request(): void
    {
        try {
            $this->make('anthropic', ['key' => ''])->complete($this->req());
            $this->fail('expected exception');
        } catch (AiProviderException $e) {
            $this->assertSame('auth', $e->kind);
        }

        Http::assertNothingSent();
    }

    public function test_a_connection_failure_is_retried_then_reported(): void
    {
        $calls = 0;
        Http::fake(['api.openai.com/*' => function () use (&$calls) {
            $calls++;

            throw new ConnectionException('timeout');
        }]);

        try {
            $this->make('openai')->complete($this->req());
            $this->fail('expected exception');
        } catch (AiProviderException $e) {
            $this->assertSame('transport', $e->kind);
            $this->assertTrue($e->retryable);
        }

        $this->assertSame(3, $calls);
    }
}
