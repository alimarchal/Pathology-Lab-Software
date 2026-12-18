<?php

namespace App\Console\Commands\Ops;

use App\Services\Ops\UpgradeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class UpgradeCommand extends Command
{
    protected $signature = 'lab:upgrade
        {--check : Dry run: print the pre-flight and the plan, change nothing}
        {--skip-backup-check : Upgrade without a recent restore-verified backup (you accept the risk)}
        {--catalog : Also refresh the seeder-owned test catalog rows (lab:seed-catalog all --refresh)}';

    protected $description = 'Upgrade this installation after new code was deployed: pre-flight, maintenance mode, migrate, idempotent data upgraders, caches, db health, version record';

    public function handle(UpgradeService $upgrade): int
    {
        $from = $upgrade->installedVersion();
        $checks = $upgrade->preflight((bool) $this->option('skip-backup-check'));
        $this->table(['Pre-flight', 'Status', 'Detail'], array_map(fn ($c) => [$c['check'], $c['ok'] ? 'ok' : ($c['blocking'] ? 'BLOCKED' : 'note'), $c['detail']], $checks));
        $blocked = array_values(array_filter($checks, fn ($c) => ! $c['ok'] && $c['blocking']));

        $plan = ['maintenance mode on', 'migrate --force', 'lab:upgrade-roles', 'accounting provisioning backfill (companies that keep books)']
            + ($this->option('catalog') ? [4 => 'lab:seed-catalog all --refresh'] : []);
        $plan = array_values([...$plan, 'rebuild caches', 'lab:db:health', 'maintenance mode off', 'record version '.config('lab.version')]);

        if ($this->option('check')) {
            $this->line('Plan: '.implode(' > ', $plan));
            $this->line($blocked === [] ? 'Nothing was changed. Ready to upgrade.' : 'Nothing was changed. Fix the blocked items above first.');

            return $blocked === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($blocked !== []) {
            $this->error('Upgrade refused: '.implode('; ', array_column($blocked, 'check')).'. Nothing was changed.');

            return self::FAILURE;
        }

        $cached = $upgrade->configCached();
        $weDownedIt = ! app()->isDownForMaintenance();
        $step = fn (string $label, callable $fn) => $this->runStep($label, $fn);

        try {
            if ($weDownedIt) {
                $step('maintenance mode on', fn () => Artisan::call('down', ['--retry' => 60, '--refresh' => 15]));
            }
            $step('migrate', fn () => $this->artisan('migrate', ['--force' => true]));
            $step('lab:upgrade-roles', fn () => $this->artisan('lab:upgrade-roles'));
            $step('accounting provisioning backfill', fn () => $this->line('    '.$upgrade->backfillAccounting().' company(ies) with books checked'));
            if ($this->option('catalog')) {
                $step('lab:seed-catalog all --refresh', fn () => $this->artisan('lab:seed-catalog', ['company_id' => 'all', '--refresh' => true]));
            }
            $step('rebuild caches', function () use ($cached): void {
                foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear', 'cache:clear', 'permission:cache-reset'] as $clear) {
                    Artisan::call($clear);
                }
                $cached ? Artisan::call('optimize') : null;
                Artisan::call('queue:restart');
                $this->line('    '.($cached ? 'config, routes, views and events cached again' : 'caches cleared (they were not cached before)'));
            });
        } catch (\Throwable $e) {
            $this->error('Upgrade FAILED at the step above: '.$e->getMessage());
            $this->error('The application is still in MAINTENANCE MODE on purpose: the schema may be half-upgraded.');
            $this->line('Fix the cause and run `php artisan lab:upgrade` again (every step is safe to repeat), or restore the verified backup with `php artisan lab:restore`.');

            return self::FAILURE;
        }

        $health = Artisan::call('lab:db:health') === 0;
        $this->line('  lab:db:health: '.($health ? 'all checks ok' : 'findings to look at (run `php artisan lab:db:health`); the upgrade itself is complete'));

        $upgrade->recordVersion($from);
        if ($weDownedIt) {
            Artisan::call('up');
            $this->line('  maintenance mode off');
        }

        $this->info('Upgraded '.($from ?? 'unknown').' -> '.config('lab.version').'.');

        return self::SUCCESS;
    }

    private function runStep(string $label, callable $fn): void
    {
        $this->line("> {$label}");
        $fn();
    }

    /** @param  array<string, mixed>  $args */
    private function artisan(string $command, array $args = []): void
    {
        $code = Artisan::call($command, $args);
        $out = trim(Artisan::output());
        if ($out !== '') {
            $this->line('    '.str_replace("\n", "\n    ", $out));
        }
        if ($code !== 0) {
            throw new \RuntimeException("{$command} exited with code {$code}");
        }
    }
}
