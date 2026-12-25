<?php

namespace Database\Seeders\Demo;

use App\Support\Database\Engine;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * Lets the demo seeder replay three months of lab work through the real services with consistent dates.
 *
 * The application clock is moved with Carbon's test clock. Rows whose time the application leaves to PostgreSQL (`DEFAULT now()`: audit_logs.created_at,
 * claim lines, ...) would still carry the moment of seeding, so while the clock runs, a plain INSERT that omits such a column gets it from this clock.
 * Used by the demo seeders only (local / testing); nothing outside run() is touched and the real clock always comes back.
 */
final class DemoClock
{
    private static bool $running = false;

    private static ?CarbonImmutable $at = null;

    /** @var WeakMap<Connection, array<string, list<string>>>|null connection => table => columns with a now() default */
    private static ?WeakMap $defaults = null;

    /** Run $work with the movable clock; at() sets the time. */
    public static function run(Closure $work): mixed
    {
        $before = Carbon::getTestNow();
        self::hook(DB::connection());
        self::$running = true;

        try {
            return $work();
        } finally {
            self::$running = false;
            self::$at = null;
            self::set($before);
        }
    }

    public static function at(CarbonInterface $time): void
    {
        self::$at = CarbonImmutable::instance($time)->utc();
        self::set(self::$at);
    }

    private static function set(mixed $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    private static function hook(Connection $db): void
    {
        self::$defaults ??= new WeakMap;
        if (isset(self::$defaults[$db])) {
            return;
        }

        $columns = [];
        foreach ($db->select('SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = '.(Engine::isMariaDb() ? 'database()' : 'current_schema()')." AND column_default IN ('now()', 'CURRENT_TIMESTAMP', 'CURRENT_DATE', 'current_timestamp(6)', 'curdate()')") as $r) {
            $columns[$r->table_name][] = $r->column_name;
        }
        self::$defaults[$db] = $columns;
        $db->beforeExecuting(function (string &$sql, array $bindings, Connection $connection): void {
            if (self::$running && self::$at !== null) {
                $sql = self::stamp($sql, self::$defaults[$connection] ?? []);
            }
        });
    }

    /** @param  array<string, list<string>>  $defaults */
    private static function stamp(string $sql, array $defaults): string
    {
        // only the builder's own shape: insert into "t" ("a", "b") values (?, ?), (?, ?) [on conflict ... | returning ...]
        if (! preg_match('/^insert into (["`])(\w+)\1 \(([^)]*)\) values \(/', $sql, $m)) {
            return $sql;
        }
        $missing = array_values(array_filter($defaults[$m[2]] ?? [], fn (string $c) => ! str_contains($m[3], $m[1].$c.$m[1])));
        if ($missing === []) {
            return $sql;
        }

        $start = strlen($m[0]) - 1;
        preg_match('/ (?:on conflict|on duplicate key|returning) /', $sql, $tail, PREG_OFFSET_CAPTURE, $start);
        $end = $tail === [] ? strlen($sql) : $tail[0][1];
        $values = substr($sql, $start, $end - $start);
        if (strspn($values, '(?, )') !== strlen($values)) {
            return $sql; // raw expressions inside: leave it alone
        }
        // written the way Eloquent writes dates (UTC, no offset), so both kinds of rows agree whatever the session time zone is
        $stamp = str_repeat(", '".self::$at->format('Y-m-d H:i:s')."'", count($missing));

        return "insert into {$m[1]}{$m[2]}{$m[1]} ({$m[3]}, ".implode(', ', array_map(fn ($c) => $m[1].$c.$m[1], $missing)).') values '.str_replace(')', $stamp.')', $values).substr($sql, $end);
    }
}
