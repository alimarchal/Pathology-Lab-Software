<?php

namespace App\Services\Ai;

use App\Services\Ai\Providers\AiProvider;
use App\Services\Ai\Providers\AiProviderException;
use App\Services\Ai\Providers\AiRequest;
use App\Support\Ai\JsonSchemaValidator;
use Closure;

/**
 * Calls one provider and enforces the output contract: size limit, refusal handling, JSON parse, JSON-schema validation and ONE repair
 * retry (the model is told what was wrong). An optional semantic check (Urdu quality) shares that single retry. A provider failure
 * never throws: it becomes a failed RunOutcome so the ensemble can continue with the remaining models.
 */
class StructuredRunner
{
    /** @param  Closure(array<string, mixed>): list<string>|null  $semantic  extra problems on schema-valid data */
    public function run(AiProvider $provider, AiRequest $request, ?Closure $semantic = null): RunOutcome
    {
        $in = $out = $ms = $attempts = 0;
        $raw = '';
        $feedback = null;
        $retried = false;
        $semanticRetried = false;
        $max = (int) config('ai.max_output_chars', 60000);

        for ($round = 0; $round < 2; $round++) {
            try {
                $resp = $provider->complete($feedback === null ? $request : $request->withUser($request->user."\n\n".$feedback));
            } catch (AiProviderException $e) {
                return new RunOutcome(false, null, $raw, $in, $out, $ms, max($attempts, 1), $retried, false, $e->getMessage());
            }

            $in += $resp->tokensIn;
            $out += $resp->tokensOut;
            $ms += $resp->latencyMs;
            $attempts += $resp->attempts;
            $raw = $resp->text;

            if ($resp->refused) {
                return new RunOutcome(false, null, '', $in, $out, $ms, $attempts, $retried, true, 'The model refused to answer.');
            }

            if (strlen($resp->text) > $max) {
                return new RunOutcome(false, null, '', $in, $out, $ms, $attempts, $retried, false, 'The model output was too large and was discarded.');
            }

            $data = $this->decode($resp->text);
            $problems = $data === null ? ['The answer was not a single valid JSON object.'] : JsonSchemaValidator::validate($data, $request->schema);
            $semanticProblems = [];

            if ($problems === [] && $semantic !== null) {
                $semanticProblems = $semantic($data);
            }

            if ($problems === [] && $semanticProblems === []) {
                return new RunOutcome(true, $data, $raw, $in, $out, $ms, $attempts, $retried, false, null, [], $semanticRetried);
            }

            if ($round === 1) {
                // retry used up: schema problems fail the run, Urdu problems only degrade it (Urdu is hidden by the caller)
                return $problems === []
                    ? new RunOutcome(true, $data, $raw, $in, $out, $ms, $attempts, true, false, null, $semanticProblems, $semanticRetried)
                    : new RunOutcome(false, null, $raw, $in, $out, $ms, $attempts, true, false, 'The answer did not match the required format: '.implode('; ', array_slice($problems, 0, 3)));
            }

            $retried = true;
            $semanticRetried = $problems === [] && $semanticProblems !== [];
            $feedback = "Your previous answer was rejected for these reasons:\n- ".implode("\n- ", array_slice(array_merge($problems, $semanticProblems), 0, 8))
                ."\nReturn the complete corrected JSON object only (same schema), no commentary.";
        }

        return new RunOutcome(false, null, $raw, $in, $out, $ms, $attempts, $retried, false, 'Unexpected end of structured run.');
    }

    /** @return array<string, mixed>|null */
    public function decode(string $text): ?array
    {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t) ?? $t;
        $decoded = json_decode($t, true);

        if (! is_array($decoded) && ($a = strpos($t, '{')) !== false && ($b = strrpos($t, '}')) !== false && $b > $a) {
            $decoded = json_decode(substr($t, $a, $b - $a + 1), true);
        }

        return is_array($decoded) && ($decoded === [] || ! array_is_list($decoded)) ? $decoded : null;
    }
}
