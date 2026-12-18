<?php

namespace App\Support\Perf;

use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pagination that stays cheap on tables with millions of rows.
 *
 *  - cappedTotal(): the "total" of a LengthAwarePaginator without counting everything. `count(*)` over a million-row filter is a full index/heap scan on
 *    every page view (hundreds of ms); counting at most CAP + 1 rows stops early. The UI shows "10,000+" when the cap is hit (`capped` in $state).
 *  - keyset(): "after this row" pagination for long lists. Deep OFFSET pages read and throw away every skipped row; a row comparison
 *    `(ordered_at, id) < (?, ?)` jumps straight to the right place of the (company, branch, ordered_at DESC, id DESC) index, so page 1 and page 10,000 cost the same.
 */
final class Pagination
{
    public const CAP = 10_000;

    /**
     * @param  array{capped?: bool}  $state  receives ['capped' => bool]
     */
    public static function cappedTotal(object $query, array &$state = [], int $cap = self::CAP): Closure
    {
        return function () use ($query, &$state, $cap): int {
            // Spatie\QueryBuilder\QueryBuilder wraps (and forwards to) an Eloquent builder, so accept any of the three
            $base = $query instanceof QueryBuilder ? $query : $query->toBase();

            // grouped / union / distinct queries cannot be capped by a LIMIT subquery without changing their meaning
            if ($base->groups || $base->havings || $base->unions || $base->distinct) {
                return $state['total'] = $base->getCountForPagination();
            }

            $inner = $base->cloneWithout(['columns', 'orders', 'offset', 'limit'])->cloneWithoutBindings(['select', 'order'])->selectRaw('1')->limit($cap + 1);
            $n = (int) DB::query()->fromSub($inner, 'capped')->count();
            $state['capped'] = $n > $cap;

            return min($n, $cap);
        };
    }

    /** Is this request asking for keyset mode (`?cursor=` present, even empty for "from the start")? */
    public static function wantsKeyset(Request $request): bool
    {
        return $request->query->has('cursor');
    }

    /**
     * Keyset page over (timestamp column, id column), newest first. The cursor is opaque to clients.
     *
     * @return array{data: list<object>, next_cursor: ?string, per_page: int}
     */
    public static function keyset(object $query, Request $request, string $timeColumn, string $idColumn, int $perPage): array
    {
        if (($raw = (string) $request->query('cursor', '')) !== '') {
            $decoded = json_decode((string) base64_decode(strtr($raw, '-_', '+/'), true), true);
            abort_unless(is_array($decoded) && count($decoded) === 2 && is_string($decoded[0]) && is_string($decoded[1]), 400, 'Invalid cursor.');
            $query->whereRaw("({$timeColumn}, {$idColumn}) < (?::timestamptz, ?::uuid)", [$decoded[0], $decoded[1]]);
        }

        $rows = $query->reorder()->orderByRaw("{$timeColumn} DESC")->orderByRaw("{$idColumn} DESC")->limit($perPage + 1)->get();
        $more = $rows->count() > $perPage;
        $rows = $rows->take($perPage)->values();
        $last = $rows->last();
        $cursor = $more && $last !== null
            ? rtrim(strtr(base64_encode(json_encode([(string) $last->getRawOriginal(self::alias($timeColumn)), (string) $last->getKey()])), '+/', '-_'), '=')
            : null;

        return ['data' => $rows->all(), 'next_cursor' => $cursor, 'per_page' => $perPage];
    }

    private static function alias(string $qualified): string
    {
        return str_contains($qualified, '.') ? substr($qualified, strrpos($qualified, '.') + 1) : $qualified;
    }
}
