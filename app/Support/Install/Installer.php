<?php

namespace App\Support\Install;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Runtime preparation and the .env related actions shared by the web wizard and `lab:install`. */
final class Installer
{
    /**
     * While the app is not installed it must not depend on anything that needs the database or a configured .env:
     * sessions and cache go to files, queued work runs inline, and the database connection comes straight from the .env file
     * (so a stale config cache or process environment can never point the installer at the wrong server).
     */
    public static function applyRuntime(): void
    {
        if (! app()->runningUnitTests()) { // the test suite keeps its array drivers
            config(['session.driver' => 'file', 'session.encrypt' => false, 'cache.default' => 'file', 'queue.default' => 'sync', 'broadcasting.default' => 'null']);
        }
        self::applyDatabaseFromEnv();
    }

    public static function applyDatabaseFromEnv(): void
    {
        $env = EnvWriter::default()->all();
        if (($env['DB_DATABASE'] ?? '') === '' || ($env['DB_HOST'] ?? '') === '') {
            return;
        }
        self::useDatabase([
            'connection' => $env['DB_CONNECTION'] ?? 'pgsql', 'host' => $env['DB_HOST'], 'port' => (int) ($env['DB_PORT'] ?? 5432), 'database' => $env['DB_DATABASE'],
            'username' => $env['DB_USERNAME'] ?? '', 'password' => $env['DB_PASSWORD'] ?? '',
        ]);
    }

    /** @param array{host: string, port: int, database: string, username: string, password: string} $c */
    public static function useDatabase(array $c): void
    {
        // the installer screens set up PostgreSQL; an .env written by hand may name MariaDB
        $name = ($c['connection'] ?? '') === 'mariadb' ? 'mariadb' : 'pgsql';
        config([
            'database.default' => $name,
            "database.connections.{$name}.url" => null,
            "database.connections.{$name}.host" => $c['host'],
            "database.connections.{$name}.port" => $c['port'],
            "database.connections.{$name}.database" => $c['database'],
            "database.connections.{$name}.username" => $c['username'],
            "database.connections.{$name}.password" => $c['password'],
        ]);
        DB::purge($name);
    }

    /** @return array{host: string, port: int, database: string, username: string, has_password: bool}|null .env values, never the password itself */
    public static function savedDatabase(): ?array
    {
        $env = EnvWriter::default()->all();
        if (($env['DB_DATABASE'] ?? '') === '') {
            return null;
        }

        return ['host' => $env['DB_HOST'] ?? '', 'port' => (int) ($env['DB_PORT'] ?? 5432), 'database' => $env['DB_DATABASE'], 'username' => $env['DB_USERNAME'] ?? '', 'has_password' => ($env['DB_PASSWORD'] ?? '') !== ''];
    }

    /**
     * Test (and optionally create) the database; write .env only when everything required passes.
     * An empty password re-uses the one already saved in .env for the same host/port/user (a resumed installation).
     *
     * @param  array{host: string, port: int|string, database: string, username: string, password: string}  $c
     * @return array{saved: bool, probe: array<string, mixed>}
     */
    public static function saveDatabase(array $c, bool $create = false): array
    {
        $env = EnvWriter::default();
        if ($c['password'] === '' && ($env->get('DB_HOST') === $c['host']) && ((string) $env->get('DB_PORT') === (string) $c['port']) && ($env->get('DB_USERNAME') === $c['username'])) {
            $c['password'] = (string) $env->get('DB_PASSWORD', '');
        }

        $probe = new DatabaseProbe($c);
        $result = $probe->test();
        if ($result['state'] === 'missing_database' && $create && $result['can_create']) {
            $probe->create();
            $result = $probe->test();
        }
        if (! $result['ok']) {
            return ['saved' => false, 'probe' => $result];
        }

        $env->set(['DB_CONNECTION' => 'pgsql', 'DB_HOST' => $c['host'], 'DB_PORT' => (int) $c['port'], 'DB_DATABASE' => $c['database'], 'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password']]);
        self::forgetConfigCache();
        self::useDatabase(['host' => $c['host'], 'port' => (int) $c['port'], 'database' => $c['database'], 'username' => $c['username'], 'password' => $c['password']]);

        return ['saved' => true, 'probe' => $result];
    }

    public static function forgetConfigCache(): void
    {
        @unlink(base_path('bootstrap/cache/config.php'));
    }

    public static function setAppUrl(string $url): void
    {
        $url = rtrim($url, '/');
        if (preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._~\-/]*)?$#', $url) !== 1) {
            throw new InvalidArgumentException('That is not a valid address.');
        }
        EnvWriter::default()->set(['APP_URL' => $url]);
        self::forgetConfigCache();
        config(['app.url' => $url]);
    }

    /**
     * Optional integrations. Keys go to .env only (never the database, never the logs); the wizard keeps just the on/off choice.
     *
     * @param  array<string, mixed>  $d  already validated by IntegrationRules
     * @return array<string, string> the non-secret summary kept in the wizard state
     */
    public static function saveIntegrations(array $d): array
    {
        $env = [];
        $summary = ['storage' => 'local', 'mail' => 'log', 'whatsapp' => 'off', 'ai' => 'off'];

        if (($d['storage'] ?? 'local') === 's3') {
            $env += ['FILESYSTEM_DISK' => 's3', 'AWS_ACCESS_KEY_ID' => $d['aws_key'], 'AWS_SECRET_ACCESS_KEY' => $d['aws_secret'], 'AWS_DEFAULT_REGION' => $d['aws_region'], 'AWS_BUCKET' => $d['aws_bucket'],
                'AWS_ENDPOINT' => $d['aws_endpoint'] ?? '', 'AWS_USE_PATH_STYLE_ENDPOINT' => ! empty($d['aws_path_style'])];
            $summary['storage'] = 's3';
        } else {
            $env += ['FILESYSTEM_DISK' => 'local'];
        }

        if (($d['mail'] ?? 'log') === 'smtp') {
            $enc = $d['smtp_encryption'] ?? 'tls';
            $env += ['MAIL_MAILER' => 'smtp', 'MAIL_HOST' => $d['smtp_host'], 'MAIL_PORT' => (int) $d['smtp_port'], 'MAIL_USERNAME' => $d['smtp_username'] ?? '', 'MAIL_PASSWORD' => $d['smtp_password'] ?? '',
                'MAIL_SCHEME' => $enc === 'ssl' ? 'smtps' : 'smtp', 'MAIL_FROM_ADDRESS' => $d['mail_from_address'] ?? 'hello@example.com', 'MAIL_FROM_NAME' => $d['mail_from_name'] ?? config('app.name')];
            $summary['mail'] = 'smtp';
        } else {
            $env += ['MAIL_MAILER' => 'log'];
        }

        if (($d['whatsapp'] ?? 'off') === 'cloud') {
            $env += ['WHATSAPP_ENABLED' => true, 'WHATSAPP_PROVIDER' => 'cloud', 'WHATSAPP_PHONE_NUMBER_ID' => $d['wa_phone_number_id'], 'WHATSAPP_BUSINESS_ACCOUNT_ID' => $d['wa_business_account_id'] ?? '',
                'WHATSAPP_ACCESS_TOKEN' => $d['wa_access_token'], 'WHATSAPP_APP_SECRET' => $d['wa_app_secret'] ?? '', 'WHATSAPP_VERIFY_TOKEN' => ($d['wa_verify_token'] ?? '') !== '' ? $d['wa_verify_token'] : bin2hex(random_bytes(16))];
            $summary['whatsapp'] = 'cloud';
        }

        $providers = ['anthropic' => 'ANTHROPIC_API_KEY', 'openai' => 'OPENAI_API_KEY', 'gemini' => 'GEMINI_API_KEY', 'deepseek' => 'DEEPSEEK_API_KEY'];
        $ai = $d['ai'] ?? 'off';
        if (isset($providers[$ai])) {
            $env += ['AI_ENABLED' => true, $providers[$ai] => $d['ai_key'], 'AI_DEFAULT_PROVIDERS' => $ai];
            $summary['ai'] = $ai;
        }

        EnvWriter::default()->set($env);
        self::forgetConfigCache();

        return $summary;
    }

    /** Console/web: clear caches that could hold values from before the install. */
    public static function clearCaches(): void
    {
        self::forgetConfigCache();
        foreach (['route:clear', 'view:clear'] as $c) {
            try {
                Artisan::call($c);
            } catch (\Throwable) {
            }
        }
    }
}
