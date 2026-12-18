<?php

namespace App\Services\Ops;

use App\Models\Ops\Backup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * lab:backup:verify: restores an archive into a scratch database, compares the row counts with the manifest, runs lab:db:health against the
 * scratch database, then drops it. A backup counts as VERIFIED (what lab:upgrade asks for) when the restore worked and every counted table matches.
 * Health findings are recorded and reported but do not fail the verification: a freshly restored database legitimately has cold statistics.
 */
class BackupVerifier
{
    public function __construct(private readonly RestoreService $restore) {}

    /** @return array{ok: bool, database: string, mismatches: list<string>, health_exit: ?int, health: list<array<string, mixed>>, seconds: float} */
    public function verify(?Backup $backup = null, ?string $archive = null, ?string $passphrase = null): array
    {
        $started = microtime(true);
        $backup ??= $archive === null ? Backup::query()->usable()->orderByDesc('finished_at')->first() : Backup::query()->where('path', $archive)->first();
        if ($archive === null) {
            $archive = $backup?->path ?? throw new \RuntimeException('There is no successful backup to verify.');
        }

        $tools = PgTools::forDefault(intdiv((int) DB::scalar('SHOW server_version_num'), 10000));
        $scratch = $tools->database().'_verify_'.Str::lower(Str::random(8));
        $filesTo = storage_path('app/verify-work-'.Str::lower(Str::random(6)));
        $health = ['exit' => null, 'rows' => []];

        try {
            $r = $this->restore->restore($archive, $scratch, false, $passphrase, $filesTo);
            $health = $this->health($scratch);
            $ok = $r['mismatches'] === [];
            $result = ['ok' => $ok, 'database' => $scratch, 'mismatches' => $r['mismatches'], 'health_exit' => $health['exit'], 'health' => $health['rows'], 'seconds' => round(microtime(true) - $started, 1)];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'database' => $scratch, 'mismatches' => [PgTools::clean($e->getMessage())], 'health_exit' => null, 'health' => [], 'seconds' => round(microtime(true) - $started, 1)];
        } finally {
            try {
                $tools->dropDatabase($scratch);
            } catch (\Throwable) {
                // the scratch database may not exist when the restore failed early
            }
            File::deleteDirectory($filesTo);
        }

        if ($backup !== null) {
            $backup->forceFill(['verify_result' => $result, 'verified_at' => $result['ok'] ? now() : null])->save();
        }

        return $result;
    }

    /** @return array{exit: ?int, rows: list<array<string, mixed>>} lab:db:health run against the scratch database */
    private function health(string $database): array
    {
        $name = config('database.default');
        $original = config("database.connections.{$name}.database");
        config(["database.connections.{$name}.database" => $database]);
        DB::purge($name);

        try {
            $exit = Artisan::call('lab:db:health', ['--json' => true]);
            $rows = json_decode(trim(Artisan::output()), true);

            return ['exit' => $exit, 'rows' => is_array($rows) ? $rows : []];
        } catch (\Throwable) {
            return ['exit' => null, 'rows' => []];
        } finally {
            config(["database.connections.{$name}.database" => $original]);
            DB::purge($name);
        }
    }
}
