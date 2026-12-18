<?php

namespace App\Support\Install;

use Illuminate\Http\Request;
use InvalidArgumentException;

/** One-click repairs offered next to a failed requirement. Each one is safe to repeat and touches only the application's own folders and .env. */
final class AutoFix
{
    public const FIXES = ['permissions', 'env', 'app_key', 'storage_link', 'app_url'];

    /** @return array{ok: bool, message: string} */
    public static function run(string $fix, ?Request $request = null): array
    {
        return match ($fix) {
            'permissions' => self::permissions(),
            'env' => self::env(),
            'app_key' => self::appKey(),
            'storage_link' => self::link(),
            'app_url' => self::appUrl($request),
            default => throw new InvalidArgumentException('Unknown fix.'),
        };
    }

    private static function permissions(): array
    {
        $bad = [];
        foreach (['storage/app/public', 'storage/app/phi', 'storage/app/private-files', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/framework/mpdf', 'storage/logs', 'bootstrap/cache'] as $rel) {
            $path = base_path($rel);
            if (! is_dir($path)) {
                @mkdir($path, 0775, true);
            }
            if (is_dir($path) && ! is_writable($path)) {
                @chmod($path, 0775);
                clearstatcache(true, $path);
            }
            if (! is_dir($path) || ! is_writable($path)) {
                $bad[] = $rel;
            }
        }
        foreach ([storage_path(), storage_path('app'), storage_path('framework')] as $p) {
            if (is_dir($p) && ! is_writable($p)) {
                @chmod($p, 0775);
            }
        }

        return $bad === [] ? ['ok' => true, 'message' => 'Folders created and made writable.'] : ['ok' => false, 'message' => 'The web server user is not the owner of: '.implode(', ', $bad).'. Run the command shown below as an administrator.'];
    }

    private static function env(): array
    {
        $env = InstallPaths::env();
        if (! is_file($env)) {
            if (! @copy(InstallPaths::envExample(), $env)) {
                return ['ok' => false, 'message' => 'Could not create .env here. Create it with: cp .env.example .env'];
            }
            @chmod($env, 0640);
        }

        return self::appKey();
    }

    private static function appKey(): array
    {
        $w = EnvWriter::default();
        if (! $w->exists()) {
            return self::env();
        }
        if ($w->get('APP_KEY', '') === '') {
            $w->set(['APP_KEY' => 'base64:'.base64_encode(random_bytes(32))]);
            Installer::forgetConfigCache();
        }

        return ['ok' => true, 'message' => 'Application key generated. It takes effect on the next page load.'];
    }

    private static function link(): array
    {
        $r = (new StorageLinker)->ensure();

        return ['ok' => in_array($r['status'], ['ok', 'created', 'repaired'], true), 'message' => $r['message']];
    }

    private static function appUrl(?Request $request): array
    {
        if ($request === null) {
            return ['ok' => false, 'message' => 'No browser address available.'];
        }
        Installer::setAppUrl($request->getSchemeAndHttpHost());

        return ['ok' => true, 'message' => 'APP_URL set to '.$request->getSchemeAndHttpHost()];
    }
}
