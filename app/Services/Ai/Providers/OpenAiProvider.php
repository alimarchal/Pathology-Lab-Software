<?php

namespace App\Services\Ai\Providers;

/** OpenAI Chat Completions with a JSON-schema response format (non-strict: our schema allows optional fields). */
class OpenAiProvider extends OpenAiCompatibleProvider
{
    protected string $path = '/v1/chat/completions';

    protected string $tokenParam = 'max_completion_tokens';

    protected function jsonMode(): string
    {
        return 'json_schema';
    }

    /** Reasoning models reject a custom temperature, so none is sent. */
    protected function extraBody(): array
    {
        return [];
    }
}
