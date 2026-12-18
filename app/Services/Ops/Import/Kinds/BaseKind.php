<?php

namespace App\Services\Ops\Import\Kinds;

use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\ImportKind;
use App\Services\Ops\Import\RowResult;

abstract class BaseKind implements ImportKind
{
    public function prepare(ImportContext $ctx): void {}

    public function finish(array $rows, ImportContext $ctx): array
    {
        return [];
    }

    /** Day-first dates (Pakistan): 31/12/2024, 31-12-2024, 2024-12-31, 31 Dec 2024. Returns Y-m-d or null when it is not a real date. */
    public static function date(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        $y = $m = $d = null;

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T].*)?$/', $v, $x)) {
            [, $y, $m, $d] = $x;
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $v, $x)) {
            [, $d, $m, $y] = $x;
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2})$/', $v, $x)) {
            [, $d, $m, $y] = $x;
            $y = (int) $y > (int) now()->format('y') ? 1900 + (int) $y : 2000 + (int) $y;
        } elseif (preg_match('/^(\d{1,2})[ -]([A-Za-z]{3,9})[ -,]*(\d{4})$/', $v, $x)) {
            $mon = array_search(strtolower(substr($x[2], 0, 3)), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);
            if ($mon === false) {
                return null;
            }
            [$d, $m, $y] = [$x[1], $mon + 1, $x[3]];
        } else {
            return null;
        }

        return checkdate((int) $m, (int) $d, (int) $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;
    }

    protected static function normHeader(string $h): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($h)), '_');
    }

    protected function ok(RowResult $r): bool
    {
        return $r->errors === [];
    }
}
