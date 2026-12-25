<?php

namespace App\Console\Commands;

use App\Support\Database\Engine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PartitionsArchiveCommand extends Command
{
    protected $signature = 'lab:partitions:archive
        {table : audit_logs or stock_movements}
        {--keep-years= : Keep this many years (default config perf.retention_years.<table>)}
        {--export : Write a gzip COPY file per partition into config perf.archive_path before detaching}
        {--drop : Drop the detached partition afterwards (requires --export, or --i-accept-data-loss)}
        {--i-accept-data-loss : Allow --drop without an export}
        {--execute : Do it. Without this flag the command only lists what it would archive}';

    protected $description = 'Retention for the append-only partitioned tables: export (optional), DETACH and optionally DROP whole yearly partitions older than the retention period';

    public function handle(): int
    {
        if (Engine::isMariaDb()) {
            $this->info('Nothing to do: on MariaDB these tables are not partitioned.');

            return self::SUCCESS;
        }
        $table = (string) $this->argument('table');
        if (! in_array($table, ['audit_logs', 'stock_movements'], true)) {
            $this->error('Only audit_logs and stock_movements are partitioned.');

            return self::FAILURE;
        }

        $keep = (int) ($this->option('keep-years') ?? config("perf.retention_years.{$table}"));
        if ($keep < 1) {
            $this->error('Retention must be at least one year.');

            return self::FAILURE;
        }
        if ($this->option('drop') && ! $this->option('export') && ! $this->option('i-accept-data-loss')) {
            $this->error('--drop without --export destroys data; pass --i-accept-data-loss if that is really intended.');

            return self::FAILURE;
        }

        // a partition is eligible only when EVERY row it can hold is older than the cutoff (its upper bound <= cutoff)
        $eligible = DB::select('SELECT partition_name, range_from, range_to, estimated_rows, total_bytes FROM lab_partitions
            WHERE parent_table = ? AND NOT is_default AND range_to <= now() - make_interval(years => ?) ORDER BY range_from', [$table, $keep]);

        if ($eligible === []) {
            $this->info("Nothing older than {$keep} years in {$table}.");

            return self::SUCCESS;
        }

        $this->table(['Partition', 'From', 'To', '~Rows', 'Size'], array_map(fn ($p) => [$p->partition_name, $p->range_from, $p->range_to, number_format($p->estimated_rows), round($p->total_bytes / 1048576).' MB'], $eligible));

        if (! $this->option('execute')) {
            $this->warn('Dry run. Re-run with --execute (and --export) to archive these partitions.');

            return self::SUCCESS;
        }

        foreach ($eligible as $p) {
            $name = $p->partition_name;
            if ($this->option('export')) {
                $file = $this->export($name);
                $this->line("exported {$name} -> {$file}");
            }
            DB::transaction(function () use ($table, $name) {
                DB::unprepared("ALTER TABLE {$table} DETACH PARTITION {$name}");
                if ($this->option('drop')) {
                    DB::unprepared("DROP TABLE {$name}");
                }
            });
            $this->info($this->option('drop') ? "dropped {$name}" : "detached {$name} (now a standalone table; pg_dump it, then DROP TABLE {$name})");
        }

        return self::SUCCESS;
    }

    /** COPY the partition to a gzip file (streamed, constant memory) and verify the row count before anything is detached. */
    private function export(string $partition): string
    {
        $dir = (string) config('perf.archive_path');
        @mkdir($dir, 0750, true);
        $tmp = tempnam($dir, 'copy');
        $pdo = DB::connection()->getPdo();
        $rows = (int) DB::scalar("SELECT count(*) FROM {$partition}");
        $pdo->pgsqlCopyToFile($partition, $tmp, "\t", '\\N');

        $file = $dir.'/'.$partition.'-'.now()->format('Ymd-His').'.tsv.gz';
        $in = fopen($tmp, 'rb');
        $out = gzopen($file, 'wb6');
        $lines = 0;
        while (! feof($in)) {
            $chunk = fread($in, 1 << 20);
            $lines += substr_count($chunk, "\n");
            gzwrite($out, $chunk);
        }
        fclose($in);
        gzclose($out);
        unlink($tmp);
        chmod($file, 0640);

        if ($lines < $rows) {
            // COPY text escapes newlines inside values, so one line per row; fewer lines than rows means a short write
            unlink($file);
            throw new \RuntimeException("Export of {$partition} is incomplete ({$lines} of {$rows} rows); nothing was detached.");
        }

        return $file;
    }
}
