<?php

/*
| Storage mode (addendum section 15): FILESYSTEM_DISK=local (default) keeps every file on this server; FILESYSTEM_DISK=s3 puts the
| `private`, `phi` and `public_assets` disks on one S3-compatible bucket (AWS S3, MinIO, Wasabi, Cloudflare R2) under separate key
| prefixes. Each disk can still be forced independently with LAB_PRIVATE_DISK / LAB_PHI_DISK / LAB_PUBLIC_ASSETS_DISK (= local | s3).
*/
$mode = env('FILESYSTEM_DISK', 'local') === 's3' ? 's3' : 'local';
$driverOf = fn (string $env) => (env($env) ?: $mode) === 's3' ? 's3' : 'local'; // an empty line in .env means "follow FILESYSTEM_DISK"

$s3 = fn (string $prefix, string $visibility) => array_filter([
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_BUCKET'),
    'url' => $visibility === 'public' ? env('AWS_URL') : null,
    'endpoint' => env('AWS_ENDPOINT') ?: null,
    'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    'root' => trim((string) env('AWS_ROOT_PREFIX', ''), '/') !== '' ? trim((string) env('AWS_ROOT_PREFIX'), '/').'/'.$prefix : $prefix,
    'visibility' => $visibility,
    // Server-side encryption at rest: AWS_SSE=AES256 (S3-managed keys) or aws:kms (+ AWS_SSE_KMS_KEY_ID). Empty = off.
    'options' => array_filter([
        'ServerSideEncryption' => env('AWS_SSE') ?: null,
        'SSEKMSKeyId' => env('AWS_SSE') === 'aws:kms' ? env('AWS_SSE_KMS_KEY_ID') : null,
    ]),
    'throw' => true,
    'report' => false,
], fn ($v) => $v !== null);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // false: no framework `storage/{path}` route (it accepts PUT outside the web middleware group, i.e. without CSRF).
            // Files are served only through App\Http\Controllers\AttachmentController (signed link + tenant + permission).
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // PHI (report PDFs, imaging, signatures): private, never served over HTTP. Use App\Support\Storage\EncryptedStorage to
        // read/write so the bytes are encrypted at rest as well.
        'phi' => $driverOf('LAB_PHI_DISK_DRIVER') === 's3' ? $s3('phi', 'private') : [
            'driver' => 'local',
            'root' => storage_path('app/phi'),
            'serve' => false,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // Clinical files that are not PHI-critical (QC files, exports): private, never web-served.
        'private' => $driverOf('LAB_PRIVATE_DISK_DRIVER') === 's3' ? $s3('private', 'private') : [
            'driver' => 'local',
            'root' => storage_path('app/private-files'),
            'serve' => false,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // Backup archives (lab:backup). Local by default (storage/app/backups: keep a copy OFF this server!). LAB_BACKUP_DISK_DRIVER=s3 sends them to
        // an S3-compatible bucket: LAB_BACKUP_BUCKET (defaults to AWS_BUCKET) under the key prefix `backups`. The archive itself is passphrase-encrypted.
        'backups' => env('LAB_BACKUP_DISK_DRIVER', 'local') === 's3'
            ? array_replace($s3('backups', 'private'), array_filter(['bucket' => env('LAB_BACKUP_BUCKET') ?: env('AWS_BUCKET')]))
            : [
                'driver' => 'local',
                'root' => env('LAB_BACKUP_PATH') ?: storage_path('app/backups'),
                'serve' => false,
                'visibility' => 'private',
                'throw' => true,
                'report' => false,
            ],

        // Branding assets (logo, header/footer images): small and shown on every printout.
        'public_assets' => $driverOf('LAB_PUBLIC_ASSETS_DISK_DRIVER') === 's3' ? $s3('public', 'public') : [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => true,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
