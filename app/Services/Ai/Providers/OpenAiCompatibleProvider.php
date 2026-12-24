<?php

namespace App\Services\Ai\Providers;

/**
 * OpenAI-style Chat Completions. Used as is for DeepSeek and for any custom/self-hosted endpoint (config json_mode: none|json_object|json_schema)
 * and subclassed by OpenAiProvider. When the endpoint cannot enforce a schema, the schema is appended to the system prompt.
 */
class OpenAiCompatibleProvider extends HttpAiProvider
{
    protected string $path = '/chat/completions';

    protected string $tokenParam = 'max_tokens';

    protected function jsonMode(): string
    {
        return (string) ($this->config['json_mode'] ?? 'json_object');
    }

    public function complete(AiRequest $request): AiResponse
    {
        $mode = $this->jsonMode();
        $system = $request->system;

        if ($mode !== 'json_schema' && ! str_contains($system, 'OUTPUT SCHEMA')) { // our own prompts already describe the answer: do not pay for it twice
            $system .= "\n\nThe JSON object must validate against this JSON Schema:\n".json_encode($request->schema, JSON_UNESCAPED_UNICODE);
        }

        $body = [
            'model' => $this->model(),
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $request->user]],
            $this->tokenParam => $request->maxTokens,
        ] + $this->extraBody();

        if ($mode === 'json_schema') {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => $request->schemaName, 'schema' => $request->schema, 'strict' => false]];
        } elseif ($mode === 'json_object') {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $headers = ($key = (string) ($this->config['key'] ?? '')) !== '' ? ['Authorization' => 'Bearer '.$key] : [];
        $headers === [] && $this->requiresKey() && $this->key();

        [$json, $ms, $attempts] = $this->post($this->base().$this->path, $headers, $body);

        $choice = $json['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $finish = $choice['finish_reason'] ?? null;
        $refused = ! empty($message['refusal']) || $finish === 'content_filter';
        $text = is_string($message['content'] ?? null) ? $message['content'] : '';

        return new AiResponse($text, (int) ($json['usage']['prompt_tokens'] ?? 0), (int) ($json['usage']['completion_tokens'] ?? 0), $ms, $refused, is_string($finish) ? $finish : null, $attempts);
    }

    /** @return array<string, mixed> */
    protected function extraBody(): array
    {
        return ['temperature' => 0] + (array) ($this->config['extra_body'] ?? []);
    }

    protected function requiresKey(): bool
    {
        return $this->name() !== 'custom';
    }
}
