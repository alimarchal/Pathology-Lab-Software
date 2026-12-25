<?php

namespace Tests\Feature\Ops;

use App\Models\Ops\Backup;
use App\Notifications\BackupFailed;
use App\Services\Ops\BackupCrypto;
use App\Services\Ops\BackupRetention;
use App\Services\Ops\BackupService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/** lab:backup with a stand-in pg_dump (the real round trip is in BackupRoundTripTest). */
class BackupServiceTest extends OpsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->needsPostgres();
        Storage::fake('backups');
        Storage::fake('phi');
        Storage::fake('private');
        config(['backup.disk' => 'backups', 'backup.passphrase' => 'test-passphrase', 'backup.pg_dump' => $this->fakePgDump()]);
    }

    public function test_it_writes_an_encrypted_archive_with_database_files_env_and_key_plus_a_manifest(): void
    {
        Storage::disk('phi')->put('c1/b1/report_pdf/a.pdf', 'PDF-BYTES');
        $this->artisan('lab:backup')->assertSuccessful();

        $b = Backup::query()->latest('started_at')->firstOrFail();
        $this->assertSame('succeeded', $b->status);
        $this->assertTrue($b->encrypted);
        $this->assertStringEndsWith('.zip.enc', $b->path);
        Storage::disk('backups')->assertExists($b->path);
        Storage::disk('backups')->assertExists($b->manifest_path);

        $side = json_decode(Storage::disk('backups')->get($b->manifest_path), true);
        $this->assertSame(hash('sha256', Storage::disk('backups')->get($b->path)), $side['sha256']);
        $this->assertSame($b->sha256, $side['sha256']);
        $this->assertSame(BackupService::keyFingerprint(), $side['app_key_fingerprint']);
        $this->assertStringNotContainsString('test-passphrase', json_encode($side));
        $this->assertStringNotContainsString((string) config('app.key'), json_encode($side));

        $local = $this->tmp.'/a.enc';
        file_put_contents($local, Storage::disk('backups')->get($b->path));
        $this->assertTrue(BackupCrypto::isEncrypted($local));
        (new BackupCrypto)->decryptFile($local, $this->tmp.'/a.zip', 'test-passphrase');
        $zip = new ZipArchive;
        $zip->open($this->tmp.'/a.zip');
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $this->assertContains('database.dump', $names);
        $this->assertContains('manifest.json', $names);
        $this->assertContains('env/APP_KEY.txt', $names);
        $this->assertContains('files/phi/c1/b1/report_pdf/a.pdf', $names);
        $this->assertSame('FAKE-PG-DUMP', $zip->getFromName('database.dump'));
        $this->assertSame((string) config('app.key')."\n", $zip->getFromName('env/APP_KEY.txt'));
    }

    public function test_the_database_password_is_in_the_child_environment_never_in_its_arguments(): void
    {
        config(['database.connections.pgsql.password' => 'S3cretPw-42']);
        $this->artisan('lab:backup')->assertSuccessful();

        $this->assertStringNotContainsString('S3cretPw-42', (string) file_get_contents($this->tmp.'/argv.txt'));
        $this->assertStringContainsString('PGPASSWORD=S3cretPw-42', (string) file_get_contents($this->tmp.'/env.txt'));
        $this->assertStringNotContainsString('S3cretPw-42', (string) Backup::query()->latest('started_at')->value('error'));
    }

    public function test_without_a_passphrase_it_refuses_records_the_failure_and_tells_the_owner(): void
    {
        config(['backup.passphrase' => null]);
        $lab = $this->createLab('Backup Lab');
        $this->artisan('lab:backup')->assertFailed();

        $b = Backup::query()->latest('started_at')->firstOrFail();
        $this->assertSame('failed', $b->status);
        $this->assertStringContainsString('BACKUP_PASSPHRASE', $b->error);
        $this->assertSame([], Storage::disk('backups')->allFiles(), 'nothing is written without encryption');
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $lab['owner']->id)->where('type', BackupFailed::class)->count());
    }

    public function test_no_encrypt_works_only_when_asked_for_and_warns_loudly(): void
    {
        config(['backup.passphrase' => null]);
        $this->artisan('lab:backup', ['--no-encrypt' => true])->expectsOutputToContain('WARNING: --no-encrypt')->assertSuccessful();

        $b = Backup::query()->latest('started_at')->firstOrFail();
        $this->assertFalse($b->encrypted);
        $this->assertStringEndsWith('.zip', $b->path);
        $this->assertSame('PK', substr(Storage::disk('backups')->get($b->path), 0, 2));
    }

    public function test_a_failing_pg_dump_is_recorded_and_cleaned_up(): void
    {
        config(['backup.pg_dump' => $this->fakePgDump('fail')]);
        $lab = $this->createLab('Backup Lab 2');
        $this->artisan('lab:backup')->assertFailed();

        $b = Backup::query()->latest('started_at')->firstOrFail();
        $this->assertSame('failed', $b->status);
        $this->assertStringContainsString('connection to server failed', $b->error);
        $this->assertNull($b->path);
        $this->assertDirectoryDoesNotExist(storage_path('app/backup-work/'.$b->id));
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $lab['owner']->id)->where('type', BackupFailed::class)->count());
    }

    public function test_a_missing_pg_dump_binary_is_a_clear_failure(): void
    {
        config(['backup.pg_dump' => '/nonexistent/pg_dump']);
        $this->artisan('lab:backup')->assertFailed();
        $this->assertStringContainsString('pg_dump was not found', (string) Backup::query()->latest('started_at')->value('error'));
    }

    public function test_retention_keeps_the_newest_per_day_week_and_month_and_never_the_only_good_one_away(): void
    {
        config(['backup.keep' => ['daily' => 2, 'weekly' => 1, 'monthly' => 1]]);
        $disk = Storage::disk('backups');
        $mk = function (string $when) use ($disk) {
            $path = 'pathlab/'.str_replace([' ', ':'], '-', $when).'.zip.enc';
            $disk->put($path, 'x');
            $disk->put($path.'.manifest.json', '{}');

            return Backup::query()->create(['status' => 'succeeded', 'disk' => 'backups', 'path' => $path, 'manifest_path' => $path.'.manifest.json', 'started_at' => $when, 'finished_at' => $when])->id;
        };
        $today = $mk('2026-12-18 01:00:00');
        $todayEarlier = $mk('2026-12-18 00:10:00');
        $yesterday = $mk('2026-12-17 01:00:00');
        $old = $mk('2026-10-02 01:00:00');
        $failed = Backup::query()->create(['status' => 'failed', 'disk' => 'backups', 'started_at' => '2026-12-18 03:00:00'])->id;

        $this->assertEqualsCanonicalizing([$todayEarlier, $old], (new BackupRetention)->prune(dryRun: true));
        (new BackupRetention)->prune();

        $this->assertSame('pruned', Backup::find($todayEarlier)->status);
        $this->assertSame('pruned', Backup::find($old)->status);
        $this->assertSame('succeeded', Backup::find($today)->status);
        $this->assertSame('succeeded', Backup::find($yesterday)->status);
        $this->assertSame('failed', Backup::find($failed)->status);
        $this->assertCount(4, $disk->allFiles());
    }

    public function test_the_scheduler_registers_the_backup_only_when_enabled(): void
    {
        $commands = fn () => collect(app(Schedule::class)->events())->pluck('command')->implode("\n");
        $this->assertStringNotContainsString('lab:backup', $commands(), 'off by default');

        config(['backup.enabled' => true]);
        $this->app['config']->set('backup.time', '02:10');
        (require base_path('routes/console.php'));
        $this->assertStringContainsString('lab:backup', $commands());
    }
}
