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

        $msg = "Analyse these laboratory results.\n<lab_data>\n".json_encode($this->slim($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n</lab_data>\n";
        $msg .= "<clinical_note>\n".($note === null ? '(none)' : str_replace(['<', '>'], ['‹', '›'], (string) $note))."\n</clinical_note>\n";

        if ($orderedTestCodes) {
            $msg .= 'Tests already ordered (do not suggest these again): '.implode(', ', $orderedTestCodes).".\n";
        }

        return $msg;
    }

    /**
     * The same data in as few tokens as possible: no empty fields, no percentage the model can see from `previous`, and the unit of an earlier value
     * only where it differs. Nothing is added or changed, so the stored payload still shows everything that was sent.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function slim(array $data): array
    {
        $data['results'] = array_map(function (array $r): array {
            unset($r['delta_percent']);
            $r['previous'] = array_map(fn (array $p) => array_diff_key($p, ($p['unit'] ?? null) === ($r['unit'] ?? null) ? ['unit' => 1] : []), $r['previous'] ?? []);

            return array_filter($r, fn ($v) => $v !== null && $v !== false && $v !== [] && $v !== '');
        }, $data['results'] ?? []);

        return $data;
    }
}
