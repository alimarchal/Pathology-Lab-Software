<?php

namespace App\Support\Install;

use Throwable;

/**
 * Runs from bootstrap/app.php BEFORE the framework reads .env, only while the application is not installed yet:
 * a missing .env is created from .env.example and an empty APP_KEY is generated, so the very first request (and `php artisan`)
 * can start with no manual preparation. It does nothing once storage/app/installed.json exists and nothing in the test environment.
 * No framework helpers are available at this point, so this class only uses plain PHP and EnvWriter.
 */
final class EnvBootstrap
{
    /** @var array<string, string> */
    private const FORCED = ['SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync', 'BROADCAST_CONNECTION' => 'null'];

    /** Forget the install-time overrides so a fresh boot (config:cache, the first real request) reads .env. */
    public static function release(): void
    {
        foreach (self::FORCED as $k => $v) {
            if (getenv($k) === $v && ($_SERVER[$k] ?? null) === $v) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            }
        }
    }

    public static function run(string $basePath): void
    {
        // `php artisan test` hands its environment to the PHPUnit process: the overrides below would replace the values of phpunit.xml there
        if (PHP_SAPI === 'cli' && ($_SERVER['argv'][1] ?? '') === 'test') {
            return;
        }
        if ((getenv('APP_ENV') ?: ($_SERVER['APP_ENV'] ?? '')) === 'testing' || is_file($basePath.'/storage/app/installed.json')) {
            return;
        }

        // Until installed nothing may need the database: file sessions/cache and inline queues, set in the process environment BEFORE the framework
        // boots (providers resolve the cache/rate limiter at boot). The real values in .env are used again from the finish step on (see release()).
        foreach (self::FORCED as $k => $v) {
            if (getenv($k) === false) {
                putenv("{$k}={$v}");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
        }

        // a fresh clone has no runtime folders: the framework cannot even compile a view without them
        foreach (['storage/app/public', 'storage/app/phi', 'storage/app/private-files', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/framework/mpdf', 'storage/logs', 'bootstrap/cache'] as $dir) {
            if (! is_dir($basePath.'/'.$dir)) {
                @mkdir($basePath.'/'.$dir, 0775, true);
            }
        }

        try {
            $env = $basePath.'/.env';
            $example = $basePath.'/.env.example';
            $writer = new EnvWriter($env);

            if (! is_file($env)) {
                if (! is_file($example) || ! is_writable($basePath)) {
                    return;
                }
                copy($example, $env);
                @chmod($env, 0640);
                $writer = new EnvWriter($env);
                $writer->set(self::firstRunDefaults());
            }

            $key = $writer->get('APP_KEY');
            if (($key === null || $key === '') && ! getenv('APP_KEY') && is_writable($env)) {
                $writer->set(['APP_KEY' => 'base64:'.base64_encode(random_bytes(32))]);
                // the process environment was not loaded yet, so the framework will now see the new key
            }
        } catch (Throwable) {
            // the Requirements step explains what to fix (unwritable .env)
        }
    }

    /**
     * A first-run .env is always production-safe (APP_ENV=production, so the install key is required). The Host header is attacker-controlled
     * and is never allowed to switch the environment to "local"; a developer sets APP_ENV=local (or INSTALL_OPEN=true) on purpose.
     *
     * @return array<string, string>
     */
    private static function firstRunDefaults(): array
    {
        $out = ['APP_ENV' => 'production', 'APP_DEBUG' => 'false'];
        $hostHeader = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (preg_match('/^(?:[a-z0-9]([a-z0-9.\-]*[a-z0-9])?|\[[0-9a-f:]+\])(?::\d{1,5})?$/i', $hostHeader) === 1) {
            $https = ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            $out['APP_URL'] = ($https ? 'https' : 'http').'://'.strtolower($hostHeader);
        }

        return $out;
    }
}
