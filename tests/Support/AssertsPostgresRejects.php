<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Raw-SQL tests: PostgreSQL itself (not Eloquent guards) must refuse the data. Runs in a savepoint so the test transaction survives. */
trait AssertsPostgresRejects
{
    protected function assertPgRejects(Closure $statement, ?string $contains = null): void
    {
        try {
            DB::transaction($statement);
        } catch (QueryException $e) {
            if ($contains !== null) {
                $this->assertStringContainsString($contains, $e->getMessage());
            }
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected PostgreSQL to reject the statement'.($contains ? " ({$contains})" : '').', but it was accepted.');
    }
}
