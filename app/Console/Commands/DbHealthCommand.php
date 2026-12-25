<?php

namespace App\Console\Commands;

use App\Support\Database\Engine;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Read-only operational checks on the database: run it from cron/monitoring or by hand. Exit code 1 when something needs action. */
class DbHealthCommand extends Command
{
    protected $signature = 'lab:db:health {--json : Machine-readable output}';

    protected $description = 'Check partitions, long transactions, dead tuples, cache hit ratio, foreign keys without an index and unused indexes';

    public function handle(): int
    {
        $cfg = config('perf.health');
        $checks = [];
        $add = function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $name, 'status' => $ok ? 'ok' : 'ACTION', 'detail' => $detail];
        };

        if (Engine::isMariaDb()) {
            $this->mariaDb($add, $cfg);

            return $this->report($checks);
        }

        // 1. partitions: next year exists and nothing sits in a default partition
        $missing = [];
        foreach (['audit_logs', 'stock_movements'] as $t) {
            $next = (int) now('UTC')->format('Y') + 1;
            if (! DB::scalar('SELECT to_regclass(?)', [$t.'_'.$next])) {
                $missing[] = "{$t}_{$next}";
            }
            $n = (int) DB::scalar("SELECT count(*) FROM {$t}_default");
            $add("{$t}_default is empty", $n === 0, $n === 0 ? 'no stray rows' : "{$n} rows outside the yearly partitions");
        }
        $add('next-year partitions exist', $missing === [], $missing === [] ? 'ok' : 'missing '.implode(', ', $missing).' (run lab:partitions:maintain)');

        // 2. sessions
        $long = DB::select("SELECT pid, state, extract(epoch FROM now() - xact_start)::int AS secs, left(query, 80) AS q FROM pg_stat_activity
            WHERE datname = current_database() AND pid <> pg_backend_pid() AND xact_start IS NOT NULL AND now() - xact_start > make_interval(secs => ?) AND state <> 'idle'", [$cfg['long_transaction_seconds']]);
        $add('no long transactions', $long === [], $long === [] ? 'none over '.$cfg['long_transaction_seconds'].' s' : count($long).' running > '.$cfg['long_transaction_seconds'].' s (oldest '.max(array_column($long, 'secs')).' s)');
        $idle = DB::select("SELECT pid FROM pg_stat_activity WHERE datname = current_database() AND state = 'idle in transaction' AND now() - state_change > make_interval(secs => ?)", [$cfg['idle_in_transaction_seconds']]);
        $add('no idle-in-transaction sessions', $idle === [], $idle === [] ? 'none' : count($idle).' sessions hold locks while idle');

        // 3. dead tuples on tables with real size
        $bloat = DB::select('SELECT relname, n_live_tup, n_dead_tup, last_autovacuum FROM pg_stat_user_tables WHERE n_live_tup > 10000 AND n_dead_tup::float / greatest(n_live_tup, 1) > ? ORDER BY n_dead_tup DESC LIMIT 10', [$cfg['dead_tuple_ratio']]);
        $add('dead tuples under '.($cfg['dead_tuple_ratio'] * 100).'%', $bloat === [], $bloat === [] ? 'all tables fine' : implode(', ', array_map(fn ($r) => "{$r->relname} ({$r->n_dead_tup} dead)", $bloat)));

        // 4. cache
        $hit = DB::selectOne('SELECT round(sum(blks_hit)::numeric / nullif(sum(blks_hit) + sum(blks_read), 0), 4) AS r FROM pg_stat_database WHERE datname = current_database()');
        $add('buffer cache hit ratio', $hit->r === null || (float) $hit->r >= $cfg['cache_hit_ratio_min'], 'hit ratio '.($hit->r ?? 'n/a').' (tune shared_buffers / check for seq scans)');

        // 5. foreign keys without a supporting index
        $gaps = $this->foreignKeysWithoutIndex();
        $add('every foreign key has an index', $gaps === [], $gaps === [] ? 'none missing' : count($gaps).' missing, e.g. '.implode('; ', array_slice($gaps, 0, 3)));

        // 6. unused indexes (informational; statistics only mean something after a representative workload)
        $unused = DB::select('SELECT s.relname, s.indexrelname, pg_size_pretty(pg_relation_size(s.indexrelid)) AS sz FROM pg_stat_user_indexes s JOIN pg_index i ON i.indexrelid = s.indexrelid
            WHERE s.idx_scan = 0 AND NOT i.indisunique AND NOT i.indisprimary AND pg_relation_size(s.indexrelid) > 8 * 1024 * 1024 AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = s.indexrelid)
            ORDER BY pg_relation_size(s.indexrelid) DESC LIMIT 10');
        $checks[] = ['check' => 'unused indexes > 8 MB (info)', 'status' => 'info', 'detail' => $unused === [] ? 'none' : implode(', ', array_map(fn ($r) => "{$r->indexrelname} ({$r->sz})", $unused))];

        return $this->report($checks);
    }

    /** @param  list<array{check: string, status: string, detail: string}>  $checks */
    private function report(array $checks): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($checks, JSON_PRETTY_PRINT));
        } else {
            $this->table(['Check', 'Status', 'Detail'], $checks);
        }

        return collect($checks)->contains('status', 'ACTION') ? self::FAILURE : self::SUCCESS;
    }

    /** MariaDB: no partitions and no vacuum here, and InnoDB gives every foreign key its index. */
    private function mariaDb(callable $add, array $cfg): void
    {
        $guards = (int) DB::scalar('SELECT count(*) FROM information_schema.triggers WHERE trigger_schema = database()');
        $add('protection triggers', $guards >= 40, "{$guards} installed");
        $zone = (string) DB::scalar('SELECT @@session.time_zone');
        $add('session time zone is UTC', $zone === '+00:00', $zone);
        $isolation = (string) DB::scalar('SELECT @@session.tx_isolation');
        $add('isolation level', $isolation === 'READ-COMMITTED', $isolation);
        try { // this view shows the server's own clock, whatever the session's time zone is
            $long = DB::select('SELECT timestampdiff(SECOND, t.trx_started, convert_tz(now(), @@session.time_zone, \'SYSTEM\')) AS secs FROM information_schema.innodb_trx t JOIN information_schema.processlist p ON p.id = t.trx_mysql_thread_id
                WHERE p.db = database() AND p.id <> connection_id() AND t.trx_started < convert_tz(now(), @@session.time_zone, \'SYSTEM\') - INTERVAL ? SECOND', [$cfg['long_transaction_seconds']]);
            $add('no long transactions', $long === [], $long === [] ? 'none over '.$cfg['long_transaction_seconds'].' s' : count($long).' running > '.$cfg['long_transaction_seconds'].' s');
        } catch (QueryException) {
            $add('no long transactions', true, 'not checked: the database user has no PROCESS privilege');
        }
        $engines = DB::table('information_schema.tables')->whereRaw("table_schema = database() AND table_type = 'BASE TABLE' AND engine <> 'InnoDB'")->pluck('table_name')->all();
        $add('every table is InnoDB', $engines === [], $engines === [] ? 'ok' : implode(', ', $engines));
        $status = collect(DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_buffer_pool_reads', 'Innodb_buffer_pool_read_requests')"))->pluck('Value', 'Variable_name');
        $requests = (float) ($status['Innodb_buffer_pool_read_requests'] ?? 0);
        $ratio = $requests > 0 ? round(1 - (float) $status['Innodb_buffer_pool_reads'] / $requests, 4) : null;
        $add('buffer pool hit ratio', $ratio === null || $ratio >= $cfg['cache_hit_ratio_min'], 'hit ratio '.($ratio ?? 'n/a').' (raise innodb_buffer_pool_size when low)');
    }

    /** @return list<string> "table(col,col)" for each foreign key no index can serve; the same lab_fk_gaps() the Schema test enforces */
    public function foreignKeysWithoutIndex(): array
    {
        return array_map(fn ($r) => "{$r->table_name}(".trim($r->columns, '{}').')', DB::select('SELECT table_name, columns FROM lab_fk_gaps()'));
    }
}
