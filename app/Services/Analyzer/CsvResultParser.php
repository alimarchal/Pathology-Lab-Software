<?php

namespace App\Services\Analyzer;

/** Fallback for instruments with no interface: a CSV export with a header row `barcode,code,value[,unit,flag,run_id]`. */
final class CsvResultParser implements AnalyzerParser
{
    private const MAX_ROWS = 5000;

    public function format(): string
    {
        return 'file';
    }

    public function supports(string $payload): bool
    {
        return (bool) preg_match('/^\s*"?barcode"?\s*[,;]/i', ltrim($payload, "\xEF\xBB\xBF"));
    }

    public function parse(string $payload): ParsedMessage
    {
        $payload = ltrim($payload, "\xEF\xBB\xBF");
        $lines = preg_split('/\r\n|\r|\n/', trim($payload)) ?: [];
        if (count($lines) > self::MAX_ROWS + 1) {
            throw new AnalyzerParseException('CSV has too many rows (max '.self::MAX_ROWS.').');
        }
        $sep = str_contains($lines[0] ?? '', ';') && ! str_contains($lines[0] ?? '', ',') ? ';' : ',';
        $head = array_map(fn ($h) => strtolower(trim((string) $h)), str_getcsv(array_shift($lines) ?? '', $sep));
        foreach (['barcode', 'code', 'value'] as $required) {
            if (! in_array($required, $head, true)) {
                throw new AnalyzerParseException("CSV is missing the \"{$required}\" column.");
            }
        }

        $results = [];
        $run = null;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $sep);
            $row = [];
            foreach ($head as $i => $name) {
                $v = isset($cells[$i]) ? trim((string) $cells[$i]) : '';
                $row[$name] = $v === '' ? null : mb_substr($v, 0, 2000);
            }
            if ($row['code'] === null || $row['value'] === null) {
                continue;
            }
            $run ??= $row['run_id'] ?? null;
            $results[] = new ParsedResult($row['barcode'], $row['code'], $row['value'], $row['unit'] ?? null, $row['flag'] ?? null, null, null);
        }

        return new ParsedMessage('file', null, $run, $results);
    }
}
