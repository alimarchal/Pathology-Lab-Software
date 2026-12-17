<?php

namespace App\Services\Ai;

/** Result of one provider's structured-output attempt chain. */
final class RunOutcome
{
    /**
     * @param  array<string, mixed>|null  $data  schema-valid parsed output
     * @param  list<string>  $semanticProblems  remaining non-schema problems (e.g. Urdu quality) after the retry
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?array $data = null,
        public readonly string $raw = '',
        public readonly int $tokensIn = 0,
        public readonly int $tokensOut = 0,
        public readonly int $latencyMs = 0,
        public readonly int $attempts = 1,
        public readonly bool $repaired = false,
        public readonly bool $refused = false,
        public readonly ?string $error = null,
        public readonly array $semanticProblems = [],
        public readonly bool $semanticRetried = false,
    ) {}
}
