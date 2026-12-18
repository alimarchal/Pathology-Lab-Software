<?php

namespace App\Support\Install;

use DateTimeZone;
use Illuminate\Http\Request;
use PDO;

/** "Can this server run the application?" A to Z, every line pass / warn / fail with a plain-language fix. Warnings never block the installer. */
final class RequirementsChecker
{
    /**
     * `fixable` names an automatic fix the wizard can run with one click (see AutoFix); `command` is a copyable shell command for a manual fix.
     *
     * @return list<array{key: string, group: string, label: string, status: 'pass'|'warn'|'fail', detail: string, fix: string|null, fixable: string|null, command: string|null}>
     */
    public function run(?Request $request = null): array
    {
        $c = [];
        $add = function (string $key, string $group, string $label, string $status, string $detail, ?string $fix = null) use (&$c): void {
            $c[] = ['key' => $key, 'group' => $group, 'label' => $label, 'status' => $status, 'detail' => $detail, 'fix' => $status === 'pass' ? null : $fix, 'fixable' => null, 'command' => null];
        };

        // PHP
        $min = (string) config('install.min_php');
        $add('php', 'php', 'PHP version', version_compare(PHP_VERSION, $min, '>=') ? 'pass' : 'fail', 'Running PHP '.PHP_VERSION.' (need '.$min.' or newer)',
            "Ask your host to switch this site to PHP {$min} or newer (cPanel: MultiPHP Manager; Ubuntu: install php8.3-fpm and point the web server at it).");

        $labels = ['pdo_pgsql' => 'PostgreSQL driver (pdo_pgsql)', 'mbstring' => 'mbstring', 'intl' => 'intl', 'openssl' => 'openssl', 'fileinfo' => 'fileinfo', 'zip' => 'zip',
            'bcmath' => 'bcmath', 'ctype' => 'ctype', 'json' => 'json', 'curl' => 'curl', 'xml' => 'xml'];
        foreach ((array) config('install.extensions') as $ext) {
            $has = extension_loaded($ext);
            $add('ext_'.$ext, 'php', 'PHP extension: '.($labels[$ext] ?? $ext), $has ? 'pass' : 'fail', $has ? 'Installed' : 'Missing',
                $ext === 'pdo_pgsql' ? 'Install it: sudo apt install php8.3-pgsql (Debian/Ubuntu), then restart PHP-FPM / Apache. On shared hosting enable "pgsql" and "pdo_pgsql" in the PHP extensions page.' : "Install and enable the PHP \"{$ext}\" extension (Debian/Ubuntu: sudo apt install php8.3-{$ext}), then restart PHP.");
        }
        $gd = extension_loaded('gd');
        $im = extension_loaded('imagick');
        $add('ext_image', 'php', 'PHP extension: gd or imagick (logo and report images)', $gd || $im ? 'pass' : 'fail', $gd ? 'gd installed' : ($im ? 'imagick installed' : 'Neither is installed'), 'Install one image library: sudo apt install php8.3-gd, then restart PHP.');

        // PHP limits
        $mem = self::bytes((string) ini_get('memory_limit'));
        $add('memory_limit', 'limits', 'memory_limit', $mem === -1 || $mem >= 256 * 1024 * 1024 ? 'pass' : ($mem >= 128 * 1024 * 1024 ? 'warn' : 'fail'),
            'Currently '.ini_get('memory_limit').' (256M or more recommended)', 'Set memory_limit = 256M in php.ini (or .user.ini on shared hosting) and restart PHP. Report PDFs need memory.');
        $upload = self::bytes((string) ini_get('upload_max_filesize'));
        $add('upload_max_filesize', 'limits', 'upload_max_filesize', $upload >= 20 * 1024 * 1024 ? 'pass' : 'warn', 'Currently '.ini_get('upload_max_filesize').' (20M or more recommended for scans and attachments)', 'Set upload_max_filesize = 30M in php.ini and restart PHP.');
        $post = self::bytes((string) ini_get('post_max_size'));
        $add('post_max_size', 'limits', 'post_max_size', $post === 0 || $post >= max($upload, 20 * 1024 * 1024) ? 'pass' : 'warn', 'Currently '.ini_get('post_max_size').' (must be at least upload_max_filesize)', 'Set post_max_size = 32M in php.ini (it must be larger than upload_max_filesize) and restart PHP.');
        $exec = (int) ini_get('max_execution_time');
        $add('max_execution_time', 'limits', 'max_execution_time', $exec === 0 || $exec >= 60 ? 'pass' : 'warn', $exec === 0 ? 'Unlimited' : "Currently {$exec} s (60 s or more recommended; the installer works in short steps either way)", 'Set max_execution_time = 120 in php.ini if installation steps time out.');

        // Folders and files
        foreach ([
            'storage' => ['storage/', storage_path()],
            'storage_app' => ['storage/app/', storage_path('app')],
            'storage_logs' => ['storage/logs/', storage_path('logs')],
            'storage_framework' => ['storage/framework/', storage_path('framework')],
            'storage_mpdf' => ['storage/framework/mpdf/ (PDF engine temp)', storage_path('framework/mpdf')],
            'bootstrap_cache' => ['bootstrap/cache/', base_path('bootstrap/cache')],
        ] as $key => [$label, $path]) {
            if (! is_dir($path)) {
                @mkdir($path, 0775, true);
            }
            $ok = is_dir($path) && is_writable($path);
            $add('w_'.$key, 'files', 'Writable: '.$label, $ok ? 'pass' : 'fail', $ok ? 'Writable' : 'Not writable', "Make the folder writable by the web server user: chown -R www-data:www-data {$label} && chmod -R ug+rwX {$label} (use your web server's user name).");
        }
        $envPath = InstallPaths::env();
        $envOk = is_file($envPath) ? is_writable($envPath) : (is_dir(dirname($envPath)) && is_writable(dirname($envPath)));
        $add('w_env', 'files', 'Writable: .env (settings file)', $envOk ? 'pass' : 'fail', is_file($envPath) ? ($envOk ? 'Exists and is writable' : 'Exists but is not writable') : ($envOk ? 'Will be created from .env.example' : 'Missing and the folder is not writable'),
            'Create it by copying .env.example to .env and make it writable by the web server user (chmod 640 .env; chown www-data .env).');
        $env = EnvWriter::default();
        $keyOk = $env->exists() ? ($env->get('APP_KEY', '') !== '' || (bool) getenv('APP_KEY')) : false;
        $add('app_key', 'files', 'Application key (APP_KEY)', $keyOk ? 'pass' : 'fail', $keyOk ? 'Set (it encrypts patient data: keep a copy in a safe place)' : 'Missing', 'The installer can generate it for you.');
        $built = is_file(public_path('build/manifest.json'));
        $add('assets', 'files', 'Front-end assets built (public/build)', $built ? 'pass' : 'fail', $built ? 'Present' : 'public/build/manifest.json is missing', 'Run "npm ci && npm run build" once on any computer and upload the public/build folder (the server itself does not need Node).');
        $sym = function_exists('symlink') && ! in_array('symlink', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
        $add('symlink', 'files', 'symlink() allowed (public storage link)', $sym ? 'pass' : 'warn', $sym ? 'Allowed' : 'Disabled by the host', 'The installer will use a documented fallback (see the installation guide) if it cannot create public/storage.');
        $linkOk = (new StorageLinker)->isHealthy();
        $add('storage_link', 'files', 'Public storage link (public/storage)', $linkOk ? 'pass' : 'warn', $linkOk ? 'Present' : 'Not created yet (the installer creates it for you)', 'Run: php artisan storage:link');
        $free = @disk_free_space(storage_path());
        $add('disk', 'files', 'Free disk space', $free === false || $free > 1024 ** 3 ? 'pass' : ($free > 200 * 1024 ** 2 ? 'warn' : 'fail'), $free === false ? 'Could not be read' : self::human((int) $free).' free (1 GB or more recommended)', 'Free some disk space; reports, images and backups grow over time.');

        // Web
        if ($request !== null) {
            $configured = rtrim((string) config('app.url'), '/');
            $actual = rtrim($request->getSchemeAndHttpHost(), '/');
            $add('app_url', 'web', 'APP_URL matches the address in your browser', $configured === $actual ? 'pass' : 'warn', "APP_URL is {$configured}; you are browsing {$actual}",
                'Use the "Set APP_URL to this address" button. A wrong APP_URL breaks e-mailed links, QR codes on reports and file URLs.');
            $https = $request->isSecure();
            $add('https', 'web', 'HTTPS', $https ? 'pass' : 'warn', $https ? 'Secure connection' : 'This page was opened over plain http', 'Install a TLS certificate (Let\'s Encrypt is free) before real patient data goes in. Passwords you type here travel unencrypted over http.');
        }

        // Database client, timezone
        $drivers = class_exists(PDO::class) ? PDO::getAvailableDrivers() : [];
        $add('pg_client', 'database', 'PostgreSQL client reachable from PHP', in_array('pgsql', $drivers, true) ? 'pass' : 'fail', in_array('pgsql', $drivers, true) ? 'PDO pgsql driver available (the connection itself is tested in the Database step)' : 'PDO has no pgsql driver', 'Install php-pgsql (see above). The server also needs PostgreSQL 16 or newer, on this machine or reachable over the network.');
        $tz = date_default_timezone_get();
        $tzOk = in_array($tz, DateTimeZone::listIdentifiers(), true);
        $add('timezone', 'system', 'Timezone', $tzOk ? 'pass' : 'warn', "PHP timezone is {$tz}; the application uses ".config('app.timezone').' internally and your lab timezone is chosen later', 'Set date.timezone = UTC in php.ini.');
        $ob = ini_get('open_basedir');
        $add('open_basedir', 'system', 'open_basedir restriction', $ob ? 'warn' : 'pass', $ob ? 'Restricted to: '.$ob : 'None', 'If PDFs or uploads fail, ask the host to include the project folder and the temp directory in open_basedir.');

        foreach ($c as &$row) {
            if ($row['status'] === 'pass') {
                continue;
            }
            $k = $row['key'];
            $row['fixable'] = match (true) {
                str_starts_with($k, 'w_') && $k !== 'w_env' => 'permissions',
                $k === 'w_env' => 'env',
                $k === 'app_key' => 'app_key',
                $k === 'storage_link' => 'storage_link',
                $k === 'app_url' => 'app_url',
                default => null,
            };
            $row['command'] = match (true) {
                $k === 'ext_image' => 'sudo apt install php8.3-gd && sudo systemctl restart php8.3-fpm',
                $k === 'ext_pdo_pgsql' || $k === 'pg_client' => 'sudo apt install php8.3-pgsql && sudo systemctl restart php8.3-fpm',
                str_starts_with($k, 'ext_') => 'sudo apt install php8.3-'.substr($k, 4).' && sudo systemctl restart php8.3-fpm',
                str_starts_with($k, 'w_') => 'sudo chown -R www-data:www-data storage bootstrap/cache && sudo chmod -R ug+rwX storage bootstrap/cache',
                $k === 'assets' => 'npm ci && npm run build',
                $k === 'storage_link' => 'php artisan storage:link',
                default => null,
            };
        }
        unset($row);

        return $c;
    }

    /** @param list<array{status: string}> $checks */
    public static function hasFailures(array $checks): bool
    {
        return collect($checks)->contains('status', 'fail');
    }

    public static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;

        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private static function human(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1).' GB' : round($bytes / 1024 ** 2).' MB';
    }
}
