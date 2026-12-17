<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Query-budget helper for hot paths (order create, result sheet, report render, dashboard):
 *
 *     $this->assertQueryCountAtMost(5, fn () => $sheet->load($order));
 *     $n = $this->countQueries(fn () => ...);
 *
 * Counts every statement run through the default connection while the closure runs (savepoints included are NOT counted).
 */
trait CountsQueries
{
    /** @return list<string> the SQL statements that ran */
    protected function recordQueries(Closure $callback): array
    {
        $sql = [];

        DB::listen(function ($query) use (&$sql): void {
            if (! preg_match('/^(savepoint|release savepoint|rollback to savepoint)/i', ltrim($query->sql))) {
                $sql[] = $query->sql;
            }
        });

        $callback();

        return $sql;
    }

    protected function countQueries(Closure $callback): int
    {
        return count($this->recordQueries($callback));
    }

    protected function assertQueryCountAtMost(int $max, Closure $callback, string $message = ''): void
    {
        $queries = $this->recordQueries($callback);

        $this->assertLessThanOrEqual(
            $max,
            count($queries),
            ($message !== '' ? $message.': ' : '')."expected at most {$max} queries, ran ".count($queries).":\n".implode("\n", $queries),
        );
    }
}
