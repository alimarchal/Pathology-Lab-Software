<?php

namespace Tests\Feature\Ops;

use App\Models\Ops\Backup;
use App\Services\Ops\UpgradeService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** lab:upgrade: refuses without a verified backup, --check changes nothing, the happy path records the version and leaves the app up. */
class UpgradeTest extends OpsTestCase
{
    private string $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lock = $this->tmp.'/installed.json';
        file_put_contents($this->lock, json_encode(['version' => '0.9.0', 'installed_at' => '2026-01-01T00:00:00+00:00']));
        config(['install.paths.lock' => $this->lock, 'lab.version' => '1.2.3']);
    }

    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            Artisan::call('up');
        }
        parent::tearDown();
    }

    private function verifiedBackup(int $hoursAgo = 1): Backup
    {
        return Backup::query()->create(['status' => 'succeeded', 'disk' => 'backups', 'path' => 'pathlab/x.zip.enc', 'started_at' => now()->subHours($hoursAgo + 1), 'finished_at' => now()->subHours($hoursAgo), 'verified_at' => now()->subHours($hoursAgo)]);
    }

    public function test_it_refuses_without_a_recently_verified_backup_and_changes_nothing(): void
    {
        $this->artisan('lab:upgrade')->expectsOutputToContain('Upgrade refused')->expectsOutputToContain('verified backup')->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame(0, DB::table('system_state')->where('key', 'version')->count());
        $this->assertSame('0.9.0', json_decode((string) file_get_contents($this->lock), true)['version']);

        // a backup that exists but was never restore-tested, or was tested too long ago, does not count
        Backup::query()->create(['status' => 'succeeded', 'disk' => 'backups', 'path' => 'p', 'started_at' => now(), 'finished_at' => now()]);
        $this->verifiedBackup(hoursAgo: 100);
        $this->artisan('lab:upgrade')->assertFailed();
    }

    public function test_check_is_a_dry_run(): void
    {
        $this->artisan('lab:upgrade', ['--check' => true])->expectsOutputToContain('Nothing was changed')->assertFailed();
        $this->assertFalse(app()->isDownForMaintenance());

        $this->verifiedBackup();
        $this->artisan('lab:upgrade', ['--check' => true])->expectsOutputToContain('Ready to upgrade')->assertSuccessful();
        $this->assertSame(0, DB::table('system_state')->count());
    }

    public function test_the_upgrade_migrates_runs_the_data_steps_records_the_version_and_brings_the_app_back_up(): void
    {
        $this->verifiedBackup();
        $this->createLab('Upgrade Lab');
        // simulate a deployment that brought one more (idempotent) migration
        DB::table('migrations')->where('migration', '2027_01_22_000002_ops_permissions')->delete();
        $this->assertSame(['2027_01_22_000002_ops_permissions'], app(UpgradeService::class)->pendingMigrations());

        $this->artisan('lab:upgrade')->expectsOutputToContain('Upgraded 0.9.0 -> 1.2.3')->assertSuccessful();

        $this->assertSame([], app(UpgradeService::class)->pendingMigrations());
        $this->assertFalse(app()->isDownForMaintenance(), 'the app is up again');
        $state = json_decode((string) DB::table('system_state')->where('key', 'version')->value('value'), true);
        $this->assertSame('1.2.3', $state['version']);
        $this->assertSame('0.9.0', $state['previous']);
        $lock = json_decode((string) file_get_contents($this->lock), true);
        $this->assertSame('1.2.3', $lock['version']);
        $this->assertSame('2026-01-01T00:00:00+00:00', $lock['installed_at'], 'the install date is kept');
        $this->assertArrayHasKey('upgraded_at', $lock);
    }

    public function test_skip_backup_check_is_loud_and_works(): void
    {
        $this->artisan('lab:upgrade', ['--skip-backup-check' => true])->expectsOutputToContain('SKIPPED')->assertSuccessful();
        $this->assertSame('1.2.3', app(UpgradeService::class)->installedVersion());
    }

    public function test_a_failed_step_leaves_the_app_in_maintenance_mode_and_does_not_record_the_version(): void
    {
        // a deployment whose migration cannot run: pretend an already-applied, non-idempotent migration is pending
        DB::table('migrations')->where('migration', '2027_01_22_000001_create_ops_tables')->delete();

        $this->artisan('lab:upgrade', ['--skip-backup-check' => true])->expectsOutputToContain('MAINTENANCE MODE')->assertFailed();

        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertSame('0.9.0', json_decode((string) file_get_contents($this->lock), true)['version']);
        DB::table('migrations')->insert(['migration' => '2027_01_22_000001_create_ops_tables', 'batch' => 1]); // leave the shared schema bookkeeping as found
    }

    public function test_the_version_comes_from_the_version_file(): void
    {
        $this->assertSame(trim((string) file_get_contents(base_path('VERSION'))), (string) (require base_path('config/lab.php'))['version']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/', trim((string) file_get_contents(base_path('VERSION'))));
    }
}
