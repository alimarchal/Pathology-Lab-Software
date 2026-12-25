<?php

namespace Tests\Feature\Install;

use App\Support\Install\InstallState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** `php artisan lab:install --no-interaction` on a scratch database (created and dropped by the test). */
class InstallCommandTest extends InstallTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('public/build is missing (npm run build): the requirements step would fail, as it should.');
        }
    }

    /** @return array<string, mixed> */
    private function cliOptions(array $db): array
    {
        return ['--no-interaction' => true, '--db-host' => $db['host'], '--db-port' => $db['port'], '--db-name' => $db['database'], '--db-user' => $db['username'], '--db-password' => $db['password'],
            '--create-db' => true, '--company' => 'CLI Test Laboratory', '--phone' => '021-1234567', '--email' => 'lab@cli.test', '--address' => '1 Test Road', '--city' => 'Lahore',
            '--owner-name' => 'CLI Owner', '--owner-email' => 'owner@cli.test', '--owner-phone' => '0300-0000000', '--owner-password' => 'Str0ng-Passw0rd!', '--no-optimize' => true];
    }

    public function test_the_terms_must_be_accepted_explicitly_in_a_scripted_install(): void
    {
        $this->needsPostgres(); // the installer sets up PostgreSQL
        $db = $this->details($this->scratchName());
        $this->artisan('lab:install', $this->cliOptions($db))->assertFailed();
        $this->assertFalse(InstallState::isInstalled());
        $this->assertFileDoesNotExist($this->dir.'/storage/app/installed.json');
    }

    public function test_check_mode_reports_and_changes_nothing(): void
    {
        $this->artisan('lab:install', ['--check' => true, '--no-interaction' => true])->run();
        $this->assertFileDoesNotExist($this->dir.'/storage/app/installed.json');
    }

    public function test_web_mode_prints_the_address_and_creates_the_key(): void
    {
        $this->artisan('lab:install', ['--web' => true, '--no-interaction' => true])->assertSuccessful()->expectsOutputToContain('/install');
        $this->assertFileExists($this->dir.'/storage/app/install-key.txt');
    }

    public function test_a_full_non_interactive_install_and_a_second_run_is_refused(): void
    {
        $this->needsPostgres(); // the installer sets up PostgreSQL
        $db = $this->details($this->scratchName());
        Storage::fake((string) config('filesystems.default'));

        $this->artisan('lab:install', $this->cliOptions($db) + ['--accept-terms' => true, '--accepted-by' => 'Script Runner'])->assertSuccessful();

        $this->assertTrue(InstallState::isInstalled());
        $lock = json_decode((string) file_get_contents($this->dir.'/storage/app/installed.json'), true);
        $this->assertSame('Script Runner', $lock['terms']['by']);
        $this->assertSame('CLI Test Laboratory', DB::table('companies')->value('name'));
        $this->assertNotNull(DB::table('users')->where('email', 'owner@cli.test')->first());
        $this->assertSame(1, DB::table('install_acceptances')->where('channel', 'cli')->count());
        $this->assertGreaterThan(100, DB::table('tests')->count());
        $this->assertTrue(is_link($this->dir.'/public-storage'));
        $this->assertFileDoesNotExist($this->dir.'/storage/app/install-key.txt');
        $this->assertStringNotContainsString('Str0ng-Passw0rd!', (string) file_get_contents($this->dir.'/storage/app/installed.json'));
        $this->assertStringNotContainsString('Str0ng-Passw0rd!', (string) file_get_contents($this->dir.'/.env'));

        $this->artisan('lab:install', $this->cliOptions($db) + ['--accept-terms' => true])->assertFailed(); // locked: nothing to do
    }
}
