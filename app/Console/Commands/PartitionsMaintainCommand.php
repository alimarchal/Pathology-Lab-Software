<?php

namespace App\Console\Commands;

use App\Support\Database\Engine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PartitionsMaintainCommand extends Command
{
    protected $signature = 'lab:partitions:maintain {--years-ahead= : Future years to keep ready (default config perf.partition_years_ahead)}';

    protected $description = 'Create the next yearly partitions of audit_logs and stock_movements and rescue rows stranded in their DEFAULT partitions (idempotent, scheduled monthly)';

    public function handle(): int
    {
        if (Engine::isMariaDb()) {
            $this->info('Nothing to do: on MariaDB these tables are not partitioned.');

            return self::SUCCESS;
        }
        $ahead = (int) ($this->option('years-ahead') ?? config('perf.partition_years_ahead', 2));
        $rows = DB::select('SELECT parent_table, partition_year, action FROM lab_maintain_partitions(?)', [$ahead]);

        $this->table(['Table', 'Year', 'Result'], array_map(fn ($r) => [$r->parent_table, $r->partition_year, $r->action], $rows));

        $stranded = [];
        foreach (['audit_logs', 'stock_movements'] as $t) {
            $n = (int) DB::scalar("SELECT count(*) FROM {$t}_default");
            if ($n > 0) {
                $stranded[] = "{$t}_default holds {$n} rows";
            }
        }
        if ($stranded !== []) {
            $this->error('Rows outside every yearly partition: '.implode('; ', $stranded).'. Investigate (clock skew or imported history).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
