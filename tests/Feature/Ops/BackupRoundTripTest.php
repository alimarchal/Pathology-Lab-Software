<?php

namespace Tests\Feature\Ops;

use App\Models\Ops\Backup;
use App\Models\Party\Patient;
use App\Services\Ops\BackupService;
use App\Services\Ops\BackupVerifier;
use App\Services\Ops\PgTools;
use App\Services\Ops\RestoreService;
use App\Support\Database\Engine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesScratchDatabase;
use Tests\TestCase;

/**
 * The real thing on a real PostgreSQL: pg_dump (from an exported snapshot) -> encrypted archive -> pg_restore into a NEW database -> row counts
 * compared. Runs in its own scratch databases (committed data, no wrapping transaction) and drops them. Skipped when the client tools are missing.
 */
class BackupRoundTripTest extends TestCase
{
    use UsesScratchDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $tools = PgTools::forDefault();
        try {
            $tools->assertAvailable('dump');
            $tools->assertAvailable('restore');
        } catch (\RuntimeException $e) {
            $this->markTestSkipped($e->getMessage());
        }
        config(['backup.pbkdf2_iterations' => 1000, 'backup.passphrase' => 'roundtrip-passphrase', 'backup.disk' => 'backups']);
        Storage::fake('backups');
        Storage::fake('phi');
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        $this->dropScratchDatabases();
        parent::tearDown();
    }

    public function test_backup_restore_into_a_new_database_and_verify_round_trip(): void
    {
        $source = $this->useScratchDatabase('src');
        $lab = $this->createLab('Round Trip Lab');
        $patient = $this->inLab($lab, fn () => Patient::query()->create(['name' => 'Roundtrip Patient', 'sex' => 'male', 'dob' => '1990-01-01', 'phone' => '0300-1112223', 'cnic' => '35202-1234567-1', 'mrn' => 'RT-1', 'registered_branch_id' => $lab['branch']->id]));
        Storage::disk('phi')->put('x/y.bin', 'phi-bytes');

        $backup = app(BackupService::class)->run('cli', null, true, 'roundtrip-passphrase');
        $this->assertSame('succeeded', $backup->status, (string) $backup->error);
        $this->assertGreaterThanOrEqual(1, $backup->row_counts['patients']);
        $this->assertSame($source, $backup->db_name);

        // restore into a NEW database; the live one is untouched
        $target = $this->scratchName('restored');
        $this->trackDatabase($target);
        $filesTo = $this->tmpDir();
        $r = app(RestoreService::class)->restore($backup->path, $target, false, 'roundtrip-passphrase', $filesTo);

        $this->assertSame($target, $r['database']);
        $this->assertSame([], $r['mismatches']);
        $a = $r['actual_counts'];
        $e = $backup->row_counts;
        ksort($a);
        ksort($e);
        $this->assertSame($e, $a);
        $this->assertTrue($r['key_matches']);
        $this->assertFileExists($filesTo.'/files/phi/x/y.bin');
        $this->assertFileExists($filesTo.'/env/APP_KEY.txt');

        // the restored row is byte-identical, including the encrypted PII and its blind index
        $live = (array) DB::table('patients')->where('id', $patient->id)->first();
        $restoredPdo = PgTools::forDefault()->pdo($target);
        $stmt = $restoredPdo->prepare('SELECT * FROM patients WHERE id = ?');
        $stmt->execute([$patient->id]);
        $copy = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($live['phone'], $copy['phone']);
        $this->assertSame($live['phone_bidx'], $copy['phone_bidx']);

        if (Engine::isMariaDb()) {
            $this->assertSame(0, (int) $restoredPdo->query('SELECT count(*) FROM information_schema.triggers WHERE trigger_schema = database() AND definer <> current_user()')->fetchColumn());
            $this->assertGreaterThan(40, (int) $restoredPdo->query('SELECT count(*) FROM information_schema.triggers WHERE trigger_schema = database()')->fetchColumn());
        }

        // it will not overwrite an existing database
        try {
            app(RestoreService::class)->restore($backup->path, $target, false, 'roundtrip-passphrase', $this->tmpDir());
            $this->fail('Restoring over an existing database must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        // lab:backup:verify: scratch restore + health, scratch dropped afterwards
        $v = app(BackupVerifier::class)->verify($backup);
        $this->assertTrue($v['ok'], implode('; ', $v['mismatches']));
        $this->assertNotEmpty($v['health']);
        $this->assertNotNull($backup->refresh()->verified_at);
        $this->assertFalse(PgTools::forDefault()->databaseExists($v['database']), 'the verify scratch database is dropped');
    }

    public function test_a_tampered_archive_and_a_wrong_passphrase_restore_nothing(): void
    {
        $this->useScratchDatabase('src');
        $this->createLab('Tamper Lab');
        $backup = app(BackupService::class)->run('cli', null, true, 'roundtrip-passphrase');
        $this->assertSame('succeeded', $backup->status, (string) $backup->error);

        $target = $this->scratchName('bad');
        $this->trackDatabase($target);
        try {
            app(RestoreService::class)->restore($backup->path, $target, false, 'not-the-passphrase', $this->tmpDir());
            $this->fail('wrong passphrase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('wrong passphrase', $e->getMessage());
        }

        $disk = Storage::disk('backups');
        $bytes = $disk->get($backup->path);
        $bytes[200] = $bytes[200] ^ "\x01";
        $disk->put($backup->path, $bytes); // the sidecar still carries the original checksum
        try {
            app(RestoreService::class)->restore($backup->path, $target, false, 'roundtrip-passphrase', $this->tmpDir());
            $this->fail('tampered archive');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Checksum mismatch', $e->getMessage());
        }

        $this->assertFalse(PgTools::forDefault()->databaseExists($target), 'no database was created');
    }

    public function test_the_restore_command_refuses_to_overwrite_the_live_database_without_the_typed_name(): void
    {
        $this->useScratchDatabase('src');
        $this->createLab('Overwrite Lab');
        $backup = app(BackupService::class)->run('cli', null, true, 'roundtrip-passphrase');
        $before = (int) DB::table('companies')->count();

        $this->artisan('lab:restore', ['archive' => $backup->path, '--force-overwrite' => true, '--confirm' => 'wrong_name', '--no-interaction' => true])
            ->expectsOutputToContain('Confirmation did not match')->assertFailed();
        $this->artisan('lab:restore', ['archive' => $backup->path, '--force-overwrite' => true, '--to-new-database' => 'x', '--no-interaction' => true])->assertFailed();
        $this->assertSame($before, (int) DB::table('companies')->count());
    }

    public function test_the_restore_command_defaults_to_a_new_database_and_prints_the_manual_steps(): void
    {
        $this->useScratchDatabase('src');
        $this->createLab('Command Lab');
        $backup = app(BackupService::class)->run('cli', null, true, 'roundtrip-passphrase');
        $target = $this->scratchName('cmd');
        $this->trackDatabase($target);

        $this->artisan('lab:restore', ['archive' => $backup->path, '--to-new-database' => $target, '--files-to' => $this->tmpDir(), '--no-interaction' => true])
            ->expectsOutputToContain('Remaining manual steps')->expectsOutputToContain("DB_DATABASE={$target}")->assertSuccessful();
    }

    private function tmpDir(): string
    {
        $d = sys_get_temp_dir().'/rt-'.bin2hex(random_bytes(4));
        register_shutdown_function(function () use ($d) {
            if (is_dir($d)) {
                exec('rm -rf '.escapeshellarg($d));
            }
        });

        return $d;
    }
}
