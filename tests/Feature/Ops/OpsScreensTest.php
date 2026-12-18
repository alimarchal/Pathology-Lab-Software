<?php

namespace Tests\Feature\Ops;

use App\Jobs\RunBackup;
use App\Models\Ops\Backup;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Ops\Import\CsvTable;
use App\Services\Ops\Import\ImportService;
use App\Support\Access\SettingsHub;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** Settings > Backups and Settings > Import: who may open them, what they show, and the audit trail. */
class OpsScreensTest extends OpsTestCase
{
    protected bool $provisionAccounting = true;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        Storage::fake('private');
        Storage::fake('phi');
        config(['backup.disk' => 'backups']);
    }

    private function backupRow(string $status = 'succeeded'): Backup
    {
        Storage::disk('backups')->put('pathlab/a.zip.enc', 'ENCRYPTED');

        return Backup::query()->create(['status' => $status, 'disk' => 'backups', 'path' => $status === 'succeeded' ? 'pathlab/a.zip.enc' : null, 'size_bytes' => 9, 'sha256' => str_repeat('a', 64),
            'started_at' => now()->subHour(), 'finished_at' => now()->subHour(), 'error' => $status === 'failed' ? 'pg_dump failed' : null]);
    }

    public function test_the_owner_of_a_single_company_install_sees_the_screen_and_nobody_else_does(): void
    {
        $lab = $this->createLab('Solo Lab');
        $this->backupRow();
        $this->backupRow('failed');

        $res = $this->signIn($lab['owner'])->getJson('/settings/backups')->assertOk();
        $res->assertJsonCount(2, 'backups')->assertJsonPath('config.passphrase_set', false)->assertJsonPath('config.version', config('lab.version'));
        $this->assertStringNotContainsString('ENCRYPTED', $res->getContent());
        $this->assertArrayNotHasKey('path', $res->json('backups.0'), 'storage paths are not exposed');

        foreach (['Branch Manager', 'Receptionist', 'Accountant', 'Pathologist'] as $role) {
            $this->signIn($this->staff($lab, $role))->getJson('/settings/backups')->assertForbidden();
        }
        $this->signIn($this->staff($lab, 'Branch Manager'))->postJson('/settings/backups/run')->assertForbidden();

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->getJson('/settings/backups')->assertUnauthorized();
    }

    public function test_a_lab_owner_on_a_shared_host_cannot_see_other_labs_backups_but_the_platform_operator_can(): void
    {
        $a = $this->createLab('Shared A');
        $this->createLab('Shared B');
        $this->backupRow();

        $this->signIn($a['owner'])->getJson('/settings/backups')->assertForbidden();
        $this->signIn($a['owner'])->postJson('/settings/backups/run')->assertForbidden();

        $admin = $this->asSystem(fn () => User::factory()->create(['email' => 'operator@example.test']));
        $this->signIn($admin)->getJson('/settings/backups')->assertOk()->assertJsonCount(1, 'backups');
    }

    public function test_the_hub_card_follows_the_same_rule(): void
    {
        $solo = $this->createLab('Solo Lab');
        $keys = fn (User $u) => collect(SettingsHub::for(app(EffectivePermissions::class)->names($u)))->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();

        $this->assertContains('backups', $keys($solo['owner']));
        $this->assertContains('import', $keys($solo['owner']));
        $this->assertNotContains('backups', $keys($this->staff($solo, 'Branch Manager')));
        $this->assertContains('import', $keys($this->staff($solo, 'Branch Manager')), 'a manager may import patients');
        $this->assertNotContains('import', $keys($this->staff($solo, 'Pathologist')));

        $this->createLab('Second Lab');
        $this->assertNotContains('backups', $keys($solo['owner']), 'the card disappears on a shared host');
    }

    public function test_run_now_queues_a_job_once_and_is_audited(): void
    {
        Bus::fake();
        $lab = $this->createLab('Solo Lab');

        $this->signIn($lab['owner'])->postJson('/settings/backups/run')->assertStatus(202);
        Bus::assertDispatched(RunBackup::class, fn ($j) => $j->userId === $lab['owner']->id);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('auditable_type', 'backup')->whereRaw("new_values->>'action' = 'backup.run_requested'")->count());

        Backup::query()->create(['status' => 'running', 'disk' => 'backups', 'started_at' => now()]);
        $this->signIn($lab['owner'])->postJson('/settings/backups/run')->assertStatus(409)->assertJsonPath('reason', 'already_running');
    }

    public function test_the_download_needs_a_signed_link_the_right_user_and_is_audited(): void
    {
        $lab = $this->createLab('Solo Lab');
        $b = $this->backupRow();

        $this->signIn($lab['owner'])->get('/settings/backups/'.$b->id.'/download')->assertForbidden(); // unsigned
        $url = $this->signIn($lab['owner'])->postJson('/settings/backups/'.$b->id.'/link')->assertOk()->json('url');

        $res = $this->get($url)->assertOk();
        $this->assertSame('ENCRYPTED', $res->streamedContent());
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $lab['company']->id)->whereRaw("new_values->>'action' = 'backup.downloaded'")->where('auditable_id', $b->id)->count());

        // someone else cannot use the owner's link, nor a tampered one
        $manager = $this->staff($lab, 'Branch Manager');
        $this->signIn($manager)->get($url)->assertForbidden();
        $this->signIn($lab['owner'])->get($url.'x')->assertForbidden();

        // an expired link is refused
        $expired = URL::temporarySignedRoute('settings.backups.download', now()->subMinute(), ['backup' => $b->id, 'u' => $lab['owner']->id], absolute: false);
        $this->signIn($lab['owner'])->get($expired)->assertForbidden();
    }

    public function test_import_permissions_are_per_kind(): void
    {
        $lab = $this->createLab('Import Lab');
        $csv = UploadedFile::fake()->createWithContent('p.csv', "name,sex,dob\nAli,male,01/01/1990\n");

        $this->signIn($this->staff($lab, 'Receptionist'))->getJson('/settings/import')->assertForbidden();
        $this->signIn($this->staff($lab, 'Pathologist'))->postJson('/settings/import/patients/upload', ['file' => $csv])->assertForbidden();

        $mgr = $this->staff($lab, 'Branch Manager');
        $this->signIn($mgr)->getJson('/settings/import')->assertOk()->assertJsonCount(3, 'kinds'); // patients, referrers, legacy reports (no opening balances)
        $this->signIn($mgr)->postJson('/settings/import/opening_balances/upload', ['file' => $csv])->assertForbidden();

        $acct = $this->staff($lab, 'Accountant');
        // opening balances are a one-time go-live act: Owner only by default (an accountant can be granted it), so a stock Accountant has no import screen
        $this->signIn($acct)->getJson('/settings/import')->assertForbidden();
        $this->signIn($acct)->postJson('/settings/import/opening_balances/upload', ['file' => $csv])->assertForbidden();

        $owner = $this->signIn($lab['owner'])->getJson('/settings/import')->assertOk()->json('kinds');
        $this->assertCount(4, $owner);
        $this->signIn($lab['owner'])->postJson('/settings/import/unknown/upload', ['file' => $csv])->assertNotFound();
    }

    public function test_the_wizard_uploads_maps_previews_and_commits_for_the_signed_in_company(): void
    {
        $lab = $this->createLab('Wizard Lab');
        $other = $this->createLab('Other Lab');
        $csv = UploadedFile::fake()->createWithContent('old.csv', "Patient Name,Gender,Date of Birth,Mobile\nAli Raza,M,01/01/1990,0300-5551111\nBad Row,M,not-a-date,\n");

        $up = $this->signIn($lab['owner'])->postJson('/settings/import/patients/upload', ['file' => $csv])->assertOk()->assertJsonPath('rows', 2)->assertJsonPath('mapping.name', 'Patient Name');
        $token = $up->json('token');
        $payload = ['token' => $token, 'mapping' => $up->json('mapping'), 'file_name' => 'old.csv'];

        $pv = $this->signIn($lab['owner'])->postJson('/settings/import/patients/preview', $payload)->assertOk();
        $pv->assertJsonPath('new', 1)->assertJsonPath('invalid', 1)->assertJsonPath('committed', false);
        $this->assertSame(0, DB::table('patients')->where('company_id', $lab['company']->id)->count(), 'preview writes nothing');

        // with an error in the file the confirm refuses, unless the user chose to skip bad rows
        $this->signIn($lab['owner'])->postJson('/settings/import/patients/commit', $payload)->assertOk()->assertJsonPath('committed', false);
        $this->assertSame(0, DB::table('patients')->where('company_id', $lab['company']->id)->count());

        $this->signIn($lab['owner'])->postJson('/settings/import/patients/commit', $payload + ['skip_invalid' => true])->assertOk()->assertJsonPath('committed', true)->assertJsonPath('created', 1);
        $this->assertSame(1, DB::table('patients')->where('company_id', $lab['company']->id)->count());
        $this->assertSame(0, DB::table('patients')->where('company_id', $other['company']->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $lab['company']->id)->whereRaw("new_values->>'action' = 'import.committed'")->count());

        // the staged file is gone after a successful import; the token is useless in another company
        $this->signIn($lab['owner'])->postJson('/settings/import/patients/preview', $payload)->assertStatus(410);
        $up2 = $this->signIn($lab['owner'])->postJson('/settings/import/patients/upload', ['file' => $csv])->json();
        $this->signIn($other['owner'])->postJson('/settings/import/patients/preview', ['token' => $up2['token'], 'mapping' => $up2['mapping']])->assertStatus(410);
    }

    public function test_templates_download_and_each_template_validates_against_its_own_importer(): void
    {
        $lab = $this->createLab('Template Lab');
        foreach (['patients', 'referrers', 'opening_balances', 'legacy_reports'] as $kind) {
            $res = $this->signIn($lab['owner'])->get('/settings/import/templates/'.$kind)->assertOk();
            $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
            $body = $res->getContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
            $table = CsvTable::fromString($body);
            $svc = app(ImportService::class);
            $map = $svc->autoMap($svc->kind($kind), $table->headers);
            foreach ($svc->kind($kind)->fields() as $field => $def) {
                if ($def['required']) {
                    $this->assertArrayHasKey($field, $map, "{$kind}: the template header for {$field} is recognised");
                }
            }
        }
        $this->signIn($this->staff($lab, 'Receptionist'))->get('/settings/import/templates/patients')->assertForbidden();

        // the patients template itself imports cleanly (dry run)
        $csv = $this->signIn($lab['owner'])->get('/settings/import/templates/patients')->getContent();
        $path = $this->tmp.'/tpl.csv';
        file_put_contents($path, $csv);
        $this->artisan('lab:import', ['kind' => 'patients', 'file' => $path, '--company' => $lab['company']->id, '--dry-run' => true])->assertSuccessful();
    }
}
