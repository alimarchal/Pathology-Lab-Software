<?php

namespace Tests\Feature\Security;

use App\Models\Party\Patient;
use App\Support\Security\BlindIndex;
use App\Support\Storage\EncryptedStorage;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Patient PII is encrypted at rest; exact-match search runs through keyed blind indexes. */
class PatientEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Secure Lab');
    }

    private function patient(array $attrs = [], ?array $lab = null): Patient
    {
        $lab ??= $this->lab;

        return $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create($attrs));
    }

    public function test_pii_columns_are_ciphertext_in_the_database_and_plain_through_the_model(): void
    {
        $p = $this->patient(['cnic' => '35202-1234567-1', 'phone' => '0300-1234567', 'email' => 'Ayesha@Example.test', 'address' => '12 Mall Road, Lahore', 'guardian_name' => 'Imran Khan']);

        $raw = (array) DB::table('patients')->where('id', $p->id)->first();
        foreach (['cnic' => '35202', 'phone' => '1234567', 'email' => 'example', 'address' => 'Mall Road', 'guardian_name' => 'Imran'] as $col => $needle) {
            $this->assertStringNotContainsString($needle, $raw[$col], "{$col} is stored in clear");
            $this->assertSame(substr((string) $raw[$col], 0, 1), 'e', 'Laravel payload'); // base64 of {"iv":...} starts with eyJ
            $this->assertNotEmpty(Crypt::decryptString($raw[$col]));
        }

        $fresh = $this->asSystem(fn () => Patient::query()->findOrFail($p->id));
        $this->assertSame('35202-1234567-1', $fresh->cnic);
        $this->assertSame('Imran Khan', $fresh->guardian_name);
        $this->assertSame('12 Mall Road, Lahore', $fresh->address);
        $this->assertArrayNotHasKey('phone_bidx', $fresh->toArray());
    }

    public function test_exact_match_search_by_blind_index_ignores_formatting_and_stays_inside_the_company(): void
    {
        $p = $this->patient(['phone' => '0300-1234567', 'cnic' => '35202-1234567-1', 'email' => 'Ayesha@Example.test']);
        $this->patient(['phone' => '0301-7654321']);

        $other = $this->createLab('Other Lab');
        $this->patient(['phone' => '0300-1234567'], $other); // same number in another lab

        $this->actingAs($this->lab['owner']);
        $this->assertSame([$p->id], Patient::whereBlind('phone', '+92 300 1234567')->pluck('id')->all());
        $this->assertSame([$p->id], Patient::whereBlind('phone', '03001234567')->pluck('id')->all());
        $this->assertSame([$p->id], Patient::whereBlind('cnic', '3520212345671')->pluck('id')->all());
        $this->assertSame([$p->id], Patient::whereBlind('email', ' ayesha@example.TEST ')->pluck('id')->all());
        $this->assertSame([], Patient::whereBlind('phone', '0300-0000000')->pluck('id')->all());
        $this->assertSame([], Patient::whereBlind('phone', null)->pluck('id')->all(), 'null never matches every empty row');
        $this->assertSame([], Patient::whereBlind('phone', '  ')->pluck('id')->all());

        $this->actingAs($other['owner']);
        $this->assertCount(1, Patient::whereBlind('phone', '0300-1234567')->get());
        $this->assertNotSame($p->id, Patient::whereBlind('phone', '0300-1234567')->value('id'));
    }

    public function test_hash_differs_per_company_and_per_field_and_is_keyed(): void
    {
        $this->assertNotSame(BlindIndex::hash('company-a', 'phone', '03001234567'), BlindIndex::hash('company-b', 'phone', '03001234567'));
        $this->assertNotSame(BlindIndex::hash('company-a', 'phone', '1234567890'), BlindIndex::hash('company-a', 'cnic', '1234567890'));
        $this->assertSame(64, strlen(BlindIndex::hash('company-a', 'phone', '03001234567')));
        $this->assertNotSame(hash('sha256', 'company-a|phone|3001234567'), BlindIndex::hash('company-a', 'phone', '03001234567'), 'must be an HMAC, not a bare hash');

        config(['lab.blind_index_key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->assertNotSame(BlindIndex::hash('company-a', 'phone', '03001234567'), (function () {
            config(['lab.blind_index_key' => null]);

            return BlindIndex::hash('company-a', 'phone', '03001234567');
        })());
    }

    public function test_index_follows_updates_and_nulling_a_field(): void
    {
        $p = $this->patient(['phone' => '0300-1111111']);
        $before = DB::table('patients')->where('id', $p->id)->value('phone_bidx');

        $this->actingAs($this->lab['owner']);
        $p = Patient::query()->findOrFail($p->id);
        $p->update(['phone' => '0300-2222222']);
        $this->assertNotSame($before, DB::table('patients')->where('id', $p->id)->value('phone_bidx'));
        $this->assertSame([], Patient::whereBlind('phone', '0300-1111111')->pluck('id')->all());
        $this->assertSame([$p->id], Patient::whereBlind('phone', '0300-2222222')->pluck('id')->all());

        $p->update(['name' => 'Renamed only']);
        $this->assertSame([$p->id], Patient::whereBlind('phone', '0300-2222222')->pluck('id')->all(), 'unrelated update keeps the index');

        $p->update(['phone' => null]);
        $this->assertNull(DB::table('patients')->where('id', $p->id)->value('phone_bidx'));
        $this->assertNull(DB::table('patients')->where('id', $p->id)->value('phone'));
    }

    public function test_audit_log_masks_values_and_never_stores_ciphertext_or_hashes(): void
    {
        $this->actingAs($this->lab['owner']);
        $p = Patient::create(['registered_branch_id' => $this->lab['branch']->id, 'mrn' => 'MRN-ENC', 'name' => 'Ayesha', 'sex' => 'female', 'dob' => '1985-03-04', 'cnic' => '35202-1234567-1', 'phone' => '03001234567', 'email' => 'a@b.test', 'address' => 'Mall Road', 'guardian_name' => 'Imran']);
        $p->update(['phone' => '03007654321', 'address' => 'Canal View']);

        $json = DB::table('audit_logs')->where('auditable_id', $p->id)->get()->map(fn ($r) => $r->old_values.$r->new_values)->implode('');
        foreach (['35202', '03001234567', '03007654321', 'Mall Road', 'Canal View', 'Imran', 'eyJpdiI6'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringNotContainsString('bidx', $json);
        $this->assertStringContainsString('[masked]', $json);
        $this->assertStringContainsString('Ayesha', $json);
    }

    public function test_plaintext_left_from_before_encryption_is_upgraded_by_the_command(): void
    {
        $p = $this->patient();
        DB::table('patients')->where('id', $p->id)->update(['phone' => '0300-5555555', 'cnic' => '35202-0000000-0', 'email' => null, 'phone_bidx' => null, 'cnic_bidx' => null]);

        Artisan::call('lab:encrypt-patients');

        $raw = DB::table('patients')->where('id', $p->id)->first();
        $this->assertSame('0300-5555555', Crypt::decryptString($raw->phone));
        $this->assertNotNull($raw->phone_bidx);
        $this->assertNull($raw->email_bidx);

        $this->actingAs($this->lab['owner']);
        $this->assertSame([$p->id], Patient::whereBlind('phone', '03005555555')->pluck('id')->all());
        $this->assertSame('35202-0000000-0', Patient::query()->findOrFail($p->id)->cnic);

        // idempotent: a second run changes nothing
        $before = DB::table('patients')->where('id', $p->id)->value('phone');
        Artisan::call('lab:encrypt-patients');
        $this->assertSame($before, DB::table('patients')->where('id', $p->id)->value('phone'));
    }

    public function test_phi_files_are_encrypted_on_the_private_disk(): void
    {
        Storage::fake('phi');
        $storage = app(EncryptedStorage::class);

        $meta = $storage->put('reports/2026/r1.pdf', '%PDF-1.7 Ayesha glucose 5.4');

        $this->assertSame('phi', $meta['disk']);
        $this->assertSame(hash('sha256', '%PDF-1.7 Ayesha glucose 5.4'), $meta['sha256']);
        $onDisk = Storage::disk('phi')->get('reports/2026/r1.pdf');
        $this->assertStringNotContainsString('Ayesha', $onDisk);
        $this->assertStringNotContainsString('%PDF', $onDisk);
        $this->assertSame('%PDF-1.7 Ayesha glucose 5.4', $storage->get('reports/2026/r1.pdf'));

        Storage::disk('phi')->put('reports/forged.pdf', 'plain bytes');
        $this->expectException(DecryptException::class);
        $storage->get('reports/forged.pdf');
    }

    public function test_the_phi_disk_is_private_and_not_served(): void
    {
        $this->assertSame(false, config('filesystems.disks.phi.serve'));
        $this->assertSame('private', config('filesystems.disks.phi.visibility'));
        $this->assertStringNotContainsString(public_path(), config('filesystems.disks.phi.root'));
    }
}
