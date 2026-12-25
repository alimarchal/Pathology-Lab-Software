<?php

namespace App\Console\Commands;

use App\Support\Database\Engine;
use App\Support\Perf\LoadSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LoadSeedCommand extends Command
{
    protected $signature = 'lab:load-seed
        {--scale=1 : 1.0 = 200k patients, 1M orders, ~4M items/results, 1M invoices/payments, 2M audit logs; 0.01 = a 1% smoke run}
        {--seed=42 : Seed of the generators (same seed, same data shape)}
        {--keep-staging : Keep the ls_* helper tables (for debugging the generator)}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Load production-sized synthetic data (3 companies, 10 branches) into a SCRATCH database for performance work. Off by default, never part of db:seed.';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to run in production.');

            return self::FAILURE;
        }

        if (Engine::isMariaDb()) {
            $this->error('Load data is written with PostgreSQL functions; run this on PostgreSQL.');

            return self::FAILURE;
        }

        $scale = (float) $this->option('scale');
        if ($scale <= 0 || $scale > 5) {
            $this->error('--scale must be between 0 and 5.');

            return self::FAILURE;
        }

        $db = DB::connection()->getDatabaseName();
        if (! $this->option('yes') && ! $this->confirm("Write synthetic load data (scale {$scale}) into database [{$db}] on ".config('database.connections.pgsql.host').'? Use a scratch database only.')) {
            return self::INVALID;
        }

        $started = microtime(true);
        $seeder = new LoadSeeder(fn (string $line) => $this->line($line), $scale, (int) $this->option('seed'));
        if ($this->option('keep-staging')) {
            $seeder->keepStaging();
        }
        $seeder->run();

        $this->newLine();
        $this->table(['Stage', 'Seconds'], collect($seeder->timings)->map(fn ($s, $k) => [$k, $s])->values()->all());
        $this->line(sprintf('Total: %.1f s (%.1f min)', microtime(true) - $started, (microtime(true) - $started) / 60));

        $counts = [];
        foreach (['companies', 'branches', 'users', 'patients', 'orders', 'order_items', 'results', 'samples', 'invoices', 'payments', 'reports', 'accounting_journal_entries', 'accounting_journal_entry_lines', 'audit_logs', 'notifications', 'appointments', 'stock_movements'] as $t) {
            $counts[] = [$t, number_format((int) DB::table($t)->count())];
        }
        $this->table(['Table', 'Rows'], $counts);
        $size = DB::selectOne('SELECT pg_size_pretty(pg_database_size(current_database())) AS s')->s;
        $this->line("Database size: {$size}");

        return self::SUCCESS;
    }
}
