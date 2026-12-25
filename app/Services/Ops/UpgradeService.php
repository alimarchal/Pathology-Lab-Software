<?php

namespace App\Services\Ops;

use App\Models\Company;
use App\Models\Ops\Backup;
use App\Services\Accounting\AccountingProvisioner;
use App\Support\Database\Engine;
use App\Support\Install\InstallPaths;
use App\Support\Install\InstallState;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/** The pieces of `lab:upgrade` that are worth testing on their own: pre-flight, the accounting backfill and the version record. */
class UpgradeService
{
    public function __construct(private readonly CurrentTenant $tenant) {}

    /**
     * @return list<array{check: string, ok: bool, blocking: bool, detail: string}>
     */
    public function preflight(bool $skipBackupCheck = false): array
    {
        $checks = [];
        $add = function (string $check, bool $ok, string $detail, bool $blocking = true) use (&$checks): void {
            $checks[] = ['check' => $check, 'ok' => $ok, 'blocking' => $blocking, 'detail' => $detail];
        };

        $installed = $this->installedVersion();
        $target = (string) config('lab.version');
        $add('version', true, ($installed ?? 'unknown').' -> '.$target.($installed === $target ? ' (same version: only pending migrations and data steps will run)' : ''), false);

        $freeMb = (int) floor((float) @disk_free_space(base_path()) / 1048576);
        $need = (int) config('backup.min_free_disk_mb');
        $add('free disk space', $freeMb >= $need, "{$freeMb} MB free, {$need} MB needed");

        if (Engine::isMariaDb()) {
            $version = (string) DB::scalar('SELECT version()');
            $add('MariaDB version', version_compare($version, '10.11', '>='), "server {$version} (minimum 10.11)");
        } else {
            $major = intdiv((int) DB::scalar('SHOW server_version_num'), 10000);
            $min = (int) config('install.min_postgres', 16);
            $rec = (int) config('install.recommended_postgres', 18);
            $add('PostgreSQL version', $major >= $min, "server {$major} (minimum {$min}, recommended {$rec}+)".($major < $rec ? ' - supported, consider upgrading PostgreSQL' : ''));
        }

        $pending = $this->pendingMigrations();
        $add('pending migrations', true, count($pending).' pending'.($pending === [] ? '' : ': '.implode(', ', array_slice($pending, 0, 5)).(count($pending) > 5 ? ', ...' : '')), false);

        $cached = $this->configCached();
        $add('config cache', true, $cached ? 'cached: it will be rebuilt after the upgrade' : 'not cached: caches stay off after the upgrade', false);

        if ($skipBackupCheck) {
            $add('verified backup', true, 'SKIPPED (--skip-backup-check). You are upgrading without a restore-tested backup.', false);
        } else {
            $hours = (int) config('backup.verified_max_age_hours');
            $b = Backup::query()->usable()->whereNotNull('verified_at')->where('verified_at', '>', now()->subHours($hours))->orderByDesc('verified_at')->first();
            $add('verified backup', $b !== null, $b !== null
                ? 'verified '.$b->verified_at->diffForHumans().' ('.$b->path.')'
                : "none verified in the last {$hours} h. Run: php artisan lab:backup && php artisan lab:backup:verify");
        }

        return $checks;
    }

    /** @return list<string> migration names that have not run */
    public function pendingMigrations(): array
    {
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')])));
        $ran = $migrator->getRepository()->getRan();

        return array_values(array_diff($files, $ran));
    }

    public function configCached(): bool
    {
        return app()->configurationIsCached();
    }

    public function installedVersion(): ?string
    {
        try {
            $v = DB::table('system_state')->where('key', 'version')->value('value');
            if ($v !== null) {
                return (string) (json_decode((string) $v, true)['version'] ?? null);
            }
        } catch (\Throwable) {
            // table not migrated yet (a very old installation): fall through to installed.json
        }

        return InstallState::lockData()['version'] ?? null;
    }

    /** Re-run the (additive) accounting provisioning for every company that already keeps books. @return int companies touched */
    public function backfillAccounting(): int
    {
        $n = 0;
        $ids = $this->tenant->withoutTenancy(fn () => Company::query()->pluck('id'));
        foreach ($ids as $id) {
            if (DB::table('accounting_account_roles')->where('company_id', $id)->exists()) {
                app(AccountingProvisioner::class)->provision((string) $id);
                $n++;
            }
        }

        return $n;
    }

    /** Version into system_state (instance-wide settings table) and installed.json. */
    public function recordVersion(?string $from): void
    {
        $version = (string) config('lab.version');
        $value = ['version' => $version, 'previous' => $from, 'upgraded_at' => now('UTC')->toIso8601String()];
        DB::table('system_state')->upsert([['key' => 'version', 'value' => json_encode($value), 'updated_at' => now()]], ['key'], ['value', 'updated_at']);

        $file = InstallPaths::lock();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($data)) {
            $data['version'] = $version;
            $data['upgraded_at'] = $value['upgraded_at'];
            $tmp = $file.'.tmp';
            file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
            @chmod($tmp, 0640);
            rename($tmp, $file);
        }
    }
}
