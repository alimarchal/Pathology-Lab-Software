<?php

namespace App\Services\Analyzer;

/**
 * ASTM E1394 / LIS2-A2 result transmission. Header (H) gives the delimiters, Order (O) the specimen id (field 3, falling back to
 * field 4 instrument specimen id), Result (R) the analyte (field 3, `^^^CODE`), value (4), unit (5), range (6), abnormal flag (7),
 * status (9). Low-level framing (STX/ETX/checksum/frame digit) is tolerated and stripped; the TCP listener lives elsewhere (Listener\AstmFramer).
 * ASTM carries no binary: a result whose value is a bare image file name (`wbc_hist.png`) is a picture REFERENCE, matched in the instrument's drop folder.
 */
final class AstmE1394Parser implements AnalyzerParser
{
    private const MAX_RECORDS = 5000;

    public function format(): string
    {
        return 'astm';
    }

    public function supports(string $payload): bool
    {
        return (bool) preg_match('/^[\x05\x02\r\n \xEF\xBB\xBF]*[0-7]?H[|!\/;,]/', $payload);
    }

    public function parse(string $payload): ParsedMessage
    {
        $records = $this->records($payload);
        if (count($records) > self::MAX_RECORDS) {
            throw new AnalyzerParseException('ASTM message has too many records.');
        }
        $header = null;
        foreach ($records as $r) {
            if (($r[0] ?? '') === 'H') {
                $header = $r;
                break;
            }
        }
        if ($header === null || strlen($header) < 6) {
            throw new AnalyzerParseException('Missing ASTM header record.');
        }

        $field = $header[1];
        $rep = $header[2];
        $comp = $header[3];
        $esc = $header[4];

        $barcode = null;
        $results = [];
        $images = [];
        $control = null;
        $run = null;

        foreach ($records as $line) {
            $f = explode($field, $line);
            $type = $f[0] ?? '';

            if ($type === 'H') {
                $control = $this->clean($f[9] ?? null, $esc, $field, $comp, $rep) ?? $control;
            } elseif ($type === 'O') {
                $barcode = $this->clean(explode($comp, $f[2] ?? '')[0], $esc, $field, $comp, $rep)
                    ?? $this->clean(explode($comp, $f[3] ?? '')[0], $esc, $field, $comp, $rep);
            } elseif ($type === 'R') {
                $parts = explode($comp, $f[2] ?? '');
                $code = null;
                foreach ([3, 4, 0, 1, 2] as $i) { // ^^^CODE is the standard slot; tolerate ^^^^CODE^1 (Sysmex style), CODE^ and ^^CODE
                    $code = $this->clean($parts[$i] ?? null, $esc, $field, $comp, $rep);
                    if ($code !== null) {
                        break;
                    }
                }
                $value = $this->clean(explode($rep, $f[3] ?? '')[0], $esc, $field, $comp, $rep);
                if ($code === null || $value === null) {
                    continue;
                }
                if (preg_match('/^[\w][\w .\-]{0,100}\.(png|jpe?g|bmp)$/i', $value)) {
                    $images[] = new ParsedImage($barcode, $code, null, $value, strtoupper(pathinfo($value, PATHINFO_EXTENSION)));

                    continue;
                }
                $results[] = new ParsedResult(
                    $barcode, $code, $value,
                    $this->clean($f[4] ?? null, $esc, $field, $comp, $rep),
                    $this->clean($f[6] ?? null, $esc, $field, $comp, $rep),
                    $this->clean($f[5] ?? null, $esc, $field, $comp, $rep),
                    $this->clean($f[8] ?? null, $esc, $field, $comp, $rep),
                );
            }
        }

        return new ParsedMessage('astm', $control, $run, $results, $images);
    }

    /** @return list<string> */
    private function records(string $payload): array
    {
        $payload = str_replace(["\x05", "\x04", "\x06", "\x15"], '', $payload);
        $payload = preg_replace('/[\x03\x17][0-9A-Fa-f]{2}/', "\n", $payload) ?? $payload; // ETX/ETB + 2-char checksum
        $out = [];
        foreach (preg_split('/\r\n|\r|\n|\x03|\x17/', $payload) ?: [] as $line) {
            $line = ltrim($line, "\x02");
            $line = preg_replace('/^[0-7](?=[A-Z]\|)/', '', $line) ?? $line; // frame number
            $line = trim($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }

    private function clean(?string $v, string $esc, string $field, string $comp, string $rep): ?string
    {
        if ($v === null) {
            return null;
        }
        $map = ['F' => $field, 'S' => $comp, 'R' => $rep, 'E' => $esc];
        $v = preg_replace_callback('/'.preg_quote($esc, '/').'([FSRE])'.preg_quote($esc, '/').'/', fn ($m) => $map[$m[1]], $v) ?? $v;
        $v = trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $v) ?? '');

        return $v === '' ? null : mb_substr($v, 0, 2000);
    }
}
