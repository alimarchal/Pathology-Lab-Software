<?php

namespace App\Services\Ai\Providers;

/** Google Gemini generateContent with responseMimeType=application/json and a response schema (OpenAPI subset). */
class GeminiProvider extends HttpAiProvider
{
    public function complete(AiRequest $request): AiResponse
    {
        $body = [
            'systemInstruction' => ['parts' => [['text' => $request->system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $request->user]]]],
            'generationConfig' => [
                'temperature' => 0, 'maxOutputTokens' => $request->maxTokens,
                'responseMimeType' => 'application/json', 'responseSchema' => self::toGeminiSchema($request->schema),
            ],
        ];

        [$json, $ms, $attempts] = $this->post($this->base().'/v1beta/models/'.rawurlencode($this->model()).':generateContent', ['x-goog-api-key' => $this->key()], $body);

        $candidate = $json['candidates'][0] ?? [];
        $finish = $candidate['finishReason'] ?? null;
        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            $text .= (string) ($part['text'] ?? '');
        }

        $refused = ! empty($json['promptFeedback']['blockReason']) || in_array($finish, ['SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST'], true);

        return new AiResponse($text, (int) ($json['usageMetadata']['promptTokenCount'] ?? 0), (int) ($json['usageMetadata']['candidatesTokenCount'] ?? 0), $ms, $refused, is_string($finish) ? $finish : null, $attempts);
    }

    /** Gemini accepts a subset: types upper-cased, nullable flag instead of type arrays, no length/size keywords. */
    public static function toGeminiSchema(array $schema): array
    {
        $out = [];
        $type = $schema['type'] ?? null;

        if (is_array($type)) {
            $nonNull = array_values(array_diff($type, ['null']));
            $out['nullable'] = count($nonNull) !== count($type);
            $type = $nonNull[0] ?? 'string';
        }

        $type !== null && $out['type'] = strtoupper((string) $type);
        isset($schema['enum']) && $out['enum'] = $schema['enum'];
        isset($schema['required']) && $out['required'] = $schema['required'];

        if (isset($schema['properties'])) {
            $out['properties'] = array_map(fn ($p) => self::toGeminiSchema($p), $schema['properties']);
        }

        isset($schema['items']) && $out['items'] = self::toGeminiSchema($schema['items']);

        return $out;
    }
}
