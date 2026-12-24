<?php

namespace App\Support\Install;

use App\Models\Company;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Analyzer\MachineSeeder;
use App\Services\Analyzer\ProfileService;
use App\Support\Rbac\DefaultRoles;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\DemoSeeder;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The installation tasks, run ONE per request (web) or one after the other (CLI). Every task is idempotent and its result is saved in the
 * wizard state, so a timeout, a crash or a failure can simply be resumed or retried.
 *
 * Groups: infra (database + global data), provision (the new company's catalog and books), finish (final checks, caches, lock).
 */
final class InstallTasks
{
    public const INFRA = ['extensions', 'migrate', 'permissions', 'machines', 'terms', 'storage', 'demo', 'verify'];

    public const PROVISION = ['catalog', 'analyzer_profiles', 'accounting', 'verify_catalog'];

    public const FINISH = ['final_checks', 'environment', 'optimize', 'lock'];

    /** @return list<string> the tasks that apply in this state */
    public static function list(string $group, array $state): array
    {
        $tasks = match ($group) {
            'infra' => self::INFRA,
            'provision' => self::PROVISION,
            'finish' => self::FINISH,
            default => [],
        };

        return array_values(array_filter($tasks, fn (string $t) => match ($t) {
            'demo' => (bool) ($state['options']['demo'] ?? false),
            'optimize' => (bool) ($state['options']['optimize'] ?? false),
            default => true,
        }));
    }

    /** @return list<array{key: string, status: string, message: string|null, ms: int|null, error: string|null}> */
    public static function view(string $group, array $state): array
    {
        return array_map(function (string $key) use ($group, $state) {
            $t = $state['tasks'][$group][$key] ?? [];

            return ['key' => $key, 'status' => $t['status'] ?? 'pending', 'message' => $t['message'] ?? null, 'ms' => $t['ms'] ?? null, 'error' => $t['error'] ?? null];
        }, self::list($group, $state));
    }

    /** Forget failures so the next run starts the failed task again. */
    public static function retry(string $group): array
    {
        return InstallerState::update(function (array $s) use ($group) {
            foreach ($s['tasks'][$group] as $k => $t) {
                if (in_array($t['status'] ?? '', ['failed', 'running'], true)) {
                    unset($s['tasks'][$group][$k]);
                }
            }

            return $s;
        });
    }

    /**
     * Runs the next task that is not done.
     *
     * @return array{tasks: list<array<string, mixed>>, complete: bool, failed: bool, busy: bool, ran: string|null}
     */
    public static function runNext(string $group): array
    {
        @mkdir(dirname(InstallPaths::state()), 0775, true);
        $lock = fopen(InstallPaths::state().'.run', 'c');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            return ['tasks' => self::view($group, InstallerState::load()), 'complete' => false, 'failed' => false, 'busy' => true, 'ran' => null];
        }

        try {
            if (PHP_SAPI !== 'cli') { // the command line has no limit; setting one here would end a longer process (the installer command, the test suite)
                @set_time_limit(300);
            }
            @ignore_user_abort(true);
            $state = InstallerState::load();
            $next = null;
            foreach (self::list($group, $state) as $key) {
                $st = $state['tasks'][$group][$key]['status'] ?? 'pending';
                if ($st === 'failed') {
                    return ['tasks' => self::view($group, $state), 'complete' => false, 'failed' => true, 'busy' => false, 'ran' => null];
                }
                if (! in_array($st, ['done', 'warning', 'skipped'], true)) {
                    $next = $key;
                    break;
                }
            }

            if ($next === null) {
                return ['tasks' => self::view($group, $state), 'complete' => true, 'failed' => false, 'busy' => false, 'ran' => null];
            }

            InstallerState::update(function (array $s) use ($group, $next) {
                $s['tasks'][$group][$next] = ['status' => 'running', 'message' => null, 'ms' => null, 'error' => null];

                return $s;
            });

            $t0 = hrtime(true);
            try {
                $result = self::execute($group, $next, InstallerState::load());
                $status = $result['status'] ?? 'done';
                $error = null;
            } catch (Throwable $e) {
                $result = ['message' => null];
                $status = 'failed';
                $error = self::scrub($e->getMessage());
                report($e);
            }
            $ms = (int) round((hrtime(true) - $t0) / 1e6);

            if ($next === 'lock' && $status === 'done') {
                // the lock task removed the wizard state on purpose; do not recreate it
                $state['tasks'][$group]['lock'] = ['status' => 'done', 'message' => $result['message'] ?? null, 'ms' => $ms, 'error' => null];

                return ['tasks' => self::view($group, $state), 'complete' => true, 'failed' => false, 'busy' => false, 'ran' => $next];
            }

            $final = InstallerState::update(function (array $s) use ($group, $next, $status, $result, $ms, $error) {
                $s['tasks'][$group][$next] = ['status' => $status, 'message' => $result['message'] ?? null, 'ms' => $ms, 'error' => $error];

                return $s;
            });

            $remaining = collect(self::list($group, $final))->contains(fn ($k) => ! in_array($final['tasks'][$group][$k]['status'] ?? 'pending', ['done', 'warning', 'skipped'], true));

            return ['tasks' => self::view($group, $final), 'complete' => ! $remaining && $status !== 'failed', 'failed' => $status === 'failed', 'busy' => false, 'ran' => $next];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Run every task of a group in order (CLI). Returns false on the first failure (the error is in the state). */
    public static function runAll(string $group, ?callable $progress = null): bool
    {
        for ($i = 0; $i < 40; $i++) {
            $r = self::runNext($group);
            if ($progress && $r['ran']) {
                $progress($r['ran'], collect($r['tasks'])->firstWhere('key', $r['ran']));
            }
            if ($r['failed']) {
                return false;
            }
            if ($r['complete']) {
                return true;
            }
            if ($r['busy']) {
                usleep(500_000);
            }
        }

        return false;
    }

    /** @return array{status?: string, message?: string} */
    private static function execute(string $group, string $key, array $state): array
    {
        $companyId = $state['company']['id'] ?? null;

        return match ("{$group}.{$key}") {
            'infra.extensions' => self::extensions(),
            'infra.migrate' => self::migrate(),
            'infra.permissions' => self::permissions(),
            'infra.machines' => ['message' => 'Loaded '.array_sum(app(MachineSeeder::class)->seed()).' analyzer models'],
            'infra.terms' => self::terms($state),
            'infra.storage' => self::storage(),
            'infra.demo' => self::demo(),
            'infra.verify' => self::verify(null),
            'provision.catalog' => self::catalog($companyId, $state),
            'provision.analyzer_profiles' => self::analyzerProfiles($companyId),
            'provision.accounting' => self::accounting($companyId),
            'provision.verify_catalog' => self::verify($companyId),
            'finish.final_checks' => self::verify($companyId),
            'finish.environment' => self::environment(),
            'finish.optimize' => self::optimize(),
            'finish.lock' => self::lock($state),
            default => throw new RuntimeException("Unknown task {$group}.{$key}"),
        };
    }

    private static function extensions(): array
    {
        foreach ((array) config('install.pg_extensions') as $ext) {
            try {
                DB::statement('CREATE EXTENSION IF NOT EXISTS "'.$ext.'"');
            } catch (Throwable $e) {
                throw new RuntimeException("Could not enable the PostgreSQL extension {$ext}. Ask a database administrator to run: CREATE EXTENSION {$ext}; in this database. Details: ".$e->getMessage());
            }
        }

        return ['message' => implode(', ', (array) config('install.pg_extensions')).' enabled'];
    }

    private static function migrate(): array
    {
        $before = DB::getSchemaBuilder()->hasTable('migrations') ? (int) DB::scalar('SELECT count(*) FROM migrations') : 0;
        $code = Artisan::call('migrate', ['--force' => true]);
        if ($code !== 0) {
            throw new RuntimeException('Migration failed: '.trim(mb_substr(Artisan::output(), -600)));
        }
        $after = (int) DB::scalar('SELECT count(*) FROM migrations');

        return ['message' => $after - $before === 0 ? "Already up to date ({$after} migrations)" : ($after - $before)." migrations applied ({$after} total)"];
    }

    private static function permissions(): array
    {
        DefaultRoles::ensurePermissions();

        return ['message' => DB::table('permissions')->count().' permissions'];
    }

    private static function terms(array $state): array
    {
        $t = $state['terms'] ?? null;
        if (! is_array($t) || empty($t['accepted_at'])) {
            throw new RuntimeException('The Terms and Conditions have not been accepted yet.');
        }
        $exists = DB::table('install_acceptances')->where('terms_version', $t['version'])->where('accepted_at', $t['accepted_at'])->exists();
        if (! $exists) {
            DB::table('install_acceptances')->insert([
                'id' => Str::uuid7()->toString(), 'terms_version' => $t['version'], 'terms_sha256' => $t['sha256'], 'accepted_by' => $t['name'],
                'ip_address' => $t['ip'] ?? null, 'channel' => $t['channel'] ?? 'web', 'accepted_at' => $t['accepted_at'],
            ]);
        }

        return ['message' => "Terms version {$t['version']} accepted by {$t['name']}"];
    }

    private static function storage(): array
    {
        foreach (['app/public', 'app/phi', 'app/private-files', 'framework/mpdf', 'framework/cache', 'framework/sessions', 'framework/views', 'logs'] as $d) {
            if (! is_dir(storage_path($d))) {
                @mkdir(storage_path($d), 0775, true);
            }
        }
        $r = (new StorageLinker)->ensure();
        if ($r['status'] === 'failed') {
            throw new RuntimeException($r['message']);
        }

        return ['status' => $r['status'] === 'warning' ? 'warning' : 'done', 'message' => $r['message']];
    }

    private static function demo(): array
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('Demo data is only available when APP_ENV=local (it contains well-known passwords).');
        }
        (new DemoSeeder)->run();
        $c = app(CurrentTenant::class)->withoutTenancy(fn () => Company::query()->where('slug', 'demo-lab')->first());
        InstallerState::update(function (array $s) use ($c) {
            $s['company'] = ['id' => $c->id, 'name' => $c->name, 'demo' => true, 'owner_email' => DemoSeeder::OWNER_EMAIL, 'owner_name' => 'Demo Owner'];

            return $s;
        });

        return ['message' => 'Demo Lab created (owner '.DemoSeeder::OWNER_EMAIL.')'];
    }

    private static function verify(?string $companyId): array
    {
        $checks = (new Verifier)->run($companyId);
        InstallerState::update(function (array $s) use ($checks) {
            $s['verification'] = $checks;

            return $s;
        });
        $failed = array_values(array_filter($checks, fn ($c) => $c['status'] === 'fail'));
        if ($failed !== []) {
            throw new RuntimeException('Verification failed: '.implode('; ', array_map(fn ($c) => $c['label'].' ('.$c['detail'].')', $failed)));
        }
        $warn = count(array_filter($checks, fn ($c) => $c['status'] === 'warn'));

        return ['status' => $warn ? 'warning' : 'done', 'message' => count($checks).' checks'.($warn ? ", {$warn} warning(s)" : ' passed')];
    }

    private static function catalog(?string $companyId, array $state): array
    {
        if ($companyId === null) {
            throw new RuntimeException('The company has not been created yet.');
        }
        if ($state['company']['demo'] ?? false) {
            return ['message' => 'Included in the demo data'];
        }
        (new TestCatalogSeeder)->seedCompany($companyId);

        return ['message' => DB::table('tests')->where('company_id', $companyId)->count().' tests loaded'];
    }

    private static function analyzerProfiles(?string $companyId): array
    {
        if ($companyId === null) {
            throw new RuntimeException('The company has not been created yet.');
        }
        $n = app(CurrentTenant::class)->withoutTenancy(fn () => app(ProfileService::class)->seedCompany($companyId));

        return ['message' => "{$n} analyzer profile(s) added"];
    }

    private static function accounting(?string $companyId): array
    {
        if ($companyId === null) {
            throw new RuntimeException('The company has not been created yet.');
        }
        app(AccountingProvisioner::class)->provision($companyId); // departments now exist: adds their revenue accounts (idempotent)

        return ['message' => 'Chart of accounts and accounting period ready'];
    }

    /** Production-appropriate .env values that depend on what the visitor chose. */
    private static function environment(): array
    {
        $env = EnvWriter::default();
        $set = [];
        $companyName = InstallerState::load()['company']['name'] ?? null;
        if (is_string($companyName) && $companyName !== '') {
            $set['APP_NAME'] = $companyName; // written only now: editing .env restarts `artisan serve`, which would kill a request in flight
        }
        if ($env->get('APP_ENV') === 'production') {
            if (in_array($env->get('LOG_LEVEL'), [null, '', 'debug'], true)) {
                $set['LOG_LEVEL'] = 'warning';
            }
            if (str_starts_with((string) $env->get('APP_URL'), 'https://')) {
                $set += ['SESSION_SECURE_COOKIE' => true, 'SESSION_SAME_SITE' => 'lax'];
            }
        }
        $set += ['SESSION_DRIVER' => 'database', 'CACHE_STORE' => in_array($env->get('CACHE_STORE'), [null, '', 'file'], true) ? 'database' : $env->get('CACHE_STORE'), 'QUEUE_CONNECTION' => $env->get('QUEUE_CONNECTION') ?: 'database'];
        $env->set($set);
        Installer::forgetConfigCache();
        EnvBootstrap::release(); // from here on a fresh boot (config:cache below) must read the real drivers from .env

        return ['message' => 'Production settings written to .env'];
    }

    private static function optimize(): array
    {
        $warnings = [];
        foreach (['config:cache', 'route:cache', 'view:cache'] as $cmd) {
            try {
                if (Artisan::call($cmd) !== 0) {
                    $warnings[] = $cmd.' failed';
                }
            } catch (Throwable $e) {
                $warnings[] = $cmd.': '.mb_substr($e->getMessage(), 0, 120);
            }
        }

        return $warnings === [] ? ['message' => 'Configuration, routes and views cached'] : ['status' => 'warning', 'message' => 'Some caches could not be built ('.implode('; ', $warnings).'). The application works without them; run "php artisan optimize" later.'];
    }

    private static function lock(array $state): array
    {
        $company = $state['company'] ?? [];
        InstallState::writeLock([
            'company' => $company['name'] ?? null,
            'company_id' => $company['id'] ?? null,
            'owner_email' => $company['owner_email'] ?? null,
            'terms' => $state['terms'] ? ['version' => $state['terms']['version'], 'accepted_at' => $state['terms']['accepted_at'], 'by' => $state['terms']['name'], 'ip' => $state['terms']['ip'] ?? null] : null,
            'database' => ['host' => $state['database']['host'] ?? null, 'name' => $state['database']['database'] ?? null],
            'integrations' => $state['integrations'] ?? [],
            'demo' => (bool) ($state['options']['demo'] ?? false),
            'php' => PHP_VERSION,
            'channel' => $state['terms']['channel'] ?? 'web',
        ]);
        if (! empty($company['id']) && $state['terms']) {
            DB::table('install_acceptances')->where('terms_version', $state['terms']['version'])->where('accepted_at', $state['terms']['accepted_at'])->whereNull('company_id')->update(['company_id' => $company['id']]);
        }
        InstallKey::forget();
        InstallerState::clear();

        return ['message' => 'Installer locked'];
    }

    /** Never let a database password, key or path leak through an error message. */
    public static function scrub(string $message): string
    {
        $env = EnvWriter::default()->all();
        foreach (['DB_PASSWORD', 'APP_KEY', 'MAIL_PASSWORD', 'AWS_SECRET_ACCESS_KEY'] as $k) {
            if (($env[$k] ?? '') !== '') {
                $message = str_replace($env[$k], '••••', $message);
            }
        }

        return trim(mb_substr(str_replace(base_path().'/', '', $message), 0, 700));
    }
}
