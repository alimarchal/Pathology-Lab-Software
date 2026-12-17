<?php

namespace App\Services\Ai\Providers;

final class AiResponse
{
    public function __construct(
        public readonly string $text,
        public readonly int $tokensIn = 0,
        public readonly int $tokensOut = 0,
        public readonly int $latencyMs = 0,
        public readonly bool $refused = false,
        public readonly ?string $finishReason = null,
        public readonly int $attempts = 1,
    ) {}
}
