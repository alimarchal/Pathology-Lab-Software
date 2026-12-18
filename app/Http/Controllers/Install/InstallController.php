<?php

namespace App\Http\Controllers\Install;

use App\Http\Controllers\Controller;
use App\Support\Install\AutoFix;
use App\Support\Install\BrandingStep;
use App\Support\Install\CompanyStep;
use App\Support\Install\DatabaseProbe;
use App\Support\Install\EnvWriter;
use App\Support\Install\Installer;
use App\Support\Install\InstallerState;
use App\Support\Install\InstallKey;
use App\Support\Install\InstallTasks;
use App\Support\Install\RequirementsChecker;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

/** The web installer. JSON API for the single-page wizard in resources/js/installer. Every endpoint is idempotent. */
class InstallController extends Controller
{
    public function page(Request $request)
    {
        // `php artisan serve` / `php -S` print error_log() lines in the terminal: show the install key where the person who started the server looks
        if (PHP_SAPI === 'cli-server' && InstallKey::required() && $request->session()->get('installer_unlocked') !== true) {
            error_log('[Pathology Lab ERP] Installer is open. Install key: '.InstallKey::current().'   (also: php artisan lab:install-key)');
        }
        $built = is_file(public_path('build/manifest.json')) || is_file(public_path('hot'));

        return response()->view($built ? 'install' : 'install-fallback', ['boot' => $this->payload($request)])->header('Cache-Control', 'no-store');
    }

    public function state(Request $request): JsonResponse
    {
        return response()->json($this->payload($request));
    }

    public function unlock(Request $request): JsonResponse
    {
        $key = (string) $request->validate(['key' => ['required', 'string', 'max:80']])['key'];
        if (! InstallKey::matches($key)) {
            usleep(400_000);

            return response()->json(['message' => 'That install key is not correct.', 'errors' => ['key' => ['That install key is not correct.']]], 422);
        }
        $request->session()->regenerate();
        $request->session()->put('installer_unlocked', true);

        return response()->json($this->payload($request));
    }

    public function locale(Request $request): JsonResponse
    {
        $locale = $request->validate(['locale' => ['required', 'in:en,ur']])['locale'];
        InstallerState::update(function (array $s) use ($locale) {
            $s['locale'] = $locale;

            return $s;
        });

        return response()->json($this->payload($request));
    }

    public function welcome(Request $request): JsonResponse
    {
        $this->guard($request);
        InstallerState::complete('welcome');

        return response()->json($this->payload($request));
    }

    public function back(Request $request): JsonResponse
    {
        $this->guard($request);
        $step = $request->validate(['step' => ['required', Rule::in(InstallerState::STEPS)]])['step'];
        $state = InstallerState::load();
        // going back is always allowed; going forward only to a step whose predecessors are all done
        abort_unless(InstallerState::unlocked($state, $step), 422, 'That step is not available yet.');
        InstallerState::update(function (array $s) use ($step) {
            $s['current'] = $step;

            return $s;
        });

        return response()->json($this->payload($request));
    }

    public function terms(Request $request): JsonResponse
    {
        $this->guard($request, 'welcome');
        $d = $request->validate(['accept' => ['accepted'], 'name' => ['required', 'string', 'min:2', 'max:150']]);
        $at = now()->toIso8601String();
        InstallerState::update(function (array $s) use ($d, $request, $at) {
            // accepting again (same version) keeps the first acceptance time
            if (($s['terms']['version'] ?? null) !== config('terms.version') || ($s['terms']['sha256'] ?? null) !== self::termsHash()) {
                $s['terms'] = ['version' => config('terms.version'), 'sha256' => self::termsHash(), 'name' => trim($d['name']), 'ip' => $request->ip(), 'accepted_at' => $at, 'channel' => 'web'];
            } else {
                $s['terms']['name'] = trim($d['name']);
            }

            return $s;
        });
        InstallerState::complete('terms');

        return response()->json($this->payload($request));
    }

    public function requirements(Request $request): JsonResponse
    {
        $this->guard($request, 'terms');
        $checks = (new RequirementsChecker)->run($request);
        if (! RequirementsChecker::hasFailures($checks)) {
            InstallerState::complete('requirements');
        }

        return response()->json($this->payload($request) + ['checks' => $checks]);
    }

    public function fix(Request $request): JsonResponse
    {
        $this->guard($request, 'terms');
        $fix = $request->validate(['fix' => ['required', Rule::in(AutoFix::FIXES)]])['fix'];
        $result = AutoFix::run($fix, $request);

        return response()->json(['result' => $result, 'checks' => (new RequirementsChecker)->run($request)]);
    }

    public function database(Request $request): JsonResponse
    {
        $this->guard($request, 'requirements');
        $d = $request->validate([
            'host' => ['required', 'string', 'max:253'], 'port' => ['required', 'integer', 'between:1,65535'], 'database' => ['required', 'string', 'max:63'],
            'username' => ['required', 'string', 'max:63'], 'password' => ['nullable', 'string', 'max:200'], 'create' => ['sometimes', 'boolean'], 'save' => ['sometimes', 'boolean'],
        ]);
        $d['password'] = (string) ($d['password'] ?? '');

        try {
            if ($request->boolean('save')) {
                $r = Installer::saveDatabase($d, $request->boolean('create'));
                if ($r['saved']) {
                    InstallerState::update(function (array $s) use ($d, $r) {
                        $s['database'] = ['host' => $d['host'], 'port' => (int) $d['port'], 'database' => $d['database'], 'username' => $d['username'], 'server_version' => $r['probe']['server_version']];

                        return $s;
                    });
                    InstallerState::complete('database');
                }
                $probe = $r['probe'];
                $saved = $r['saved'];
            } else {
                $probe = (new DatabaseProbe($d + ['password' => $d['password'] === '' ? (string) EnvWriter::default()->get('DB_PASSWORD', '') : $d['password']]))->test();
                $saved = false;
            }
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['host' => [$e->getMessage()]]], 422);
        }

        return response()->json($this->payload($request) + ['probe' => $probe, 'saved' => $saved]);
    }

    public function options(Request $request): JsonResponse
    {
        $this->guard($request, 'database');
        $d = $request->validate(['demo' => ['sometimes', 'boolean'], 'optimize' => ['sometimes', 'boolean']]);
        InstallerState::update(function (array $s) use ($d) {
            if (array_key_exists('demo', $d)) {
                $s['options']['demo'] = $d['demo'] && app()->environment('local') && ! InstallerState::isDone('install');
            }
            if (array_key_exists('optimize', $d)) {
                $s['options']['optimize'] = (bool) $d['optimize'];
            }

            return $s;
        });

        return response()->json($this->payload($request));
    }

    public function run(Request $request, string $group): JsonResponse
    {
        $this->guard($request, match ($group) {
            'infra' => 'database', 'provision' => 'install', default => 'integrations'
        });
        if ($group === 'provision') {
            abort_unless(! empty(InstallerState::load()['company']['id']), 422, 'Create the company first.');
        }
        if ($group === 'infra') {
            InstallerState::update(function (array $s) {
                $s['options']['optimize'] ??= app()->environment('production');

                return $s;
            });
            Installer::applyDatabaseFromEnv();
        }
        $before = InstallerState::load();
        $result = InstallTasks::runNext($group);

        if ($result['complete']) {
            if ($group === 'infra') {
                InstallerState::complete('install');
            } elseif ($group === 'provision') {
                InstallerState::complete('company');
            }
        }

        $out = ['result' => $result];
        if ($group === 'finish' && $result['complete']) {
            $out['summary'] = $this->summary($before, $request);
            $out['installed'] = true;

            return response()->json($out);
        }

        return response()->json($out + $this->payload($request));
    }

    public function retry(Request $request, string $group): JsonResponse
    {
        $this->guard($request);
        InstallTasks::retry($group);

        return response()->json($this->payload($request));
    }

    public function company(Request $request): JsonResponse
    {
        $this->guard($request, 'install');
        $state = InstallerState::load();
        abort_if($state['company']['demo'] ?? false, 422, 'The demo company is already created.');
        $existing = $state['company']['id'] ?? null;
        $d = $request->validate(CompanyStep::rules(passwordRequired: $existing === null));
        $d['locale'] = $state['locale'];

        try {
            $made = (new CompanyStep)->apply($d, $existing);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Could not create the company: '.InstallTasks::scrub($e->getMessage())], 422);
        }

        InstallerState::update(function (array $s) use ($d, $made) {
            $s['company'] = ['id' => $made['company_id'], 'branch_id' => $made['branch_id'], 'name' => $d['name'], 'owner_name' => $d['owner_name'], 'owner_email' => $d['owner_email'], 'country' => strtoupper($d['country']), 'timezone' => $d['timezone'], 'currency' => strtoupper($d['currency']), 'short_code' => $d['short_code'] ?? null,
                'phone' => $d['phone'], 'email' => $d['email'], 'address' => $d['address'], 'city' => $d['city'], 'owner_phone' => $d['owner_phone'], 'block_unreviewed_ranges' => array_key_exists('block_unreviewed_ranges', $d) ? (bool) $d['block_unreviewed_ranges'] : app()->isProduction(), 'legal_name' => $d['legal_name'] ?? null, 'ntn' => $d['ntn'] ?? null, 'branch_name' => $d['branch_name'] ?? 'Main Branch', 'branch_code' => $d['branch_code'] ?? 'MAIN'];
            $s['tasks']['provision'] = [];

            return $s;
        });
        Installer::forgetConfigCache();

        return response()->json($this->payload($request));
    }

    public function branding(Request $request): JsonResponse
    {
        $this->guard($request, 'company');
        $state = InstallerState::load();
        $companyId = $state['company']['id'] ?? null;
        abort_if($companyId === null, 422, 'Create the company first.');

        if ($request->boolean('skip')) {
            InstallerState::update(function (array $s) {
                $s['branding'] = ['skipped' => true];

                return $s;
            });
        } else {
            $d = $request->validate(BrandingStep::rules(), ['logo.mimes' => 'Upload a PNG, JPG or WebP picture. SVG is not accepted because it can carry scripts.']);
            try {
                $r = (new BrandingStep)->apply($companyId, $d, $request->file('logo'));
            } catch (InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['logo' => [$e->getMessage()]]], 422);
            }
            InstallerState::update(function (array $s) use ($r) {
                $s['branding'] = ['skipped' => false] + $r;

                return $s;
            });
        }
        InstallerState::complete('branding');

        return response()->json($this->payload($request));
    }

    public function integrations(Request $request): JsonResponse
    {
        $this->guard($request, 'branding');
        if ($request->boolean('skip')) {
            InstallerState::complete('integrations');

            return response()->json($this->payload($request));
        }

        $d = $request->validate([
            'storage' => ['required', 'in:local,s3'],
            'aws_key' => ['required_if:storage,s3', 'nullable', 'string', 'max:128'], 'aws_secret' => ['required_if:storage,s3', 'nullable', 'string', 'max:200'],
            'aws_region' => ['required_if:storage,s3', 'nullable', 'string', 'max:40'], 'aws_bucket' => ['required_if:storage,s3', 'nullable', 'string', 'max:100'],
            'aws_endpoint' => ['nullable', 'url', 'max:200'], 'aws_path_style' => ['sometimes', 'boolean'],
            'mail' => ['required', 'in:log,smtp'],
            'smtp_host' => ['required_if:mail,smtp', 'nullable', 'string', 'max:200'], 'smtp_port' => ['required_if:mail,smtp', 'nullable', 'integer', 'between:1,65535'],
            'smtp_username' => ['nullable', 'string', 'max:200'], 'smtp_password' => ['nullable', 'string', 'max:200'], 'smtp_encryption' => ['nullable', 'in:tls,ssl,none'],
            'mail_from_address' => ['nullable', 'email', 'max:190'], 'mail_from_name' => ['nullable', 'string', 'max:100'],
            'whatsapp' => ['required', 'in:off,cloud'],
            'wa_phone_number_id' => ['required_if:whatsapp,cloud', 'nullable', 'string', 'max:60'], 'wa_business_account_id' => ['nullable', 'string', 'max:60'],
            'wa_access_token' => ['required_if:whatsapp,cloud', 'nullable', 'string', 'max:600'], 'wa_app_secret' => ['nullable', 'string', 'max:200'],
            'ai' => ['required', 'in:off,anthropic,openai,gemini,deepseek'], 'ai_key' => ['required_unless:ai,off', 'nullable', 'string', 'max:300'],
        ]);

        try {
            $summary = Installer::saveIntegrations($d);
        } catch (Throwable $e) {
            return response()->json(['message' => InstallTasks::scrub($e->getMessage())], 422);
        }
        InstallerState::update(function (array $s) use ($summary) {
            $s['integrations'] = $summary;

            return $s;
        });
        InstallerState::complete('integrations');

        return response()->json($this->payload($request));
    }

    // ------------------------------------------------------------------------------------------------------------------------------

    /** Access control: the install key (when required) and that earlier steps are done. */
    private function guard(Request $request, ?string $needsDone = null): void
    {
        abort_unless(! InstallKey::required() || $request->session()->get('installer_unlocked') === true, 403, 'Enter the install key first.');
        if ($needsDone !== null) {
            abort_unless(InstallerState::unlocked(InstallerState::load(), $needsDone) && in_array($needsDone, InstallerState::load()['done'], true), 422, 'Finish the earlier steps first.');
        }
    }

    public static function termsHash(): string
    {
        return hash('sha256', config('terms.version').json_encode(config('terms.sections')));
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $state = InstallerState::load();
        $required = InstallKey::required();
        $unlocked = ! $required || $request->session()->get('installer_unlocked') === true;
        $base = [
            'csrf' => csrf_token(),
            'locale' => $state['locale'],
            'key_required' => $required,
            'unlocked' => $unlocked,
            'steps' => InstallerState::STEPS,
            'app_name' => 'Pathology Lab ERP',
            'version' => config('install.version'),
        ];
        if (! $unlocked) {
            return $base + ['current' => 'welcome', 'done' => []];
        }

        $env = EnvWriter::default();
        $terms = config('terms');

        return $base + [
            'current' => in_array($state['current'], InstallerState::STEPS, true) ? $state['current'] : InstallerState::firstOpen($state),
            'done' => $state['done'],
            'terms' => ['title' => $terms['title'], 'version' => $terms['version'], 'is_template' => $terms['is_template'], 'sections' => $terms['sections'],
                'accepted' => ($state['terms']['sha256'] ?? null) === self::termsHash(), 'name' => $state['terms']['name'] ?? ''],
            'database' => ['saved' => Installer::savedDatabase(), 'defaults' => ['host' => '127.0.0.1', 'port' => 5432, 'database' => 'pathlab', 'username' => 'lab'], 'server_version' => $state['database']['server_version'] ?? null],
            'options' => $state['options'] + ['demo_available' => app()->environment('local')],
            'tasks' => ['infra' => InstallTasks::view('infra', $state), 'provision' => InstallTasks::view('provision', $state), 'finish' => InstallTasks::view('finish', $state)],
            'company' => $state['company'],
            'defaults' => ['country' => 'PK', 'timezone' => 'Asia/Karachi', 'currency' => 'PKR', 'branch_name' => 'Main Branch', 'branch_code' => 'MAIN', 'block_unreviewed_ranges' => app()->isProduction(), 'password_min' => (int) config('access.password.min_length', 10),
                'timezones' => DateTimeZone::listIdentifiers()],
            'branding' => $state['branding'],
            'integrations' => $state['integrations'],
            'verification' => $state['verification'],
            'environment' => ['app_env' => $env->get('APP_ENV') ?: app()->environment(), 'app_url' => $env->get('APP_URL'), 'https' => $request->isSecure(), 'php' => PHP_VERSION, 'url' => $request->getSchemeAndHttpHost()],
        ];
    }

    /** Non-secret summary shown (and printable / exportable) when the installation is finished. @return array<string, mixed> */
    private function summary(array $state, Request $request): array
    {
        $env = EnvWriter::default();
        $c = $state['company'] ?? [];
        $url = rtrim((string) $env->get('APP_URL', $request->getSchemeAndHttpHost()), '/');

        return [
            'application' => 'Pathology Lab ERP', 'version' => config('install.version'), 'installed_at' => now()->toIso8601String(),
            'company' => ['name' => $c['name'] ?? null, 'short_code' => $c['short_code'] ?? null, 'country' => $c['country'] ?? null, 'timezone' => $c['timezone'] ?? null, 'currency' => $c['currency'] ?? null, 'branch' => ($c['branch_name'] ?? 'Main Branch').' ('.($c['branch_code'] ?? 'MAIN').')'],
            'owner' => ['name' => $c['owner_name'] ?? null, 'email' => $c['owner_email'] ?? null, 'password' => 'the one you chose (not stored here)'],
            'login_url' => $url.'/login', 'app_url' => $url, 'environment' => $env->get('APP_ENV'),
            'database' => ['host' => $state['database']['host'] ?? null, 'port' => $state['database']['port'] ?? null, 'name' => $state['database']['database'] ?? null, 'server' => $state['database']['server_version'] ?? null],
            'terms' => $state['terms'] ? ['version' => $state['terms']['version'], 'accepted_by' => $state['terms']['name'], 'accepted_at' => $state['terms']['accepted_at']] : null,
            'integrations' => $state['integrations'], 'demo' => (bool) ($state['options']['demo'] ?? false),
            'checks' => $state['verification'] ?? [], 'tasks' => $state['tasks'],
            'next_steps' => [
                'Start the queue worker: php artisan queue:work --tries=3 --max-time=3600 (use supervisor or systemd, see docs/deploy.md).',
                'Add the scheduler to cron: * * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1',
                'Back up the database nightly and keep a safe copy of .env, above all APP_KEY (encrypted patient data cannot be read without it).',
                'Analyzer instruments: run php artisan analyzer:listen under supervisor when you connect machines (docs/analyzers.md).',
                'Every reference range must be signed off by a pathologist before clinical use.',
            ],
        ];
    }
}
