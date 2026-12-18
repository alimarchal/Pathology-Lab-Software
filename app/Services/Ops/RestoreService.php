<?php

namespace App\Services\Ops;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * lab:restore. Default: restore into a NEW database and a NEW files folder; the live database and files are never touched. Overwriting the
 * live database is a separate, explicit mode (the command asks for a typed confirmation first). Order: checksum of the archive against its
 * manifest -> decrypt -> checksum of every entry -> create database -> pg_restore -> files -> row counts compared with the manifest.
 */
class RestoreService
{
    public function __construct(private readonly BackupCrypto $crypto) {}

    /**
     * @return array{database: string, files_dir: ?string, env_dir: ?string, manifest: array<string, mixed>, expected_counts: array<string, int>, actual_counts: array<string, int>, mismatches: list<string>, key_matches: bool, encrypted: bool, warnings: list<string>}
     */
    public function restore(string $archive, ?string $newDatabase = null, bool $overwriteLive = false, ?string $passphrase = null, ?string $filesTo = null): array
    {
        $warnings = [];
        $work = storage_path('app/restore-work/'.Str::uuid7());
        File::ensureDirectoryExists($work, 0700);

        try {
            [$local, $sidecar] = $this->fetch($archive, $work);
            $encrypted = BackupCrypto::isEncrypted($local);

            if ($sidecar !== null) {
                if (($sidecar['sha256'] ?? null) !== hash_file('sha256', $local)) {
                    throw new RuntimeException('Checksum mismatch: the archive does not match its manifest. It is damaged or was modified; nothing was restored.');
                }
            } else {
                $warnings[] = 'No .manifest.json next to the archive: its checksum could not be checked before decrypting. Encrypted archives are still authenticated chunk by chunk.';
            }

            $zipPath = $local;
            if ($encrypted) {
                $passphrase ??= (string) config('backup.passphrase');
                if ($passphrase === '') {
                    throw new RuntimeException('This archive is encrypted. Give the passphrase (BACKUP_PASSPHRASE or --passphrase-env).');
                }
                $zipPath = $work.'/archive.zip';
                $this->crypto->decryptFile($local, $zipPath, $passphrase);
            }

            $extract = $work.'/x';
            $manifest = $this->extract($zipPath, $extract);

            $tools = PgTools::forDefault($this->serverMajor());
            $live = $tools->database();
            $target = $overwriteLive ? $live : ($newDatabase ?: $live.'_restore_'.now()->format('Ymd_His'));
            PgTools::assertDatabaseName($target);
            if (! $overwriteLive && $target === $live) {
                throw new RuntimeException('The target is the live database. Use --force-overwrite to replace it on purpose.');
            }
            if (! $tools->available('pg_restore')) {
                throw new RuntimeException('pg_restore was not found. Install the PostgreSQL client tools (same major version as the server) or set LAB_PG_RESTORE / LAB_PG_BIN_DIR.');
            }

            $created = false;
            if (! $overwriteLive) {
                $tools->createDatabase($target);
                $created = true;
            }

            try {
                $args = ['--no-owner', '--no-privileges', '--exit-on-error', '--dbname='.$target, $extract.'/database.dump'];
                if ($overwriteLive) {
                    array_unshift($args, '--clean', '--if-exists');
                }
                $tools->runOrFail('pg_restore', $args);
            } catch (\Throwable $e) {
                if ($created) {
                    $tools->dropDatabase($target); // never leave a half-restored database behind
                }

                throw $e;
            }

            [$filesDir, $envDir] = $this->restoreFiles($extract, $overwriteLive, $filesTo);

            $expected = array_map('intval', (array) ($manifest['row_counts'] ?? []));
            $actual = $this->countsIn($tools, $target, array_keys($expected));
            $mismatches = [];
            foreach ($expected as $t => $n) {
                if (($actual[$t] ?? null) !== $n) {
                    $mismatches[] = "{$t}: expected {$n}, restored ".($actual[$t] ?? 'missing');
                }
            }

            $keyMatches = ($manifest['app_key_fingerprint'] ?? null) === BackupService::keyFingerprint();

            return ['database' => $target, 'files_dir' => $filesDir, 'env_dir' => $envDir, 'manifest' => $manifest, 'expected_counts' => $expected, 'actual_counts' => $actual,
                'mismatches' => $mismatches, 'key_matches' => $keyMatches, 'encrypted' => $encrypted, 'warnings' => $warnings];
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** @return array{0: string, 1: ?array<string, mixed>} local path of the archive and its decoded sidecar manifest, if any */
    private function fetch(string $archive, string $work): array
    {
        if (is_file($archive)) {
            $side = is_file($archive.'.manifest.json') ? json_decode((string) file_get_contents($archive.'.manifest.json'), true) : null;

            return [$archive, is_array($side) ? $side : null];
        }

        $disk = Storage::disk((string) config('backup.disk'));
        if (! $disk->exists($archive)) {
            throw new RuntimeException("Archive [{$archive}] is neither a local file nor a path on the backup disk.");
        }
        $local = $work.'/'.basename($archive);
        $in = $disk->readStream($archive);
        $out = fopen($local, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out);
        is_resource($in) && fclose($in);
        $side = $disk->exists($archive.'.manifest.json') ? json_decode((string) $disk->get($archive.'.manifest.json'), true) : null;

        return [$local, is_array($side) ? $side : null];
    }

    /** @return array<string, mixed> the inner manifest */
    private function extract(string $zipPath, string $dir): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The archive is not a valid zip (wrong passphrase would have failed earlier; this one is damaged).');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\')) {
                $zip->close();

                throw new RuntimeException("Unsafe path in the archive: {$name}");
            }
        }
        File::ensureDirectoryExists($dir, 0700);
        $zip->extractTo($dir);
        $zip->close();

        $manifest = json_decode((string) @file_get_contents($dir.'/manifest.json'), true);
        if (! is_array($manifest) || ! is_file($dir.'/database.dump')) {
            throw new RuntimeException('The archive has no manifest or no database dump.');
        }
        foreach ((array) ($manifest['entries'] ?? []) as $entry => $meta) {
            $path = $dir.'/'.$entry;
            if (! is_file($path) || hash_file('sha256', $path) !== ($meta['sha256'] ?? null)) {
                throw new RuntimeException("Checksum mismatch inside the archive: {$entry}");
            }
        }

        return $manifest;
    }

    /** @return array{0: ?string, 1: ?string} files folder and env folder */
    private function restoreFiles(string $extract, bool $overwriteLive, ?string $filesTo): array
    {
        $envDir = null;
        $filesDir = null;
        $out = $filesTo ?: storage_path('app/restored-'.now()->format('Ymd_His'));

        if (is_dir($extract.'/env')) {
            $envDir = $out.'/env';
            File::ensureDirectoryExists($envDir, 0700);
            File::copyDirectory($extract.'/env', $envDir);
        }

        if (is_dir($extract.'/files')) {
            if ($overwriteLive) {
                foreach (File::directories($extract.'/files') as $diskDir) {
                    $disk = Storage::disk(basename($diskDir));
                    foreach (File::allFiles($diskDir, true) as $f) {
                        $stream = fopen($f->getPathname(), 'rb');
                        $disk->writeStream(str_replace('\\', '/', $f->getRelativePathname()), $stream);
                        is_resource($stream) && fclose($stream);
                    }
                }
                $filesDir = 'the live disks ('.implode(', ', array_map('basename', File::directories($extract.'/files'))).')';
            } else {
                $filesDir = $out.'/files';
                File::ensureDirectoryExists($filesDir, 0700);
                File::copyDirectory($extract.'/files', $filesDir);
            }
        }

        return [$filesDir, $envDir];
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    private function countsIn(PgTools $tools, string $database, array $tables): array
    {
        $pdo = $tools->pdo($database);
        $out = [];
        foreach ($tables as $t) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $t) && $pdo->query("SELECT to_regclass('public.{$t}') IS NOT NULL")->fetchColumn()) {
                $out[$t] = (int) $pdo->query("SELECT count(*) FROM \"{$t}\"")->fetchColumn();
            }
        }

        return $out;
    }

    private function serverMajor(): ?int
    {
        try {
            return intdiv((int) DB::scalar('SHOW server_version_num'), 10000);
        } catch (\Throwable) {
            return null;
        }
    }
}
