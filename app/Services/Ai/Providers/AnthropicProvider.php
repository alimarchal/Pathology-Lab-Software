<?php

namespace App\Services\Ai\Providers;

/** Anthropic Messages API. Structured output is forced with a single tool whose input_schema is our JSON schema. */
class AnthropicProvider extends HttpAiProvider
{
    public const TOOL = 'record_analysis';

    public function complete(AiRequest $request): AiResponse
    {
        $body = [
            'model' => $this->model(),
            'max_tokens' => $request->maxTokens,
            'temperature' => 0,
            'system' => $request->system,
            'messages' => [['role' => 'user', 'content' => $request->user]],
            'tools' => [['name' => self::TOOL, 'description' => 'Record the structured laboratory analysis.', 'input_schema' => $request->schema]],
            'tool_choice' => ['type' => 'tool', 'name' => self::TOOL],
        ];

        [$json, $ms, $attempts] = $this->post($this->base().'/v1/messages', [
            'x-api-key' => $this->key(), 'anthropic-version' => (string) ($this->config['version'] ?? '2023-06-01'),
        ], $body);

        $text = '';
        foreach ((array) ($json['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'tool_use' && isset($block['input'])) {
                $text = json_encode($block['input'], JSON_UNESCAPED_UNICODE) ?: '';
                break;
            }
            if (($block['type'] ?? null) === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        $stop = $json['stop_reason'] ?? null;

        return new AiResponse($text, (int) ($json['usage']['input_tokens'] ?? 0), (int) ($json['usage']['output_tokens'] ?? 0), $ms, $stop === 'refusal', is_string($stop) ? $stop : null, $attempts);
    }
}
