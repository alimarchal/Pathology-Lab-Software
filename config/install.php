<?php

/*
| Web installer / `php artisan lab:install` settings. Nothing here is a secret.
| The installer is locked forever once storage/app/installed.json exists (delete that file by hand to re-run it: docs/guides/installation.md).
*/

return [
    // Written into installed.json and shown in the installation summary.
    'version' => env('LAB_VERSION') ?: (is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : '1.0.0'),

    // Paths are resolved lazily (see App\Support\Install\InstallPaths) so tests can point them at a scratch directory.
    'paths' => [
        'lock' => null,
        'key' => null,
        'state' => null,
        'env' => null,
        'env_example' => null,
        'public_link' => null,
        'storage_public' => null,
    ],

    // The one-time install key is required unless APP_ENV=local or INSTALL_OPEN=true.
    'open' => (bool) env('INSTALL_OPEN', false),

    // Requirements.
    'min_php' => '8.3.0',
    'min_postgres' => 16,
    'recommended_postgres' => 18,
    'extensions' => ['pdo_pgsql', 'mbstring', 'intl', 'openssl', 'fileinfo', 'zip', 'bcmath', 'ctype', 'json', 'curl', 'xml'],
    'pg_extensions' => ['pg_trgm', 'btree_gist'],

    // Only the test suite sets this, to exercise the real install-state logic (APP_ENV=testing counts as installed otherwise).
    'enforce_in_testing' => false,

    'logo_max_kb' => 4096,
];
