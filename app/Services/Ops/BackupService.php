<?php

namespace App\Services\Ops;

use App\Models\Ops\Backup;
use App\Models\User;
use App\Notifications\BackupFailed;
use App\Services\Lab\LabNotifier;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * lab:backup: one consistent pg_dump (custom format, taken from an exported snapshot so the row counts in the manifest match the dump),
 * the PHI/private files, the .env and APP_KEY, packed into one zip, encrypted with a passphrase (AES-256-GCM), written to the backup disk
 * with a checksum manifest next to it, then pruned by the retention rules. Every run is recorded in `backups`; a failure notifies the Owners.
 */
class BackupService
{
    public function __construct(private readonly BackupCrypto $crypto, private readonly BackupRetention $retention) {}

    /** Runs a backup and returns its row. Never throws for a failed backup: the row says what happened (status, error). */
    public function run(string $source = 'cli', ?User $by = null, bool $encrypt = true, ?string $passphrase = null, bool $withFiles = true): Backup
    {
        $diskName = (string) config('backup.disk');
        $backup = Backup::query()->create([
            'status' => 'running', 'trigger_source' => $source, 'disk' => $diskName, 'encrypted' => $encrypt, 'app_version' => (string) config('lab.version'),
            'db_name' => (string) config('database.connections.'.config('database.default').'.database'), 'created_by' => $by?->getKey(), 'started_at' => now(),
        ]);

        $work = storage_path('app/backup-work/'.$backup->id);

        try {
            $passphrase ??= (string) config('backup.passphrase');
            if ($encrypt && $passphrase === '') {
                throw new RuntimeException('BACKUP_PASSPHRASE is not set. Refusing to write an unencrypted archive: it would contain the .env, the APP_KEY and every patient record. Set BACKUP_PASSPHRASE, or pass --no-encrypt if you really mean it.');
            }
            File::ensureDirectoryExists($work, 0700);

            $tools = PgTools::forDefault($this->serverMajor());
            $pg = $this->dumpDatabase($tools, $work);
            $archive = $this->packArchive($work, $pg, $withFiles, $backup);

            $final = $archive;
            if ($encrypt) {
                $final = $work.'/final.enc';
                $this->crypto->encryptFile($archive, $final, $passphrase);
            }

            $stamp = now('UTC')->format('Ymd-His');
            $name = trim((string) config('backup.prefix'), '/').'/pathlab-'.$stamp.'-'.Str::lower(Str::random(6)).'.zip'.($encrypt ? '.enc' : '');
            $sha = hash_file('sha256', $final);
            $size = filesize($final);
            $manifest = [
                'format' => 'pathlab-backup/1', 'created_at' => now('UTC')->toIso8601String(), 'app_version' => (string) config('lab.version'), 'pg_server_version' => $pg['server_version'],
                'database' => $backup->db_name, 'archive' => basename($name), 'encrypted' => $encrypt, 'sha256' => $sha, 'size_bytes' => $size,
                'app_key_fingerprint' => self::keyFingerprint(), 'row_counts' => $pg['counts'], 'includes_files' => $withFiles,
            ];

            $disk = Storage::disk($diskName);
            $stream = fopen($final, 'rb');
            $disk->writeStream($name, $stream);
            is_resource($stream) && fclose($stream);
            $disk->put($name.'.manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $backup->forceFill([
                'status' => 'succeeded', 'finished_at' => now(), 'path' => $name, 'manifest_path' => $name.'.manifest.json', 'size_bytes' => $size, 'sha256' => $sha,
                'pg_server_version' => $pg['server_version'], 'row_counts' => $pg['counts'],
            ])->save();

            try {
                $this->retention->prune();
            } catch (\Throwable $e) {
                Log::warning('Backup retention failed: '.$e->getMessage());
            }
        } catch (\Throwable $e) {
            $backup->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => mb_substr(PgTools::clean($e->getMessage()), 0, 2000)])->save();
            Log::error('lab:backup failed: '.$e->getMessage());
            $this->notifyOwners($backup);
        } finally {
            File::deleteDirectory($work);
        }

        return $backup->refresh();
    }

    public static function keyFingerprint(): string
    {
        return substr(hash('sha256', (string) config('app.key')), 0, 16);
    }

    private function serverMajor(): ?int
    {
        try {
            return intdiv((int) DB::scalar('SHOW server_version_num'), 10000);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{file: string, counts: array<string, int>, server_version: string} */
    private function dumpDatabase(PgTools $tools, string $work): array
    {
        if (! $tools->available('pg_dump')) {
            throw new RuntimeException('pg_dump was not found. Install the PostgreSQL client tools (same major version as the server) or set LAB_PG_DUMP / LAB_PG_BIN_DIR.');
        }

        $file = $work.'/database.dump';
        $db = $tools->database();
        $nested = DB::transactionLevel() > 0; // only true inside the automated test suite; a snapshot cannot be exported from a savepoint

        if ($nested) {
            $tools->runOrFail('pg_dump', ['--format=custom', '--no-owner', '--no-privileges', '--file='.$file, '--dbname='.$db]);

            return ['file' => $file, 'counts' => $this->counts(DB::connection()->getPdo()), 'server_version' => (string) DB::scalar('SHOW server_version')];
        }

        // One REPEATABLE READ transaction exports a snapshot; pg_dump reads that very snapshot, and the counts are taken inside it too.
        $pdo = $tools->pdo($db);
        $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        try {
            $snapshot = (string) $pdo->query('SELECT pg_export_snapshot()')->fetchColumn();
            $counts = $this->counts($pdo);
            $version = (string) $pdo->query('SHOW server_version')->fetchColumn();
            $tools->runOrFail('pg_dump', ['--format=custom', '--no-owner', '--no-privileges', '--snapshot='.$snapshot, '--file='.$file, '--dbname='.$db]);
        } finally {
            $pdo->exec('ROLLBACK');
        }

        return ['file' => $file, 'counts' => $counts, 'server_version' => $version];
    }

    /** @return array<string, int> */
    private function counts(\PDO $pdo): array
    {
        $counts = [];
        foreach ((array) config('backup.count_tables') as $table) {
            if (! preg_match('/^[a-z_][a-z0-9_]*$/', $table)) {
                continue;
            }
            $exists = $pdo->query("SELECT to_regclass('public.{$table}') IS NOT NULL")->fetchColumn();
            if ($exists) {
                $counts[$table] = (int) $pdo->query("SELECT count(*) FROM \"{$table}\"")->fetchColumn();
            }
        }

        return $counts;
    }

    /** @param  array{file: string, counts: array<string, int>, server_version: string}  $pg */
    private function packArchive(string $work, array $pg, bool $withFiles, Backup $backup): string
    {
        $zipPath = $work.'/archive.zip';
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the archive in '.$work);
        }

        $entries = [];
        $add = function (string $entry, string $path, bool $store = false) use ($zip, &$entries): void {
            $zip->addFile($path, $entry);
            $zip->setCompressionName($entry, $store ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
            $entries[$entry] = ['sha256' => hash_file('sha256', $path), 'size' => filesize($path)];
        };

        $add('database.dump', $pg['file'], store: true); // already compressed by pg_dump

        // the .env (when the app is configured by a file) and the APP_KEY: without them the restored patient data cannot be decrypted
        $envFile = base_path('.env');
        if (is_file($envFile)) {
            $add('env/.env', $envFile);
        }
        $keyFile = $work.'/APP_KEY.txt';
        file_put_contents($keyFile, (string) config('app.key')."\n");
        $add('env/APP_KEY.txt', $keyFile);

        $fileCount = 0;
        if ($withFiles) {
            foreach ((array) config('backup.file_disks') as $diskName) {
                $disk = Storage::disk($diskName);
                $local = config("filesystems.disks.{$diskName}.driver") === 'local';
                foreach ($disk->allFiles() as $rel) {
                    if ($local) {
                        $path = $disk->path($rel);
                    } else {
                        File::ensureDirectoryExists($work.'/pulled', 0700);
                        $path = $work.'/pulled/'.Str::uuid7();
                        $in = $disk->readStream($rel);
                        $out = fopen($path, 'wb');
                        stream_copy_to_stream($in, $out);
                        fclose($out);
                        is_resource($in) && fclose($in);
                    }
                    $add('files/'.$diskName.'/'.$rel, $path);
                    $fileCount++;
                }
            }
        }

        $manifest = [
            'format' => 'pathlab-backup/1', 'created_at' => now('UTC')->toIso8601String(), 'backup_id' => $backup->id, 'app_version' => (string) config('lab.version'),
            'pg_server_version' => $pg['server_version'], 'database' => $backup->db_name, 'app_key_fingerprint' => self::keyFingerprint(),
            'row_counts' => $pg['counts'], 'file_count' => $fileCount, 'entries' => $entries,
        ];
        $manifestFile = $work.'/manifest.json';
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->addFile($manifestFile, 'manifest.json');

        if (! $zip->close()) {
            throw new RuntimeException('Writing the archive failed (disk full?).');
        }

        return $zipPath;
    }

    /** The Owner of every company is told: a backup covers all of them. */
    private function notifyOwners(Backup $backup): void
    {
        try {
            $tenant = app(CurrentTenant::class);
            $owners = $tenant->withoutTenancy(fn () => User::query()->where('is_active', true)->where('account_type', 'staff')->whereIn('id', DB::table('model_has_roles as mr')
                ->join('roles as r', 'r.id', '=', 'mr.role_id')->where('r.name', 'Owner')->where('mr.model_type', (new User)->getMorphClass())->select('mr.model_id'))->get());
            $short = Str::before((string) $backup->error, "\n");
            app(LabNotifier::class)->toUsers($owners, new BackupFailed($backup->id, $short, $backup->trigger_source));
        } catch (\Throwable $e) {
            Log::error('Could not notify the Owner about the failed backup: '.$e->getMessage());
        }
    }
}
