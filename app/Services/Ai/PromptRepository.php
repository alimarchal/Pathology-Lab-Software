<?php

namespace App\Services\Ai;

use RuntimeException;

/** Versioned prompt templates: resources/ai/prompts/{version}.md (the version string is stored on every analysis). */
class PromptRepository
{
    public function get(string $version): string
    {
        if (! preg_match('/^[a-z_]+\.v\d+$/', $version)) {
            throw new RuntimeException('Invalid prompt version.');
        }

        $path = resource_path("ai/prompts/{$version}.md");

        if (! is_file($path)) {
            throw new RuntimeException("Prompt {$version} is missing.");
        }

        return trim((string) file_get_contents($path));
    }

    /** User turn: de-identified data in fenced tags; the free-text note is isolated and flagged as untrusted. @param array<string,mixed> $data */
    public function userMessage(array $data, ?array $orderedTestCodes = null): string
    {
        $note = $data['clinical_note'] ?? null;
        unset($data['clinical_note']);

        $msg = "Analyse these laboratory results.\n<lab_data>\n".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n</lab_data>\n";
        $msg .= "<clinical_note>\n".($note === null ? '(none)' : str_replace(['<', '>'], ['‹', '›'], (string) $note))."\n</clinical_note>\n";

        if ($orderedTestCodes) {
            $msg .= 'Tests already ordered (do not suggest these again): '.implode(', ', $orderedTestCodes).".\n";
        }

        return $msg;
    }
}
