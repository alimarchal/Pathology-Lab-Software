<?php

namespace App\Services\Ops\Import;

use RuntimeException;

/** A CSV file as headers + rows (BOM stripped, delimiter detected: , ; or tab, blank lines skipped, cells trimmed). */
final class CsvTable
{
    /** @param  list<string>  $headers @param  list<array{line: int, cells: list<string>}>  $rows */
    private function __construct(public readonly array $headers, public readonly array $rows, public readonly string $sha256) {}

    public static function fromFile(string $path, ?int $maxRows = null): self
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException("Cannot read {$path}.");
        }

        return self::fromString($bytes, $maxRows);
    }

    public static function fromString(string $bytes, ?int $maxRows = null): self
    {
        $maxRows ??= (int) config('import.max_rows', 100000);
        $sha = hash('sha256', $bytes);
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'); // an Excel "CSV" saved in the local code page
        }

        $first = strtok($bytes, "\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $h = fopen('php://temp', 'r+');
        fwrite($h, $bytes);
        rewind($h);

        $headers = null;
        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($h, 0, $delimiter, '"', '\\')) !== false) {
            $line++;
            $cells = array_map(fn ($c) => trim((string) $c), $cells);
            if ($cells === [''] || implode('', $cells) === '') {
                continue;
            }
            if ($headers === null) {
                $headers = $cells;

                continue;
            }
            if (count($rows) >= $maxRows) {
                fclose($h);

                throw new RuntimeException("The file has more than {$maxRows} rows. Split it, or raise IMPORT_MAX_ROWS.");
            }
            $rows[] = ['line' => $line, 'cells' => $cells];
        }
        fclose($h);

        if ($headers === null) {
            throw new RuntimeException('The file is empty: the first row must be the column headers.');
        }

        return new self($headers, $rows, $sha);
    }

    /** @param  array<string, string>  $mapping  field => header @return array<string, ?string> field => cell value (null when empty or unmapped) */
    public function mapRow(array $row, array $mapping): array
    {
        $index = array_flip($this->headers);
        $out = [];
        foreach ($mapping as $field => $header) {
            $i = $index[$header] ?? null;
            $v = $i === null ? null : ($row['cells'][$i] ?? null);
            $out[$field] = $v === null || $v === '' ? null : $v;
        }

        return $out;
    }
}
