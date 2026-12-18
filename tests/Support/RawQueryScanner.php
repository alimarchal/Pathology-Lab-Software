<?php

namespace Tests\Support;

/**
 * Static scan for raw database calls (DB::table / select / selectOne / update / delete / statement ...) that touch a tenant table
 * (a table with a company_id column) without naming company_id anywhere in the statement or just after it.
 *
 * These calls bypass the Eloquent company scope, so the filter has to be written by hand; this finds the places where nobody wrote it.
 * Legitimate exceptions are listed, with a reason, in tests/Support/raw-query-allowlist.php.
 */
final class RawQueryScanner
{
    public const METHODS = ['table', 'select', 'selectOne', 'update', 'delete', 'statement', 'insert', 'unprepared', 'scalar', 'affectingStatement', 'cursor', 'selectResultSets'];

    /** Lines after a statement that still count as "nearby" when the query is built in steps ($q = DB::table(..); $q->where('company_id', ..)). */
    private const TRAILING_LINES = 14;

    /**
     * @param  list<string>  $tenantTables
     * @return list<array{offset: int, file: string, line: int, function: string, call: string, tables: list<string>, dynamic: bool, text: string}> every raw call on a tenant table that does not mention company_id
     */
    public static function violations(string $root, array $tenantTables, string $basePath): array
    {
        $tenant = array_flip($tenantTables);
        $out = [];

        foreach (self::phpFiles($root) as $path) {
            $rel = ltrim(str_replace($basePath, '', $path), '/');
            $code = (string) file_get_contents($path);
            if (! str_contains($code, 'DB::') && ! str_contains($code, 'DB\\')) {
                continue;
            }
            $lines = explode("\n", $code);
            $tokens = token_get_all($code);
            $n = count($tokens);
            $fnAt = self::functionNames($tokens);
            $offsets = [];
            $pos = 0;
            foreach ($tokens as $ti => $tk) {
                $offsets[$ti] = $pos;
                $pos += strlen(is_array($tk) ? $tk[1] : $tk);
            }

            for ($i = 0; $i < $n; $i++) {
                if (! self::isDbFacade($tokens[$i])) {
                    continue;
                }
                $j = self::next($tokens, $i);
                if ($j === null || ! self::is($tokens[$j], '::', T_DOUBLE_COLON)) {
                    continue;
                }
                $k = self::next($tokens, $j);
                if ($k === null || ! is_array($tokens[$k]) || ! in_array($tokens[$k][1], self::METHODS, true)) {
                    continue;
                }
                $call = $tokens[$k][1];
                [$text, $endLine] = self::statement($tokens, $i);
                $line = $tokens[$i][2];
                $window = $text.self::trailing($lines, $endLine, $tokens, $i);

                [$tables, $dynamic] = self::tables($call, $text, $k, $tokens);
                $touched = array_values(array_filter($tables, fn ($t) => isset($tenant[$t])));
                if ($touched === [] && ! $dynamic) {
                    continue;
                }
                if (str_contains($window, 'company_id') || str_contains($window, 'forCompany(')) {
                    continue;
                }
                // an INSERT cannot leak across tenants: company_id is NOT NULL on every tenant table and the composite foreign keys pin the parents
                // (RawQueryTenantGuardTest asserts both), so only reads, updates and deletes need the filter
                if (self::isPureInsert($call, $text)) {
                    continue;
                }

                $out[] = ['offset' => $offsets[$i], 'file' => $rel, 'line' => $line, 'function' => $fnAt[$i] ?? '(file)', 'call' => 'DB::'.$call, 'tables' => $touched, 'dynamic' => $dynamic, 'text' => self::squash($text)];
            }
        }

        return $out;
    }

    private static function isPureInsert(string $call, string $text): bool
    {
        if ($call === 'insert' || $call === 'insertGetId') {
            return true;
        }
        if ($call === 'table') {
            return (bool) preg_match('/->(insert|insertOrIgnore|insertGetId|upsert)\(/', $text) && ! preg_match('/->(update|delete|where|whereIn|get|first|value|pluck|count|exists)\(/', $text);
        }

        return (bool) preg_match('/^\s*[\'"]\s*INSERT\s/i', ltrim(substr($text, (int) strpos($text, '(') + 1))) && ! preg_match('/\bSELECT\b/i', $text);
    }

    /** @return iterable<string> */
    private static function phpFiles(string $root): iterable
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $files[] = $f->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function isDbFacade(mixed $t): bool
    {
        if (! is_array($t)) {
            return false;
        }

        return ($t[0] === T_STRING && $t[1] === 'DB') || (in_array($t[0], [T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true) && (str_ends_with($t[1], '\\DB') || $t[1] === 'DB'));
    }

    private static function is(mixed $t, string $char, int $id): bool
    {
        return is_array($t) ? $t[0] === $id : $t === $char;
    }

    private static function next(array $tokens, int $i): ?int
    {
        for ($j = $i + 1; $j < count($tokens); $j++) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $j;
        }

        return null;
    }

    /** Enclosing function / method name for each token index (innermost named function). @return array<int, string> */
    private static function functionNames(array $tokens): array
    {
        $map = [];
        $stack = [];   // [name, braceDepthAtOpen]
        $depth = 0;
        $pending = null;
        $n = count($tokens);

        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && $t[0] === T_FUNCTION) {
                $j = self::next($tokens, $i);
                if ($j !== null && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $pending = $tokens[$j][1];
                } elseif ($j !== null && $tokens[$j] === '&') {
                    $j = self::next($tokens, $j);
                    $pending = ($j !== null && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) ? $tokens[$j][1] : null;
                }
            }
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($pending !== null && $t === '{') {
                    $stack[] = [$pending, $depth];
                    $pending = null;
                }
            } elseif ($t === '}') {
                if ($stack !== [] && end($stack)[1] === $depth) {
                    array_pop($stack);
                }
                $depth--;
            } elseif ($t === ';' && $pending !== null) {
                $pending = null;   // abstract / interface method
            }
            $map[$i] = $stack === [] ? '(class)' : end($stack)[0];
        }

        return $map;
    }

    /** Text of the statement that starts at $start (the DB token), up to the `;` / unmatched closer. @return array{0: string, 1: int} text, last line */
    private static function statement(array $tokens, int $start): array
    {
        $depth = 0;
        $text = '';
        $line = $tokens[$start][2];
        $n = count($tokens);

        for ($i = $start; $i < $n; $i++) {
            $t = $tokens[$i];
            $s = is_array($t) ? $t[1] : $t;
            if (is_array($t)) {
                $line = $t[2] + substr_count($t[1], "\n");
            }
            if (in_array($s, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($s, [')', ']', '}'], true)) {
                $depth--;
                if ($depth < 0) {
                    break;
                }
            } elseif ($s === ';' && $depth === 0) {
                break;
            }
            $text .= $s;
        }

        return [$text, $line];
    }

    /** When the query is assigned to a variable and finished in later statements, the following lines count as "nearby". */
    private static function trailing(array $lines, int $endLine, array $tokens, int $start): string
    {
        // walk back over whitespace: an assignment `$q = DB::table(...)` / `return`-less builder
        $p = $start - 1;
        while ($p >= 0 && is_array($tokens[$p]) && $tokens[$p][0] === T_WHITESPACE) {
            $p--;
        }
        $assigned = $p >= 0 && $tokens[$p] === '=';
        $argument = false;
        if (! $assigned) {
            return '';
        }

        return implode("\n", array_slice($lines, $endLine, self::TRAILING_LINES)).($argument ? '' : '');
    }

    /** @return array{0: list<string>, 1: bool} tables named by the call, and whether the table is not a literal */
    private static function tables(string $call, string $text, int $methodIdx, array $tokens): array
    {
        $tables = [];
        $dynamic = false;

        if ($call === 'table') {
            $a = self::next($tokens, self::next($tokens, $methodIdx) ?? $methodIdx);
            if ($a !== null && is_array($tokens[$a]) && $tokens[$a][0] === T_CONSTANT_ENCAPSED_STRING) {
                $tables[] = self::bare(trim($tokens[$a][1], '\'"'));
            } else {
                $dynamic = true;
            }
            if (preg_match_all('/->(?:join|leftJoin|rightJoin|crossJoin|joinSub|from|fromSub)\(\s*[\'"]([A-Za-z0-9_.]+)/', $text, $m)) {
                foreach ($m[1] as $t) {
                    $tables[] = self::bare($t);
                }
            }
        } else {
            // raw SQL in the string argument(s)
            if (preg_match_all('/\b(?:FROM|JOIN|UPDATE|INTO|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?)\s+(?:ONLY\s+)?"?([a-z_][a-z0-9_]*)"?/i', $text, $m)) {
                foreach ($m[1] as $t) {
                    $tables[] = strtolower($t);
                }
            }
            if (preg_match_all('/->(?:join|leftJoin|rightJoin|from)\(\s*[\'"]([A-Za-z0-9_.]+)/', $text, $m)) {
                foreach ($m[1] as $t) {
                    $tables[] = self::bare($t);
                }
            }
        }

        return [array_values(array_unique($tables)), $dynamic];
    }

    private static function bare(string $t): string
    {
        $t = preg_split('/\s+as\s+/i', $t)[0];
        $t = explode(' ', trim($t))[0];

        return strtolower(str_contains($t, '.') ? substr($t, strrpos($t, '.') + 1) : $t);
    }

    private static function squash(string $s): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $s)), 0, 200);
    }
}
