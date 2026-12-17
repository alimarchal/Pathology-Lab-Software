<?php

namespace App\Services\Ai\Providers;

/** One LLM vendor/endpoint. Implementations only translate AiRequest <-> HTTP; retries, schema checks and budgets live elsewhere. */
interface AiProvider
{
    /** Stable short name: anthropic | openai | gemini | deepseek | custom. */
    public function name(): string;

    public function model(): string;

    /** @throws AiProviderException */
    public function complete(AiRequest $request): AiResponse;
}
