<?php

namespace App\Services\Reports;

/**
 * print_notes.body is plain text. Conventions (so a lab can write notes without HTML):
 *   - "Note: ...", "Interpretation: ...", "Comments: ...", "Advice: ..." at the start become a bold label.
 *   - consecutive lines containing "|" form a bordered table (first line = header when the next line is "---|---").
 * Everything is escaped on render; nothing here produces HTML.
 */
final class NoteParser
{
    private const LABELS = ['note', 'notes', 'interpretation', 'comments', 'comment', 'advice', 'recommendation', 'remarks', 'clinical significance'];

    /** @return list<array{label: ?string, body: string, table: ?array{head: list<string>, rows: list<list<string>>}}> */
    public static function parse(string $body): array
    {
        $lines = preg_split('/\R/u', trim($body)) ?: [];
        $out = [];
        $text = [];
        $tableLines = [];
        $label = null;

        $flushText = function () use (&$text, &$out, &$label): void {
            $joined = trim(implode("\n", $text));

            if ($joined !== '') {
                $out[] = ['label' => $label, 'body' => $joined, 'table' => null];
                $label = null;
            }

            $text = [];
        };

        $flushTable = function () use (&$tableLines, &$out, &$text, &$label): void {
            if ($tableLines === []) {
                return;
            }

            $rows = array_map(fn ($l) => array_map('trim', explode('|', trim($l, " \t|"))), $tableLines);
            $head = [];

            if (isset($rows[1]) && preg_match('/^[\s:|-]+$/', implode('|', $rows[1])) && str_contains(implode('', $rows[1]), '-')) {
                $head = $rows[0];
                $rows = array_slice($rows, 2);
            }

            $intro = trim(implode("\n", $text));
            $text = [];
            $out[] = ['label' => $label, 'body' => $intro, 'table' => ['head' => $head, 'rows' => array_values($rows)]];
            $label = null;
            $tableLines = [];
        };

        foreach ($lines as $i => $line) {
            if (substr_count($line, '|') >= 1 && trim($line) !== '') {
                $tableLines[] = $line;

                continue;
            }

            $flushTable();

            if ($i === 0 && preg_match('/^\s*([A-Za-z ]{3,25})\s*:\s*(.*)$/u', $line, $m) && in_array(strtolower(trim($m[1])), self::LABELS, true)) {
                $label = ucfirst(trim($m[1]));
                $line = $m[2];
            }

            $text[] = $line;
        }

        $flushTable();
        $flushText();

        return $out;
    }
}
