<?php

namespace Tests\Support;

use App\Support\Database\Engine;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Raw-SQL tests: the database itself (not Eloquent guards) must refuse the data. Runs in a savepoint so the test transaction survives. */
trait AssertsPostgresRejects
{
    private const MARIADB_WORDS = [
        'violates foreign key' => 'foreign key constraint fails', 'violates foreign key constraint' => 'foreign key constraint fails',
        'violates check' => 'CONSTRAINT', 'violates check constraint' => 'CONSTRAINT',
        'duplicate key' => 'Duplicate entry', 'violates unique' => 'Duplicate entry', 'violates unique constraint' => 'Duplicate entry',
        'violates not-null' => 'cannot be null',
    ];

    protected function assertPgRejects(Closure $statement, ?string $contains = null): void
    {
        try {
            DB::transaction($statement);
        } catch (QueryException $e) {
            if ($contains !== null) {
                // the same refusal in MariaDB's words; names of constraints and our own trigger messages are equal
                $contains = Engine::isMariaDb() ? (self::MARIADB_WORDS[$contains] ?? $contains) : $contains;
                $this->assertStringContainsString($contains, $e->getMessage());
            }
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the database to reject the statement'.($contains ? " ({$contains})" : '').', but it was accepted.');
    }
}
