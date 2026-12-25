<?php

namespace Tests\Feature\Database;

use App\Support\Database\Engine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MariaDB's named locks belong to the session; ours must end with the transaction, like PostgreSQL's. */
class MariaDbLocksTest extends TestCase
{
    public function test_a_named_lock_is_released_when_the_transaction_ends(): void
    {
        if (! Engine::isMariaDb()) {
            $this->markTestSkipped('About MariaDB.');
        }
        $lock = fn () => DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 99))', ['release-test']);
        $free = fn () => (int) DB::scalar("SELECT IS_FREE_LOCK(CONCAT('99', md5('release-test')))");

        DB::transaction(function () use ($lock, $free) {
            $lock();
            DB::transaction(fn () => null);
            $this->assertSame(0, $free(), 'held until the outer transaction ends');
        });
        $this->assertSame(1, $free(), 'released by transaction()');

        try {
            DB::transaction(function () use ($lock) {
                $lock();
                throw new \LogicException('stop');
            });
        } catch (\LogicException) {
        }
        $this->assertSame(1, $free(), 'released when it fails');

        DB::beginTransaction();
        $lock();
        DB::commit();
        $this->assertSame(1, $free(), 'released by commit()');
    }
}
