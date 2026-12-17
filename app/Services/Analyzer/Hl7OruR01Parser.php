<?php

namespace App\Services\Analyzer;

/**
 * HL7 v2.x ORU^R01 (unsolicited observation result). Reads MSH-10 (control id), OBR-3/OBR-2/SPM-2 (specimen / sample barcode),
 * OBX-3.1 (analyte code), OBX-5 (value), OBX-6 (unit), OBX-7 (range), OBX-8 (abnormal flag), OBX-11 (status). Only numeric/string/coded
 * OBX types are accepted; embedded documents (ED/RP) are ignored.
 */
final class Hl7OruR01Parser implements AnalyzerParser
{
    private const MAX_SEGMENTS = 5000;

    public function format(): string
    {
        return 'hl7';
    }

    public function supports(string $payload): bool
    {
        return str_starts_with(ltrim($payload, "\x0b\r\n \xEF\xBB\xBF"), 'MSH');
    }

    public function parse(string $payload): ParsedMessage
    {
        $payload = trim($payload, "\x0b\x1c\r\n \xEF\xBB\xBF");
        $segments = preg_split('/\r\n|\r|\n/', $payload) ?: [];
        if (count($segments) > self::MAX_SEGMENTS) {
            throw new AnalyzerParseException('HL7 message has too many segments.');
        }
        $msh = $segments[0] ?? '';
        if (! str_starts_with($msh, 'MSH') || strlen($msh) < 8) {
            throw new AnalyzerParseException('Missing MSH segment.');
        }

        $field = $msh[3];
        $enc = substr($msh, 4, 4);
        $comp = $enc[0] ?? '^';
        $rep = $enc[1] ?? '~';
        $esc = $enc[2] ?? '\\';
        $sub = $enc[3] ?? '&';

        // MSH is special: MSH-1 is the separator itself, so fields shift by one.
        $mshFields = explode($field, $msh);
        $type = $mshFields[8] ?? '';
        $typeParts = explode($comp, $type);
        if (strtoupper($typeParts[0] ?? '') !== 'ORU' || (isset($typeParts[1]) && strtoupper($typeParts[1]) !== 'R01' && $typeParts[1] !== '')) {
            throw new AnalyzerParseException('Only ORU^R01 messages are supported.');
        }
        $controlId = $this->clean($mshFields[9] ?? null, $esc, $field, $comp, $rep, $sub);

        $barcode = null;
        $run = null;
        $results = [];

        foreach (array_slice($segments, 1) as $line) {
            if (strlen($line) < 4) {
                continue;
            }
            $name = substr($line, 0, 3);
            $f = explode($field, $line);

            if ($name === 'OBR') {
                $barcode = $this->clean($f[3] ?? null, $esc, $field, $comp, $rep, $sub) ?? $this->clean($f[2] ?? null, $esc, $field, $comp, $rep, $sub);
                $run ??= $this->clean($f[18] ?? null, $esc, $field, $comp, $rep, $sub);
            } elseif ($name === 'SPM') {
                $barcode = $this->clean($f[2] ?? null, $esc, $field, $comp, $rep, $sub) ?? $barcode;
            } elseif ($name === 'OBX') {
                $type = strtoupper(explode($comp, $f[2] ?? '')[0]);
                if (! in_array($type, ['NM', 'ST', 'TX', 'CE', 'CWE', 'SN', ''], true)) {
                    continue;
                }
                $code = $this->clean(explode($comp, $f[3] ?? '')[0], $esc, $field, $comp, $rep, $sub);
                $raw = $f[5] ?? '';
                // SN (structured numeric) arrives as comparator^num; flatten to "<5".
                $value = $type === 'SN' ? implode('', array_slice(explode($comp, $raw), 0, 2)) : explode($rep, $raw)[0];
                $value = $this->clean($type === 'CE' || $type === 'CWE' ? (explode($comp, $value)[1] ?? explode($comp, $value)[0]) : $value, $esc, $field, $comp, $rep, $sub);
                if ($code === null || $value === null) {
                    continue;
                }
                $results[] = new ParsedResult(
                    $barcode, $code, $value,
                    $this->clean(explode($comp, $f[6] ?? '')[0], $esc, $field, $comp, $rep, $sub),
                    $this->clean($f[8] ?? null, $esc, $field, $comp, $rep, $sub),
                    $this->clean($f[7] ?? null, $esc, $field, $comp, $rep, $sub),
                    $this->clean($f[11] ?? null, $esc, $field, $comp, $rep, $sub),
                );
            }
        }

        return new ParsedMessage('hl7', $controlId, $run, $results);
    }

    private function clean(?string $v, string $esc, string $field, string $comp, string $rep, string $sub): ?string
    {
        if ($v === null) {
            return null;
        }
        $map = ['F' => $field, 'S' => $comp, 'T' => $sub, 'R' => $rep, 'E' => $esc];
        $v = preg_replace_callback('/'.preg_quote($esc, '/').'([FSTRE])'.preg_quote($esc, '/').'/', fn ($m) => $map[$m[1]], $v) ?? $v;
        $v = trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $v) ?? '');

        return $v === '' ? null : mb_substr($v, 0, 2000);
    }
}
