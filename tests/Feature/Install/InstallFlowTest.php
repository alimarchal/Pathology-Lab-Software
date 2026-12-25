<?php

namespace Tests\Feature\Install;

use App\Support\Install\InstallerState;
use App\Support\Install\InstallKey;
use App\Support\Install\InstallState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

/**
 * The whole web installer on a real scratch PostgreSQL database (created and dropped by the test): terms, database, migrations,
 * seeding, company, branding, finish, lock. One test method walks the flow so the migrations run once.
 */
class InstallFlowTest extends InstallTestCase
{
    private const PASSWORD = 'Str0ng-Passw0rd!';

    private function runGroup(string $group): array
    {
        for ($i = 0; $i < 40; $i++) {
            $r = $this->unlocked()->postJson("/install/api/tasks/{$group}/run");
            $r->assertOk();
            $result = $r->json('result');
            $this->assertFalse($result['failed'], "a {$group} task failed: ".json_encode($result['tasks']));
            if ($result['complete']) {
                return $r->json();
            }
        }
        $this->fail("the {$group} tasks never completed");
    }

    public function test_the_wizard_installs_a_working_system_and_locks_itself(): void
    {
        $this->needsPostgres();
        $db = $this->details($this->scratchName()); // the database does not exist yet: the wizard creates it

        // 1. welcome, key, terms
        $this->get('/install')->assertOk();
        $this->postJson('/install/api/unlock', ['key' => InstallKey::current()])->assertOk();
        $this->unlocked()->postJson('/install/api/welcome')->assertOk();
        $this->unlocked()->postJson('/install/api/terms', ['accept' => false, 'name' => 'Dr Installer'])->assertStatus(422);
        $this->unlocked()->postJson('/install/api/terms', ['accept' => true, 'name' => ''])->assertStatus(422);
        $this->unlocked()->postJson('/install/api/terms', ['accept' => true, 'name' => 'Dr Installer'])->assertOk()->assertJsonPath('terms.accepted', true);
        InstallerState::complete('requirements'); // the requirements themselves are covered by RequirementsCheckerTest (CI machines lack public/build)

        // 2. database: test, create, save. .env is written only after a successful test and never echoes the password
        $this->unlocked()->postJson('/install/api/database', $db)->assertOk()->assertJsonPath('saved', false);
        $before = (string) file_get_contents($this->dir.'/.env');
        $this->assertStringNotContainsString($db['database'], $before);
        $r = $this->unlocked()->postJson('/install/api/database', $db + ['save' => true, 'create' => true])->assertOk();
        $r->assertJsonPath('saved', true);
        $this->assertStringNotContainsString($db['password'] === '' ? 'never-matches' : '"password":"'.$db['password'].'"', $r->getContent());
        $env = (string) file_get_contents($this->dir.'/.env');
        $this->assertStringContainsString('DB_DATABASE='.$db['database'], $env);
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->dir.'/.env')), -4));
        $this->unlocked()->postJson('/install/api/options', ['optimize' => false])->assertOk();

        // 3. install: migrations + required seeders + terms record + storage link + verification
        $out = $this->runGroup('infra');
        $this->assertSame('UTF8', DB::selectOne('select pg_encoding_to_char(encoding) as e from pg_database where datname = current_database()')->e);
        $this->assertGreaterThan(50, (int) DB::selectOne("select count(*) c from information_schema.tables where table_schema = 'public'")->c);
        $this->assertGreaterThan(100, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('companies')->count(), 'no demo company by default');
        $acceptance = DB::table('install_acceptances')->first();
        $this->assertSame('Dr Installer', $acceptance->accepted_by);
        $this->assertSame(config('terms.version'), $acceptance->terms_version);
        $this->assertSame(64, strlen($acceptance->terms_sha256));
        $this->assertTrue(is_link($this->dir.'/public-storage'), 'storage:link equivalent created automatically');
        $this->assertContains($out['result']['complete'], [true]);

        // resume: running the finished group again changes nothing and fails nothing
        $again = $this->unlocked()->postJson('/install/api/tasks/infra/run')->assertOk();
        $this->assertTrue($again->json('result.complete'));
        $this->assertSame(1, DB::table('install_acceptances')->count());

        // 4. company and owner
        $company = ['name' => 'Alpha Diagnostic Laboratory', 'phone' => '+92 21 3456789', 'email' => 'info@alpha.test', 'address' => '12 Clifton Road', 'city' => 'Karachi', 'country' => 'PK',
            'timezone' => 'Asia/Karachi', 'currency' => 'PKR', 'branch_name' => 'Main Branch', 'branch_code' => 'MAIN', 'owner_name' => 'Dr Owner', 'owner_email' => 'owner@alpha.test',
            'owner_phone' => '0300-1234567', 'owner_password' => self::PASSWORD, 'owner_password_confirmation' => self::PASSWORD];
        $this->unlocked()->postJson('/install/api/company', ['owner_password' => 'weak'] + $company)->assertStatus(422)->assertJsonValidationErrors(['owner_password']);
        $this->unlocked()->postJson('/install/api/company', ['owner_password_confirmation' => 'different'] + $company)->assertStatus(422);
        $this->unlocked()->postJson('/install/api/company', $company)->assertOk();
        $this->unlocked()->postJson('/install/api/company', ['name' => 'Alpha Diagnostic Lab (renamed)', 'owner_password' => '', 'owner_password_confirmation' => ''] + $company)->assertOk();
        $this->assertSame(1, DB::table('companies')->count(), 'repeating the step updates the company, it does not create a second one');
        $this->assertSame('Alpha Diagnostic Lab (renamed)', DB::table('companies')->value('name'));
        $this->assertSame(1, DB::table('branches')->count());
        $owner = DB::table('users')->where('email', 'owner@alpha.test')->first();
        $this->assertNotNull($owner);
        $this->assertTrue(password_verify(self::PASSWORD, $owner->password), 'the owner password was kept on the second submit');
        $this->assertStringNotContainsString(self::PASSWORD, (string) file_get_contents($this->dir.'/storage/app/installer-state.json'));

        $this->runGroup('provision');
        $this->assertGreaterThan(100, DB::table('tests')->count(), 'catalog seeded for the company');
        $this->assertGreaterThan(20, DB::table('accounting_chart_of_accounts')->count(), 'chart of accounts seeded');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertGreaterThan(3, DB::table('roles')->count());

        // 5. branding: SVG is refused, a real picture is stored through the configured disk and the branding profile
        $disk = (string) config('filesystems.default');
        Storage::fake($disk);
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $brand = ['header_title' => 'Alpha Lab', 'accent_color' => '#7a1fa2', 'layout_preset' => 'modern', 'footer_text' => 'Thank you'];
        $this->unlocked()->post('/install/api/branding', $brand + ['logo' => $svg], ['Accept' => 'application/json'])->assertStatus(422);
        $this->unlocked()->post('/install/api/branding', ['accent_color' => 'red', 'layout_preset' => 'modern'], ['Accept' => 'application/json'])->assertStatus(422);
        $this->unlocked()->post('/install/api/branding', $brand + ['logo' => UploadedFile::fake()->image('logo.png', 400, 150)], ['Accept' => 'application/json'])->assertOk();
        $profile = DB::table('branding_profiles')->where('layout_preset', 'modern')->first();
        $this->assertNotNull($profile);
        $this->assertSame('#7a1fa2', strtolower($profile->accent_color));
        $this->assertNotEmpty($profile->logo_path);
        $this->assertStringNotContainsString('..', $profile->logo_path);
        Storage::disk($profile->logo_disk)->assertExists($profile->logo_path);

        // 6. integrations skipped (defaults), then finish
        $this->unlocked()->postJson('/install/api/integrations', ['skip' => true])->assertOk();
        $this->assertFileDoesNotExist($this->dir.'/storage/app/installed.json');
        $done = $this->runGroup('finish');
        $this->assertTrue($done['installed']);
        $this->assertArrayHasKey('summary', $done);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($done['summary']));

        // 7. locked for good: lock written with the terms acceptance, key and state removed, /install is gone
        $lock = json_decode((string) file_get_contents($this->dir.'/storage/app/installed.json'), true);
        $this->assertSame(config('terms.version'), $lock['terms']['version']);
        $this->assertSame('Dr Installer', $lock['terms']['by']);
        $this->assertStringNotContainsString(self::PASSWORD, (string) file_get_contents($this->dir.'/storage/app/installed.json'));
        $this->assertFileDoesNotExist($this->dir.'/storage/app/install-key.txt');
        $this->assertFileDoesNotExist($this->dir.'/storage/app/installer-state.json');
        InstallState::flush();
        $this->assertTrue(InstallState::isInstalled());
        $this->get('/install')->assertNotFound();
        $this->postJson('/install/api/company', $company)->assertNotFound();
    }
}
