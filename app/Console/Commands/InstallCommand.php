<?php

namespace App\Console\Commands;

use App\Support\Install\AutoFix;
use App\Support\Install\BrandingStep;
use App\Support\Install\CompanyStep;
use App\Support\Install\DatabaseProbe;
use App\Support\Install\EnvWriter;
use App\Support\Install\Installer;
use App\Support\Install\InstallerState;
use App\Support\Install\InstallKey;
use App\Support\Install\InstallState;
use App\Support\Install\InstallTasks;
use App\Support\Install\RequirementsChecker;
use App\Support\Install\Verifier;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Terminal twin of the web wizard: same checks, same tasks, same state file (a half-finished web install can be finished here and the other way round).
 * Interactive by default; with --no-interaction every value comes from an option or a LAB_INSTALL_* environment variable.
 */
class InstallCommand extends Command
{
    protected $signature = 'lab:install
        {--check : Only run the requirements and database checks (also useful after moving to a new server); changes nothing}
        {--web : Prepare .env, APP_KEY and the install key, print the /install address and stop (finish in the browser)}
        {--db-host= : PostgreSQL host (env LAB_INSTALL_DB_HOST, default 127.0.0.1)}
        {--db-port= : PostgreSQL port (default 5432)}
        {--db-name= : Database name (default pathlab)}
        {--db-user= : Database user (default lab)}
        {--db-password= : Database password (prefer the env LAB_INSTALL_DB_PASSWORD: command lines are visible to other users)}
        {--create-db : Create the database if it does not exist and the user may}
        {--company= : Company display name}
        {--legal-name=}
        {--short-code=}
        {--phone=}
        {--email=}
        {--address=}
        {--city=}
        {--country=PK}
        {--timezone=Asia/Karachi}
        {--currency=PKR}
        {--ntn=}
        {--branch-name=Main Branch}
        {--branch-code=MAIN}
        {--owner-name=}
        {--owner-email=}
        {--owner-phone=}
        {--owner-password= : Prefer the env LAB_INSTALL_OWNER_PASSWORD}
        {--accept-terms : Accept the Terms and Conditions (required with --no-interaction)}
        {--accepted-by= : Name recorded as the person who accepted the terms (default: the owner name)}
        {--logo= : Path of a PNG/JPG logo}
        {--accent=#0B5FA5 : Report accent colour}
        {--preset=classic : Report layout classic|modern|compact}
        {--allow-unreviewed-ranges : Do not block approval while reference ranges are unreviewed (production installs block by default; see Settings > Clinical sign-off)}
        {--demo : Install the demo company (APP_ENV=local only)}
        {--no-optimize : Do not build the config/route/view caches}';

    protected $description = 'Interactive installer (use --no-interaction with options/env for scripted installs)';

    private bool $interactive;

    public function handle(): int
    {
        $this->interactive = $this->input->isInteractive();

        if ($this->option('check')) {
            return $this->check();
        }
        if (InstallState::isInstalled()) {
            if ($this->option('web')) {
                $this->components->info('This server is already installed; nothing to prepare. (To run the installer again delete storage/app/installed.json by hand.)');

                return self::SUCCESS;
            }
            $this->components->error('This server is already installed. To run the installer again delete storage/app/installed.json by hand (this does NOT touch the database).');

            return self::FAILURE;
        }

        AutoFix::run('env');
        Installer::forgetConfigCache();
        Installer::applyRuntime();

        if ($this->option('web')) {
            $key = InstallKey::current();
            $this->components->info('Ready for the browser installer.');
            $this->line('  Open:        '.rtrim((string) EnvWriter::default()->get('APP_URL', config('app.url')), '/').'/install');
            $this->line('  Install key: '.(InstallKey::required() ? "<options=bold>{$key}</>" : '(not needed: APP_ENV=local or INSTALL_OPEN=true)'));

            return self::SUCCESS;
        }

        $this->banner();
        $steps = [
            fn () => $this->stepRequirements(),
            fn () => $this->stepTerms(),
            fn () => $this->stepDatabase(),
            fn () => $this->stepInfra(),
            fn () => $this->stepCompany(),
            fn () => $this->stepProvision(),
            fn () => $this->stepBranding(),
            fn () => $this->stepFinish(),
        ];
        foreach ($steps as $step) {
            if (! $step()) {
                $this->newLine();
                $this->components->error('Installation stopped. Fix the problem above and run the same command again: it resumes where it stopped.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    // ---- steps ---------------------------------------------------------------------------------------------------------------

    private function banner(): void
    {
        $this->newLine();
        $this->line('  <options=bold>Pathology Lab ERP: installer</>  v'.config('install.version'));
        $this->line('  '.($this->interactive ? 'Answer the questions; press Enter to accept the value in [brackets].' : 'Non-interactive: values come from options and LAB_INSTALL_* environment variables.'));
        $this->newLine();
    }

    private function stepRequirements(): bool
    {
        $this->components->info('1/8  Requirements');
        $checks = (new RequirementsChecker)->run();
        $fixed = false;
        foreach ($checks as $c) {
            if ($c['status'] !== 'pass' && $c['fixable'] && in_array($c['fixable'], ['permissions', 'env', 'app_key', 'storage_link'], true)) {
                AutoFix::run($c['fixable']);
                $fixed = true;
            }
        }
        if ($fixed) {
            $checks = (new RequirementsChecker)->run();
        }
        $this->printChecks($checks);
        if (RequirementsChecker::hasFailures($checks)) {
            return false;
        }
        InstallerState::complete('welcome');
        InstallerState::complete('requirements');

        return true;
    }

    private function stepTerms(): bool
    {
        $this->components->info('2/8  Terms and Conditions (version '.config('terms.version').')');
        $name = $this->value('accepted-by', 'LAB_INSTALL_ACCEPTED_BY') ?: $this->value('owner-name', 'LAB_INSTALL_OWNER_NAME');
        if ($this->interactive) {
            foreach (config('terms.sections') as $s) {
                $this->line('  <options=bold>'.$s['heading'].'</>');
                $this->line('  '.wordwrap($s['body'], 100, "\n  "));
            }
            if (config('terms.is_template')) {
                $this->components->warn('This text is a TEMPLATE. The vendor must replace it with reviewed legal text.');
            }
            if (! $this->option('accept-terms') && ! confirm('Do you accept these Terms and Conditions?', false)) {
                $this->components->error('The installation cannot continue without accepting the terms.');

                return false;
            }
            $name = $name ?: text('Your full name (recorded as the person who accepted)', required: true);
        } elseif (! $this->option('accept-terms')) {
            $this->components->error('Pass --accept-terms to accept the Terms and Conditions (config/terms.php).');

            return false;
        } elseif ($name === '') {
            $this->components->error('Pass --accepted-by="Full Name" (or --owner-name).');

            return false;
        }
        InstallerState::update(function (array $s) use ($name) {
            $s['terms'] = ['version' => config('terms.version'), 'sha256' => hash('sha256', config('terms.version').json_encode(config('terms.sections'))), 'name' => $name, 'ip' => 'cli', 'accepted_at' => now()->toIso8601String(), 'channel' => 'cli'];

            return $s;
        });
        InstallerState::complete('terms');
        $this->line("  Accepted by {$name}.");

        return true;
    }

    private function stepDatabase(): bool
    {
        $this->components->info('3/8  Database (PostgreSQL 16 or newer)');
        $saved = Installer::savedDatabase();
        $c = [
            'host' => $this->ask2('db-host', 'LAB_INSTALL_DB_HOST', 'Host', $saved['host'] ?? '127.0.0.1'),
            'port' => (int) $this->ask2('db-port', 'LAB_INSTALL_DB_PORT', 'Port', (string) ($saved['port'] ?? 5432)),
            'database' => $this->ask2('db-name', 'LAB_INSTALL_DB_NAME', 'Database name', $saved['database'] ?? 'pathlab'),
            'username' => $this->ask2('db-user', 'LAB_INSTALL_DB_USER', 'User', $saved['username'] ?? 'lab'),
            'password' => (string) ($this->value('db-password', 'LAB_INSTALL_DB_PASSWORD') ?: ($this->interactive && ! ($saved['has_password'] ?? false) ? password('Password') : '')),
        ];
        try {
            $create = (bool) $this->option('create-db');
            $r = Installer::saveDatabase($c, $create);
            if (! $r['saved'] && $r['probe']['state'] === 'missing_database' && $r['probe']['can_create'] && ! $create && $this->interactive && confirm("Database \"{$c['database']}\" does not exist. Create it now?", true)) {
                $r = Installer::saveDatabase($c, true);
            }
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return false;
        }
        $this->printChecks($r['probe']['checks']);
        if (! $r['saved']) {
            if ($r['probe']['state'] === 'missing_database') {
                $this->line('  Add --create-db to let the installer create it'.($r['probe']['can_create'] ? '.' : ' (this user may not create databases).'));
            }

            return false;
        }
        InstallerState::update(function (array $s) use ($c, $r) {
            $s['database'] = ['host' => $c['host'], 'port' => $c['port'], 'database' => $c['database'], 'username' => $c['username'], 'server_version' => $r['probe']['server_version']];
            $s['options']['demo'] = (bool) $this->option('demo') && app()->environment('local');
            $s['options']['optimize'] = ! $this->option('no-optimize') && app()->environment('production');

            return $s;
        });
        InstallerState::complete('database');
        $this->line('  Saved to .env (mode 0640).');

        return true;
    }

    private function stepInfra(): bool
    {
        $this->components->info('4/8  Installing the database and core data');

        return $this->runGroup('infra', 'install');
    }

    private function stepCompany(): bool
    {
        $this->components->info('5/8  Company and owner');
        $state = InstallerState::load();
        if ($state['company']['demo'] ?? false) {
            $this->line('  Demo company installed (owner owner@demo-lab.test / demo-password-123: public demo credentials).');

            return true;
        }
        if (isset($state['company']['id']) && in_array('company', $state['done'], true)) {
            $this->line('  Company already created: '.$state['company']['name']);

            return true;
        }

        $d = [
            'name' => $this->ask2('company', 'LAB_INSTALL_COMPANY', 'Company (laboratory) name', ''),
            'legal_name' => (string) $this->value('legal-name', 'LAB_INSTALL_LEGAL_NAME'),
            'short_code' => (string) $this->value('short-code', 'LAB_INSTALL_SHORT_CODE'),
            'phone' => $this->ask2('phone', 'LAB_INSTALL_PHONE', 'Company phone', ''),
            'email' => $this->ask2('email', 'LAB_INSTALL_EMAIL', 'Company e-mail', ''),
            'address' => $this->ask2('address', 'LAB_INSTALL_ADDRESS', 'Address', ''),
            'city' => $this->ask2('city', 'LAB_INSTALL_CITY', 'City', ''),
            'country' => $this->ask2('country', 'LAB_INSTALL_COUNTRY', 'Country code', 'PK'),
            'timezone' => $this->ask2('timezone', 'LAB_INSTALL_TIMEZONE', 'Timezone', 'Asia/Karachi'),
            'currency' => $this->ask2('currency', 'LAB_INSTALL_CURRENCY', 'Currency', 'PKR'),
            'ntn' => (string) $this->value('ntn', 'LAB_INSTALL_NTN'),
            'branch_name' => $this->ask2('branch-name', 'LAB_INSTALL_BRANCH_NAME', 'First branch name', 'Main Branch'),
            'branch_code' => $this->ask2('branch-code', 'LAB_INSTALL_BRANCH_CODE', 'First branch code', 'MAIN'),
            'owner_name' => $this->ask2('owner-name', 'LAB_INSTALL_OWNER_NAME', 'Owner full name', ''),
            'owner_email' => $this->ask2('owner-email', 'LAB_INSTALL_OWNER_EMAIL', 'Owner e-mail (login)', ''),
            'owner_phone' => $this->ask2('owner-phone', 'LAB_INSTALL_OWNER_PHONE', 'Owner mobile', ''),
        ];
        $pw = (string) $this->value('owner-password', 'LAB_INSTALL_OWNER_PASSWORD');
        if ($pw === '' && $this->interactive) {
            $pw = password('Owner password (min '.config('access.password.min_length').' characters, upper + lower case and a number)', required: true);
            $again = password('Repeat the password', required: true);
            if ($pw !== $again) {
                $this->components->error('The two passwords differ.');

                return false;
            }
        }
        $d['owner_password'] = $pw;
        $d['owner_password_confirmation'] = $pw;
        $d['locale'] = 'en';
        if ($this->option('allow-unreviewed-ranges')) {
            $d['block_unreviewed_ranges'] = false;   // otherwise the company step decides: ON for production, OFF for local / testing
        }

        $v = Validator::make($d, CompanyStep::rules());
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->components->error($e);
            }

            return false;
        }

        $made = (new CompanyStep)->apply($d, $state['company']['id'] ?? null);
        EnvWriter::default()->set(['APP_NAME' => $d['name']]);
        InstallerState::update(function (array $s) use ($d, $made) {
            $s['company'] = ['id' => $made['company_id'], 'branch_id' => $made['branch_id'], 'name' => $d['name'], 'owner_name' => $d['owner_name'], 'owner_email' => $d['owner_email'], 'country' => strtoupper($d['country']), 'timezone' => $d['timezone'], 'currency' => strtoupper($d['currency']), 'short_code' => $d['short_code'], 'branch_name' => $d['branch_name'], 'branch_code' => $d['branch_code']];

            return $s;
        });
        $this->line("  Created {$d['name']} with owner {$d['owner_email']}.");

        return true;
    }

    private function stepProvision(): bool
    {
        $this->components->info('6/8  Loading the test catalog, analyzer profiles and chart of accounts');

        return $this->runGroup('provision', 'company');
    }

    private function stepBranding(): bool
    {
        $this->components->info('7/8  Branding (optional)');
        $state = InstallerState::load();
        $logo = (string) $this->value('logo', 'LAB_INSTALL_LOGO');
        if ($logo === '' && ! $this->option('accent')) {
            $this->line('  Using the default look. Upload the logo later in Settings > Branding.');
        } else {
            try {
                $file = $logo !== '' ? new UploadedFile($logo, basename($logo), null, null, true) : null;
                $v = Validator::make(['accent_color' => (string) $this->option('accent'), 'layout_preset' => (string) $this->option('preset')], ['accent_color' => BrandingStep::rules()['accent_color'], 'layout_preset' => BrandingStep::rules()['layout_preset']]);
                $v->validate();
                (new BrandingStep)->apply($state['company']['id'], $v->validated(), $file);
                $this->line('  Branding saved.');
            } catch (Throwable $e) {
                $this->components->warn('Branding was skipped: '.$e->getMessage());
            }
        }
        InstallerState::complete('branding');
        InstallerState::complete('integrations'); // integrations are set in .env or the web wizard; the defaults (local files, log mail, no WhatsApp, no AI) need nothing here

        return true;
    }

    private function stepFinish(): bool
    {
        $this->components->info('8/8  Final checks and lock');
        $state = InstallerState::load();
        $company = $state['company'] ?? [];
        if (! $this->runGroup('finish', null)) {
            return false;
        }
        $url = rtrim((string) EnvWriter::default()->get('APP_URL', config('app.url')), '/');
        $this->newLine();
        $this->components->info('Installation complete.');
        $this->line('  Company:  '.($company['name'] ?? ''));
        $this->line('  Login:    '.$url.'/login   ('.($company['owner_email'] ?? '').')');
        $this->line('  Next:     queue worker and scheduler (docs/guides/installation.md), nightly database backup, keep a copy of .env (APP_KEY!).');

        return true;
    }

    // ---- check mode ----------------------------------------------------------------------------------------------------------

    private function check(): int
    {
        $this->components->info('Requirements');
        $checks = (new RequirementsChecker)->run();
        $this->printChecks($checks);
        $bad = RequirementsChecker::hasFailures($checks);

        $env = EnvWriter::default();
        if (($env->get('DB_DATABASE') ?? '') !== '') {
            $this->components->info('Database');
            try {
                $r = (new DatabaseProbe(['host' => (string) $env->get('DB_HOST'), 'port' => (int) $env->get('DB_PORT', '5432'), 'database' => (string) $env->get('DB_DATABASE'), 'username' => (string) $env->get('DB_USERNAME'), 'password' => (string) $env->get('DB_PASSWORD', '')]))->test();
                $this->printChecks(array_map(fn ($c) => $c + ['fix' => $c['fix']], $r['checks']));
                $bad = $bad || ! $r['ok'];
            } catch (Throwable $e) {
                $this->components->error($e->getMessage());
                $bad = true;
            }
            if (InstallState::isInstalled()) {
                Installer::applyDatabaseFromEnv();
                $this->components->info('Installed system');
                $v = (new Verifier)->run(InstallState::lockData()['company_id'] ?? null);
                $this->printChecks(array_map(fn ($c) => $c + ['fix' => null], $v));
                $bad = $bad || Verifier::failed($v);
            }
        }

        return $bad ? self::FAILURE : self::SUCCESS;
    }

    // ---- helpers -------------------------------------------------------------------------------------------------------------

    private function runGroup(string $group, ?string $stepDone): bool
    {
        $ok = InstallTasks::runAll($group, function (string $key, ?array $t) {
            $icon = ($t['status'] ?? '') === 'failed' ? '<fg=red>FAIL</>' : (($t['status'] ?? '') === 'warning' ? '<fg=yellow>WARN</>' : '<fg=green> OK </>');
            $this->line("  [{$icon}] ".str_pad($key, 18).' '.($t['message'] ?? '').(isset($t['ms']) ? ' ('.$t['ms'].' ms)' : ''));
        });
        if (! $ok) {
            $state = InstallerState::load();
            foreach (InstallTasks::view($group, $state) as $t) {
                if ($t['status'] === 'failed') {
                    $this->components->error("{$t['key']}: {$t['error']}");
                }
            }
            InstallTasks::retry($group);

            return false;
        }
        if ($stepDone) {
            InstallerState::complete($stepDone);
        }

        return true;
    }

    /** @param list<array<string, mixed>> $checks */
    private function printChecks(array $checks): void
    {
        foreach ($checks as $c) {
            $tag = match ($c['status']) {
                'pass' => '<fg=green> OK </>', 'warn' => '<fg=yellow>WARN</>', default => '<fg=red>FAIL</>'
            };
            $label = $c['label'];
            $detail = $c['detail'] ?? '';
            $this->line("  [{$tag}] {$label}".($detail !== '' ? ": {$detail}" : ''));
            if ($c['status'] !== 'pass' && ! empty($c['fix'])) {
                $this->line('         <fg=gray>Fix: '.$c['fix'].'</>');
            }
            if ($c['status'] !== 'pass' && ! empty($c['command'])) {
                $this->line('         <fg=gray>$ '.$c['command'].'</>');
            }
        }
    }

    private function value(string $option, string $env): string
    {
        $v = $this->option($option);
        if (is_string($v) && $v !== '' && ! in_array($option, ['country', 'timezone', 'currency', 'branch-name', 'branch-code'], true)) {
            return $v;
        }

        return (string) (getenv($env) ?: (is_string($v) ? $v : ''));
    }

    /** option / env / prompt (interactive) / default */
    private function ask2(string $option, string $env, string $label, string $default): string
    {
        $given = $this->value($option, $env);
        $defaulted = in_array($option, ['country', 'timezone', 'currency', 'branch-name', 'branch-code'], true);
        if ($given !== '' && ! ($defaulted && $given === $this->getDefinition()->getOption($option)->getDefault() && $this->interactive)) {
            return $given;
        }
        if ($this->interactive) {
            return trim((string) text($label, default: $given !== '' ? $given : $default, required: $default !== '' ? false : true));
        }

        return $given !== '' ? $given : $default;
    }
}
