<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The PostgreSQL server may be set to local time (Asia/Karachi). A time written by the app must still be the same moment as the server's own now(). */
class StoredTimeTest extends TestCase
{
    public function test_a_time_written_by_the_app_is_the_same_moment_in_the_database(): void
    {
        $this->assertSame('UTC', DB::selectOne('show timezone')->TimeZone);
        $off = DB::selectOne('select abs(extract(epoch from clock_timestamp() - ?::timestamptz)) as s', [now()->format('Y-m-d H:i:s')])->s;
        $this->assertLessThan(60, (float) $off);
    }
}
