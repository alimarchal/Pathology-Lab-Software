<?php

namespace App\Services\Ai;

use App\Services\Ai\Providers\AiProvider;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Ai\Providers\GeminiProvider;
use App\Services\Ai\Providers\OpenAiCompatibleProvider;
use App\Services\Ai\Providers\OpenAiProvider;
use InvalidArgumentException;

class AiProviderFactory
{
    /** @param  array<string, mixed>  $config  resolved: name, driver, model, key, base_url, json_mode?, version?, pricing */
    public function make(array $config): AiProvider
    {
        return match ($config['driver'] ?? null) {
            'anthropic' => new AnthropicProvider($config),
            'openai' => new OpenAiProvider($config),
            'gemini' => new GeminiProvider($config),
            'deepseek', 'openai_compatible' => new OpenAiCompatibleProvider($config),
            default => throw new InvalidArgumentException('Unknown AI driver.'),
        };
    }
}
