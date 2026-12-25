<?php

namespace App\Support\Database\MariaDb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The application writes its raw SQL for PostgreSQL; on MariaDB every statement passes through here first. Only the constructs the
 * code base really uses are covered. Anything else reaches MariaDB unchanged and fails loudly, never silently.
 *
 * Literals are lifted out before any rule runs, so text inside quotes is never rewritten.
 */
final class SqlTranslator
{
    private const NEEDS_WORK = '/\\\\|::|\bilike\b|\bfilter\s*\(|date_trunc|current_schema|gen_random_uuid|at time zone|\binterval\b|to_char|\bextract\s*\(|string_agg|\bany\s*\(|unnest|jsonb_|->|on conflict|nulls (?:first|last)|\blateral\b|advisory|make_interval|distinct from|\bnow\(\)|for (?:no key |key )?(?:update|share)|collate "C"|~|distinct on|\bcondition\b|\bas\s+(?:lines|rank|rows|groups|key)\b|^\s*analyze|^\s*update\s.*\sfrom\s|\bformat\s*\(|:[a-z]\w*|\bbtrim\b|\bE\'/is';

    private const OPERAND = '(?:§\d+§|\?\d*|[a-z_][\w$]*(?:\.(?:[a-z_][\w$]*|`[^`]+`))*|`[^`]+`(?:\.`[^`]+`)*)';

    /** @var array<string, array{0: string, 1: list<int>}> translated text and, for each placeholder in it, the number of its binding */
    private array $cache = [];

    /** @var list<string> */
    private array $literals = [];

    /** @param  bool  $zoneNames  the server knows zone names (mysql.time_zone_name is filled); otherwise today's offset is used */
    public function __construct(private readonly bool $zoneNames = false) {}

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return array{0: string, 1: array<int|string, mixed>}
     */
    public function translate(string $sql, array $bindings = []): array
    {
        if (! preg_match(self::NEEDS_WORK, $sql)) {
            return [$sql, $bindings];
        }
        if ($bindings !== [] && ! array_is_list($bindings)) {
            [$sql, $bindings] = $this->positional($sql, $bindings);
        }
        if (stripos($sql, 'at time zone') !== false) {
            $bindings = array_map($this->zone(...), $bindings);
        }
        [$sql, $bindings] = $this->expandArrays($sql, $bindings);
        if (count($this->cache) > 2000) {
            $this->cache = [];
        }

        [$translated, $order] = $this->cache[$sql] ??= $this->rewrite($sql);
        // a rewrite may move or repeat a placeholder: its value goes along
        if ($bindings !== [] && array_is_list($bindings) && $order !== array_keys($bindings)) {
            $bindings = array_map(fn (int $n) => $bindings[$n] ?? null, $order);
        }

        return [$translated, $bindings];
    }

    /** PDO's MariaDB driver cannot use one named placeholder twice; PostgreSQL's can. */
    private function positional(string $sql, array $bindings): array
    {
        $out = [];
        $sql = $this->outsideLiterals($sql, function (string $s) use ($bindings, &$out) {
            return preg_replace_callback('/(?<![:\w]):([a-z_]\w*)/i', function ($m) use ($bindings, &$out) {
                if (! array_key_exists($m[1], $bindings) && ! array_key_exists(':'.$m[1], $bindings)) {
                    return $m[0];
                }
                $out[] = $bindings[$m[1]] ?? $bindings[':'.$m[1]] ?? null;

                return '?';
            }, $s);
        });

        return [$sql, $out];
    }

    /** `= ANY(?::uuid[])` and `IN (SELECT unnest(?::uuid[]))` with the array literal '{a,b}' become plain lists. */
    private function expandArrays(string $sql, array $bindings): array
    {
        if (! preg_match('/\?::\w+\[\]/', $sql)) {
            return [$sql, $bindings];
        }
        $n = -1;
        $out = [];
        $sql = $this->outsideLiterals($sql, function (string $s) use (&$n, &$out, $bindings) {
            return preg_replace_callback('/(=\s*any\s*\(|<>\s*all\s*\(|\(\s*select\s+unnest\()?\?(::\w+\[\]\s*\))?(\s*\))?/i', function ($m) use (&$n, &$out, $bindings) {
                $n++;
                $value = $bindings[$n] ?? null;
                $lead = $m[1] ?? '';
                if ($lead === '' || ($m[2] ?? '') === '') {
                    $out[] = $value;

                    return $m[0];
                }
                $items = is_array($value) ? array_values($value) : array_values(array_filter(explode(',', trim((string) $value, '{}')), fn ($v) => $v !== ''));
                $items = array_map(fn ($v) => is_string($v) ? trim($v, '"') : $v, $items);
                array_push($out, ...$items);
                $list = '('.($items === [] ? 'SELECT NULL FROM DUAL WHERE FALSE' : implode(', ', array_fill(0, count($items), '?'))).')'; // NOT IN an empty list is true, NOT IN (NULL) is not

                return match (strtolower($lead[0])) {
                    '=' => 'IN '.$list.($m[3] ?? ''),
                    '<' => 'NOT IN '.$list.($m[3] ?? ''),
                    default => $list, // the closing bracket of the subquery is swallowed with it
                };
            }, $s);
        });

        return [$sql, $out];
    }

    private function zone(mixed $value): mixed
    {
        if ($this->zoneNames || ! is_string($value) || ! preg_match('#^(UTC|[A-Z][A-Za-z]+/[A-Za-z_/+-]+)$#', $value) || ! in_array($value, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return $value;
        }

        return (new DateTimeImmutable('now', new DateTimeZone($value)))->format('P');
    }

    /** @return array{0: string, 1: list<int>} */
    private function rewrite(string $sql): array
    {
        $n = 0;
        $sql = preg_replace_callback('/\?/', function () use (&$n) {
            return '?'.$n++;
        }, $this->mask($sql));

        $sql = $this->advisoryLock($sql);
        $sql = $this->lateral($sql);
        $sql = $this->updateFrom($sql);
        $sql = $this->aggregates($sql);
        $sql = $this->times($sql);
        $sql = $this->dates($this->casts($sql));
        $sql = $this->distinctOn($sql);
        $sql = $this->json($sql);

        $sql = preg_replace([
            '/=\s*any\s*\(\s*array\s*\(\s*(select\b)/i',
            '/\bcurrent_schema\(\)/i',
            '/\bgen_random_uuid\(\)/i',
            '/\bnow\(\)/i',
            '/\s+~\*\s*(\?\d*|§\d+§)/',
            '/\s+~\s*(\?\d*|§\d+§)/',
            '/(?<![\w.`])condition(?![\w`(])/i',
            '/\bas\s+(lines|rank|rows|groups|key)\b/i',
            '/^\s*analyze\s+(?!table\b)([\w, ]+?)\s*$/i',
            '/\bis not distinct from\b/i',
            '/\bbtrim\s*\(/i',
            '/\bfor no key update\b/i',
            '/\bfor (?:key )?share\b/i',
            '/\s+collate "C"/i',
            '/\bdesc nulls last\b/i',
            '/\bon conflict\s*(?:\(([\w`]+)[^)]*\))?\s*do nothing\b/i',
        ], [
            'IN ((SELECT', 'database()', 'uuid()', 'now(6)', ' REGEXP CONCAT('.$this->literal("'(?i)'").', $1)', ' REGEXP $1', '`condition`', 'AS `$1`', 'ANALYZE TABLE $1', '<=>', 'trim(', 'FOR UPDATE', 'LOCK IN SHARE MODE', '', 'DESC', '§IGNORE§$1',
        ], $sql);
        $sql = preg_replace('/IN \(\(SELECT/', 'IN (SELECT', $this->dropOneBracket($sql, 'IN ((SELECT'));
        // conflicting rows are skipped, every other error still surfaces (INSERT IGNORE would hide those too)
        $sql = preg_replace_callback('/§IGNORE§([\w`]*)/', fn ($m) => 'ON DUPLICATE KEY UPDATE '.($c = $m[1] !== '' ? $m[1] : 'id').' = '.$c, $sql);
        $sql = preg_replace_callback('/('.self::OPERAND.'|\))\s+is distinct from\s+('.self::OPERAND.')/i', fn ($m) => $m[1] === ')' ? ') <=> '.$m[2].' IS FALSE' : '(NOT ('.$m[1].' <=> '.$m[2].'))', $sql);
        while (preg_match('/\s+(?:asc\s+)?nulls last\b/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            [$from, $value] = $this->operandBefore($sql, $m[0][1]);
            $sql = substr($sql, 0, $from)."{$value} IS NULL, {$value}".substr($sql, $m[0][1] + strlen($m[0][0]));
        }
        while (preg_match('/\s+desc\s+nulls first\b/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            [$from, $value] = $this->operandBefore($sql, $m[0][1]);
            $sql = substr($sql, 0, $from)."{$value} IS NULL DESC, {$value} DESC".substr($sql, $m[0][1] + strlen($m[0][0]));
        }
        $sql = preg_replace('/\s+nulls first\b/i', '', $sql);
        $sql = $this->ilike($sql);

        preg_match_all('/\?(\d+)/', $sql, $order);

        return [$this->unmask(preg_replace('/\?\d+/', '?', $sql)), array_map(intval(...), $order[1])];
    }

    /** Held until the transaction ends, like pg_advisory_xact_lock: MariaDbConnection releases it. */
    private function advisoryLock(string $sql): string
    {
        return preg_replace('/select\s+pg_advisory_xact_lock\s*\(\s*hashtextextended\s*\(\s*(\?\d*)\s*,\s*(\d+)\s*\)\s*\)/i', 'SELECT GET_LOCK(CONCAT($2, md5($1)), 50) AS lab_lock', $sql);
    }

    /** `JOIN LATERAL (SELECT expr AS c FROM ...) x ON true`: each x.c becomes a scalar subquery (all uses return at most one row). */
    private function lateral(string $sql): string
    {
        while (preg_match('/\b(left\s+)?(?:inner\s+)?join\s+lateral\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            $start = $m[0][1];
            $open = $start + strlen($m[0][0]) - 1;
            $close = $this->closing($sql, $open);
            $body = trim(substr($sql, $open + 1, $close - $open - 1));
            if (! preg_match('/\G\s*(?:as\s+)?[`"]?(\w+)[`"]?\s+on\s+(?:true|\(?1\s*=\s*1\)?)/i', $sql, $tail, 0, $close + 1) || ! preg_match('/^select\s/i', $body)) {
                return $sql;
            }
            $from = $this->topLevel($body, 'from');
            $columns = $this->split(substr($body, 7, $from - 7));
            $rest = substr($body, $from);
            $sql = substr($sql, 0, $start).substr($sql, $close + 1 + strlen($tail[0]));
            $sql = $this->nameColumnsOf($sql, $tail[1]);
            $scalar = null;
            foreach ($columns as $column) {
                if (! preg_match('/^(.*?)(?:\s+as\s+[`"]?(\w+)[`"]?|(?<=\.)[`"]?(\w+)[`"]?)$/is', $column, $c)) {
                    preg_match('/^()()[`"]?(\w+)[`"]?$/', $column, $c);
                }
                $name = ($c[2] ?? '') !== '' ? $c[2] : ($c[3] ?? '');
                $expr = ($c[2] ?? '') !== '' ? $c[1] : $column;
                $scalar = "(SELECT {$expr} {$rest})";
                $sql = preg_replace_callback('/(?<![\w`"])[`"]?'.$tail[1].'[`"]?\.[`"]?'.$name.'[`"]?(?![\w])/', fn () => $scalar, $sql);
            }
            if (trim($m[1][0] ?? '') === '' && $scalar !== null) {
                $where = $this->topLevel($sql, 'where'); // an inner lateral join drops rows without a match
                $sql = substr($sql, 0, $where + 5)." {$scalar} IS NOT NULL AND".substr($sql, $where + 5);
            }
        }

        return $sql;
    }

    /** `UPDATE a SET x = b.y FROM b WHERE ...` names all its tables up front in MariaDB. */
    private function updateFrom(string $sql): string
    {
        if (! preg_match('/^\s*update\s+((\w+)(?:\s+(?:as\s+)?(?!set\b)(\w+))?)\s+set\s+/i', $sql, $m)) {
            return $sql;
        }
        $from = $this->topLevel($sql, 'from');
        $where = $this->topLevel($sql, 'where');
        if ($from > $where || $from === strlen($sql)) {
            return $sql;
        }
        $own = ($m[3] ?? '') !== '' ? $m[3] : $m[2];
        $set = array_map(fn (string $part) => "{$own}.{$part}", $this->split(substr($sql, strlen($m[0]), $from - strlen($m[0]))));

        return "UPDATE {$m[1]}, ".trim(substr($sql, $from + 4, $where - $from - 4)).' SET '.implode(', ', $set).' '.substr($sql, $where);
    }

    /** `select x.at` keeps its name when the subquery takes its place. */
    private function nameColumnsOf(string $sql, string $alias): string
    {
        if (! preg_match('/^\s*select\s+/i', $sql, $m)) {
            return $sql;
        }
        $from = $this->topLevel($sql, 'from');
        $items = array_map(
            fn (string $item) => preg_replace('/^[`"]?'.$alias.'[`"]?\.[`"]?(\w+)[`"]?$/', '$0 AS `$1`', $item),
            $this->split(substr($sql, strlen($m[0]), $from - strlen($m[0]))),
        );

        return $m[0].implode(', ', $items).' '.substr($sql, $from);
    }

    private function aggregates(string $sql): string
    {
        // agg(x) FILTER (WHERE c) -> agg(CASE WHEN c THEN x END)
        while (preg_match('/\)\s*filter\s*\(\s*where\b/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            $close = $m[0][1];
            $open = $this->opening($sql, $close);
            $filterOpen = strpos($sql, '(', $close);
            $filterClose = $this->closing($sql, $filterOpen);
            $condition = trim(preg_replace('/^\s*where\b/i', '', substr($sql, $filterOpen + 1, $filterClose - $filterOpen - 1)));
            $args = trim(substr($sql, $open + 1, $close - $open - 1));
            $distinct = preg_match('/^distinct\s+/i', $args, $d) ? 'DISTINCT ' : '';
            $args = $args === '*' ? '1' : substr($args, strlen($d[0] ?? ''));
            $sql = substr($sql, 0, $open + 1)."{$distinct}CASE WHEN {$condition} THEN {$args} END)".substr($sql, $filterClose + 1);
        }

        $sql = $this->call($sql, 'string_agg', function (string $inner) {
            $order = $this->topLevel($inner, 'order by');
            $tail = $order < strlen($inner) ? ' '.trim(substr($inner, $order)) : '';
            [$value, $separator] = $this->split(substr($inner, 0, $order));

            return "GROUP_CONCAT({$value}{$tail} SEPARATOR {$separator})";
        });

        return $this->call($sql, 'format', function (string $inner) {
            $args = $this->split($inner);
            $pieces = explode('%s', trim($this->literals[(int) trim(array_shift($args), '§')], "'"));
            $out = [];
            foreach ($pieces as $i => $piece) {
                if ($i > 0) {
                    $out[] = 'COALESCE(CAST('.$args[$i - 1]." AS char), '')"; // cast first: '' is no uuid or date, and one NULL would empty the whole text
                }
                if ($piece !== '') {
                    $out[] = $this->literal("'{$piece}'");
                }
            }

            return 'CONCAT('.implode(', ', $out).')';
        });
    }

    private function times(string $sql): string
    {
        $sql = preg_replace_callback('/make_interval\(\s*(\w+?)s?\s*=>\s*([^()]+)\)/i', fn ($m) => 'INTERVAL '.trim($m[2]).' '.strtoupper(['min' => 'minute', 'sec' => 'second'][strtolower($m[1])] ?? $m[1]), $sql);
        $sql = preg_replace_callback('/(\([^()]*\)|[\w.]+)\s*\*\s*interval\s+§(\d+)§/i', fn ($m) => 'INTERVAL '.$m[1].' '.$this->unit((int) $m[2])[1], $sql);
        $sql = preg_replace_callback('/\binterval\s+§(\d+)§/i', fn ($m) => 'INTERVAL '.implode(' ', $this->unit((int) $m[1])), $sql);

        $sql = preg_replace('/\((INTERVAL [^()]+ [A-Z]+)\)/', '$1', $sql); // no brackets allowed around an interval

        // zone first: both a cast and date_trunc wrap it
        while (preg_match('/\s+at time zone\s+('.self::OPERAND.')/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            [$from, $operand] = $this->operandBefore($sql, $m[0][1]);
            $sql = substr($sql, 0, $from)."CONVERT_TZ({$operand}, '+00:00', {$m[1][0]})".substr($sql, $m[0][1] + strlen($m[0][0]));
        }
        $sql = $this->call($sql, 'date_trunc', function (string $inner) {
            [$unit, $value] = $this->split($inner);

            return match (trim($this->literals[(int) trim($unit, '§')], "'")) {
                'day' => "DATE({$value})",
                'week' => "DATE_SUB(DATE({$value}), INTERVAL WEEKDAY({$value}) DAY)",
                'month' => "CAST(DATE_FORMAT({$value}, ".$this->literal("'%Y-%m-01'").') AS date)',
                'year' => "CAST(DATE_FORMAT({$value}, ".$this->literal("'%Y-01-01'").') AS date)',
            };
        });
        $sql = $this->call($sql, 'to_char', function (string $inner) {
            [$value, $format] = $this->split($inner);

            return "DATE_FORMAT({$value}, ".$this->literal(strtr($this->literals[(int) trim($format, '§')], ['YYYY' => '%Y', 'YY' => '%y', 'MM' => '%m', 'DD' => '%d', 'HH24' => '%H', 'MI' => '%i', 'SS' => '%s', 'Mon' => '%b'])).')';
        });

        return $this->call($sql, 'extract', function (string $inner) {
            if (! preg_match('/^\s*epoch\s+from\s+(.*)$/is', $inner, $m)) {
                return "EXTRACT({$inner})";
            }
            $value = trim($m[1]);
            while (str_starts_with($value, '(') && $this->closing($value, 0) === strlen($value) - 1) {
                $value = trim(substr($value, 1, -1));
            }
            $parts = $this->split($value, '-');

            return count($parts) === 2 ? "(TIMESTAMPDIFF(MICROSECOND, {$parts[1]}, {$parts[0]}) / 1000000)" : "UNIX_TIMESTAMP({$value})";
        });
    }

    private function casts(string $sql): string
    {
        while (preg_match('/::\s*(character varying|double precision|timestamp with time zone|\w+)(\(\s*\d+\s*(?:,\s*\d+\s*)?\))?(\[\])?/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            [$from, $operand] = $this->operandBefore($sql, $m[0][1]);
            $size = $m[2][0] ?? '';
            $to = match (strtolower($m[1][0])) {
                'text', 'varchar', 'character varying' => "CAST({$operand} AS char)",
                'int', 'integer', 'bigint', 'smallint' => "CAST({$operand} AS signed)",
                'numeric', 'decimal' => $size === '' ? $operand : "CAST({$operand} AS decimal{$size})",
                'date' => "CAST({$operand} AS date)",
                'time' => "CAST({$operand} AS time)",
                'timestamptz', 'timestamp', 'timestamp with time zone' => "CAST({$operand} AS datetime(6))",
                'uuid' => "CAST({$operand} AS uuid)",
                default => $operand, // jsonb, float, boolean, inet: MariaDB compares them as they are
            };
            $sql = substr($sql, 0, $from).$to.substr($sql, $m[0][1] + strlen($m[0][0]));
        }

        return $sql;
    }

    /** `date - date` is a number of days and `date + n` a date in PostgreSQL; MariaDB would calculate with 20261225. */
    private function dates(string $sql): string
    {
        $sql = preg_replace_callback('/ AS date\)\s*([+-])\s*(\d+)\b/', fn ($m) => " AS date) {$m[1]} INTERVAL {$m[2]} DAY", $sql);
        $offset = 0;
        while (preg_match('/ AS date\)(\s*([+-])\s*)(?=\w*\()/', $sql, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $end = $m[0][1] + strlen(' AS date)');
            [$from, $left] = $this->operandBefore($sql, $end);
            $start = $m[0][1] + strlen($m[0][0]);
            $close = $this->closing($sql, strpos($sql, '(', $start));
            $right = substr($sql, $start, $close - $start + 1);
            $new = str_contains($right, ' AS date)') ? "DATEDIFF({$left}, {$right})" : "({$left} {$m[2][0]} INTERVAL {$right} DAY)";
            $sql = substr($sql, 0, $from).$new.substr($sql, $close + 1);
            $offset = $from + 9;
        }

        return $sql;
    }

    /** DISTINCT ON keeps the first row of each group in the given order. */
    private function distinctOn(string $sql): string
    {
        if (! preg_match('/^\s*select\s+distinct\s+on\s*\(([^()]*)\)\s*/i', $sql, $m)) {
            return $sql;
        }
        $from = $this->topLevel($sql, 'from');
        $order = $this->topLevel($sql, 'order by');
        $columns = substr($sql, strlen($m[0]), $from - strlen($m[0]));

        return "select * from (select {$columns}, ROW_NUMBER() OVER (PARTITION BY {$m[1]} ".substr($sql, $order).') AS lab_rn '.substr($sql, $from, $order - $from).') lab_first where lab_rn = 1';
    }

    private function json(string $sql): string
    {
        $sql = preg_replace('/\bjsonb?_array_length\s*\(/i', 'JSON_LENGTH(', $sql);
        $sql = preg_replace_callback('/([\w.`"]+)\s*->>\s*§(\d+)§/', fn ($m) => "JSON_VALUE({$m[1]}, ".$this->literal("'$.".trim($this->literals[(int) $m[2]], "'")."'").')', $sql);

        return preg_replace_callback('/([\w.`"]+)\s*->>\s*(\?\d*)/', fn ($m) => "JSON_VALUE({$m[1]}, CONCAT(".$this->literal("'$.'").', '.$m[2].'))', $sql);
    }

    /** Columns are compared byte for byte (as in PostgreSQL), so the pattern carries the case-insensitive collation. */
    private function ilike(string $sql): string
    {
        return preg_replace('/\bilike\s+('.self::OPERAND.')/i', 'LIKE $1 COLLATE utf8mb4_unicode_ci', $sql);
    }

    // ---- small parser -------------------------------------------------------------------------------------------------------

    private function mask(string $sql): string
    {
        $this->literals = [];

        return preg_replace_callback("/\\b(E)'((?:[^'\\\\]|\\\\.|'')*)'|'((?:[^']|'')*)'/", function ($m) {
            // PostgreSQL keeps a backslash as it is (except in E'...'), MariaDB reads it as an escape
            $this->literals[] = ($m[1] ?? '') === 'E' ? "'{$m[2]}'" : "'".str_replace('\\', '\\\\', $m[3])."'";

            return '§'.(count($this->literals) - 1).'§';
        }, $sql);
    }

    private function literal(string $quoted): string
    {
        $this->literals[] = $quoted;

        return '§'.(count($this->literals) - 1).'§';
    }

    private function unmask(string $sql): string
    {
        return preg_replace_callback('/§(\d+)§/', fn ($m) => $this->literals[(int) $m[1]], $sql);
    }

    private function outsideLiterals(string $sql, callable $change): string
    {
        $kept = $this->literals;
        $sql = $this->unmask($change($this->maskPlain($sql)));
        $this->literals = $kept;

        return $sql;
    }

    private function maskPlain(string $sql): string
    {
        $this->literals = [];

        return preg_replace_callback("/'(?:[^']|'')*'/", fn ($m) => $this->literal($m[0]), $sql);
    }

    /** @return array{0: string, 1: string} */
    private function unit(int $literal): array
    {
        preg_match('/(\d+)\s*([a-z]+?)s?\b/i', $this->literals[$literal], $m);

        return [$m[1], strtoupper($m[2])];
    }

    /** Replace every call of a function, innermost last. */
    private function call(string $sql, string $function, callable $replace): string
    {
        $offset = 0;
        while (preg_match('/(?<![\w.])'.$function.'\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $open = $m[0][1] + strlen($m[0][0]) - 1;
            $close = $this->closing($sql, $open);
            $new = $replace(substr($sql, $open + 1, $close - $open - 1));
            $sql = substr($sql, 0, $m[0][1]).$new.substr($sql, $close + 1);
            $offset = $m[0][1] + strlen($function);
        }

        return $sql;
    }

    private function closing(string $sql, int $open): int
    {
        for ($i = $open, $depth = 0, $n = strlen($sql); $i < $n; $i++) {
            $depth += $sql[$i] === '(' ? 1 : ($sql[$i] === ')' ? -1 : 0);
            if ($depth === 0) {
                return $i;
            }
        }

        return $n;
    }

    private function opening(string $sql, int $close): int
    {
        for ($i = $close, $depth = 0; $i >= 0; $i--) {
            $depth += $sql[$i] === ')' ? 1 : ($sql[$i] === '(' ? -1 : 0);
            if ($depth === 0) {
                return $i;
            }
        }

        return 0;
    }

    /** @return array{0: int, 1: string} where the operand that ends at $end starts, and its text */
    private function operandBefore(string $sql, int $end): array
    {
        $head = rtrim(substr($sql, 0, $end));
        if (str_ends_with($head, ')')) {
            $from = $this->opening($head, strlen($head) - 1);
            if (preg_match('/[\w.]+$/', substr($head, 0, $from), $m) && ! in_array(strtolower($m[0]), ['and', 'or', 'not', 'in', 'on', 'where', 'select', 'by', 'when', 'then', 'else', 'between'], true)) {
                $from -= strlen($m[0]); // a function call
            }
        } else {
            preg_match('/'.self::OPERAND.'$/iu', $head, $m) || preg_match('/[\w.]+$/', $head, $m);
            $from = strlen($head) - strlen($m[0] ?? '');
        }

        return [$from, substr($head, $from)];
    }

    /** Offset of a keyword outside all brackets, or the length of the text. */
    private function topLevel(string $sql, string $keyword): int
    {
        for ($i = 0, $depth = 0, $n = strlen($sql); $i < $n; $i++) {
            $depth += $sql[$i] === '(' ? 1 : ($sql[$i] === ')' ? -1 : 0);
            if ($depth === 0 && strncasecmp(substr($sql, $i, strlen($keyword)), $keyword, strlen($keyword)) === 0
                && ($i === 0 || ! ctype_alnum($sql[$i - 1]) && $sql[$i - 1] !== '_') && ! ctype_alnum($sql[$i + strlen($keyword)] ?? ' ')) {
                return $i;
            }
        }

        return $n;
    }

    /** @return list<string> */
    private function split(string $sql, string $on = ','): array
    {
        $parts = [''];
        for ($i = 0, $depth = 0, $n = strlen($sql); $i < $n; $i++) {
            $depth += $sql[$i] === '(' ? 1 : ($sql[$i] === ')' ? -1 : 0);
            if ($depth === 0 && $sql[$i] === $on) {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $sql[$i];
            }
        }

        return array_map(trim(...), $parts);
    }

    /** `any(array(select ...))` has one bracket more than `in (select ...)`. */
    private function dropOneBracket(string $sql, string $marker): string
    {
        $offset = 0;
        while (($at = stripos($sql, $marker, $offset)) !== false) {
            $close = $this->closing($sql, $at + 3);
            $sql = substr($sql, 0, $close).substr($sql, $close + 1);
            $offset = $at + strlen($marker);
        }

        return $sql;
    }
}
