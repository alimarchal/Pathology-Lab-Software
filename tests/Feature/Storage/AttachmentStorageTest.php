<?php

namespace Tests\Feature\Storage;

use App\Models\Party\Patient;
use App\Models\Platform\Attachment;
use App\Models\User;
use App\Services\Storage\AttachmentService;
use App\Support\Storage\EncryptedStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Access\AccessTestCase;

class AttachmentStorageTest extends AccessTestCase
{
    private array $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['phi', 'private', 'public_assets'] as $disk) {
            Storage::fake($disk);
        }
        $this->lab = $this->createLab();
        $this->patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create());
    }

    private function png(int $w = 640, int $h = 480): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function upload(string $kind, UploadedFile $file, ?User $as = null, ?Patient $patient = null)
    {
        return ($as ? $this->signIn($as) : $this->actingAs($this->lab['owner']))->postJson('/attachments', [
            'kind' => $kind, 'file' => $file, 'attachable_type' => 'patient', 'attachable_id' => ($patient ?? $this->patient)->id,
        ]);
    }

    public function test_encrypted_kind_is_stored_encrypted_under_the_tenant_prefix_with_a_plaintext_checksum(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
        $res = $this->upload('patient_document', UploadedFile::fake()->createWithContent('referral.pdf', $pdf))->assertCreated();

        $row = Attachment::query()->findOrFail($res->json('data.id'));
        $this->assertTrue($row->is_encrypted);
        $this->assertSame('phi', $row->disk);
        $this->assertSame('application/pdf', $row->mime_type);
        $this->assertSame(hash('sha256', $pdf), $row->checksum_sha256);
        $this->assertStringStartsWith("{$this->lab['company']->id}/{$this->lab['branch']->id}/patient_document/", $row->path);
        $this->assertStringEndsWith('.pdf', $row->path);

        $onDisk = Storage::disk('phi')->get($row->path);
        $this->assertStringNotContainsString('%PDF', $onDisk, 'bytes on disk are ciphertext');
        $this->assertSame($pdf, app(EncryptedStorage::class)->get($row->path));
        $this->assertSame($pdf, app(AttachmentService::class)->contents($row));
        $this->assertArrayNotHasKey('path', $res->json('data'), 'the storage path is never exposed to clients');
    }

    public function test_content_is_sniffed_not_trusted_and_limits_are_enforced(): void
    {
        $this->upload('imaging', UploadedFile::fake()->createWithContent('scan.png', '<html><script>alert(1)</script></html>'))->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload('patient_document', UploadedFile::fake()->createWithContent('x.pdf', 'just text pretending'))->assertStatus(422);
        $this->upload('imaging', UploadedFile::fake()->createWithContent('x.png', "\x89PNG\r\n\x1a\nnot really"))->assertStatus(422);
        $this->upload('signature', UploadedFile::fake()->createWithContent('big.png', $this->png().str_repeat('0', 1100 * 1024)))->assertStatus(422);
        $this->upload('nope', UploadedFile::fake()->createWithContent('a.png', $this->png()))->assertStatus(422);
        $this->upload('imaging', UploadedFile::fake()->createWithContent('a.png', $this->png()))->assertCreated();
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_signed_download_checks_signature_expiry_user_tenant_and_permission(): void
    {
        $id = $this->upload('imaging', UploadedFile::fake()->createWithContent('a.png', $this->png()))->json('data.id');

        $link = $this->postJson("/attachments/{$id}/link")->assertOk()->json('data.download.url');
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'no-store, private');

        // tampered / unsigned
        $this->get(preg_replace('/signature=[^&]+/', 'signature=abc', $link))->assertForbidden();
        $this->get("/files/{$id}")->assertForbidden();
        // named user swapped for another (signature no longer matches)
        $this->get(preg_replace('/u=[^&]+/', 'u='.Str::uuid(), $link))->assertForbidden();

        // valid until the configured time, expired right after it
        $ttl = (int) config('access.storage.download_ttl_minutes');
        $this->travel($ttl - 1)->minutes();
        $this->get($link)->assertOk();
        $this->travelBack();
        $this->travel($ttl + 1)->minutes();
        $this->get($link)->assertForbidden();
        $this->travelBack();

        // a user without the kind's permission (technician has no patients.view/results... imaging needs results.view: tech has it; use accountant)
        $accountant = $this->staff($this->lab, 'Accountant');
        $this->signIn($accountant)->postJson("/attachments/{$id}/link")->assertForbidden();
        $forged = app(AttachmentService::class)->signedUrl(Attachment::query()->withoutGlobalScopes()->findOrFail($id), $accountant)['url'];
        $this->get($forged)->assertForbidden();

        // another company's user cannot see the file even with a validly signed link naming them
        $other = $this->createLab('Other');
        $foreign = app(AttachmentService::class)->signedUrl(Attachment::query()->withoutGlobalScopes()->findOrFail($id), $other['owner'])['url'];
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->get($foreign)->assertNotFound();
        $this->signIn($other['owner'])->postJson("/attachments/{$id}/link")->assertNotFound();
        $this->deleteJson("/attachments/{$id}")->assertNotFound();
    }

    public function test_cross_company_attachable_is_rejected_and_listing_respects_kind_permissions(): void
    {
        $other = $this->createLab('Other');
        $theirs = $this->asSystem(fn () => Patient::factory()->forBranch($other['branch'])->create());
        $this->upload('imaging', UploadedFile::fake()->createWithContent('a.png', $this->png()), null, $theirs)->assertStatus(422);

        $this->upload('imaging', UploadedFile::fake()->createWithContent('a.png', $this->png()))->assertCreated();
        $this->upload('patient_document', UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF"))->assertCreated();

        $all = $this->getJson("/attachments?attachable_type=patient&attachable_id={$this->patient->id}")->assertOk()->json('data');
        $this->assertCount(2, $all);

        // pathologist: results.view yes (imaging), patients.view yes (documents)... technician has no patients.view -> only imaging
        $tech = $this->staff($this->lab, 'Technician');
        $kinds = collect($this->signIn($tech)->getJson("/attachments?attachable_type=patient&attachable_id={$this->patient->id}")->json('data'))->pluck('kind');
        $this->assertSame(['imaging'], $kinds->all());
    }

    public function test_delete_removes_the_bytes(): void
    {
        $id = $this->upload('imaging', UploadedFile::fake()->createWithContent('a.png', $this->png()))->json('data.id');
        $path = Attachment::query()->findOrFail($id)->path;
        Storage::disk('phi')->assertExists($path);

        $this->deleteJson("/attachments/{$id}")->assertOk();
        Storage::disk('phi')->assertMissing($path);
        $this->assertNull(Attachment::query()->find($id));
    }

    public function test_queued_thumbnail_is_generated_and_served_via_its_own_signed_link(): void
    {
        $id = $this->upload('imaging', UploadedFile::fake()->createWithContent('big.png', $this->png(1600, 1200)))->json('data.id');
        $row = Attachment::query()->findOrFail($id);

        $this->assertNotNull($row->thumbnail_path, 'queue is sync in tests');
        $this->assertStringContainsString('/thumbs/', $row->thumbnail_path);
        [$w, $h] = getimagesizefromstring(Storage::disk('phi')->get($row->thumbnail_path));
        $this->assertSame(320, max($w, $h));

        $links = $this->postJson("/attachments/{$id}/link")->json('data');
        $this->assertNotNull($links['thumbnail']);
        $this->get($links['thumbnail']['url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_encrypted_kinds_get_encrypted_thumbnails(): void
    {
        $id = $this->upload('patient_document', UploadedFile::fake()->createWithContent('scan.png', $this->png(900, 900)))->json('data.id');
        $row = Attachment::query()->findOrFail($id);

        $this->assertNotNull($row->thumbnail_path);
        $this->assertFalse(@getimagesizefromstring(Storage::disk('phi')->get($row->thumbnail_path)), 'thumbnail bytes are ciphertext too');
        $this->assertNotFalse(getimagesizefromstring(app(EncryptedStorage::class)->get($row->thumbnail_path)));
    }

    public function test_direct_upload_falls_back_to_the_server_endpoint_on_local_storage_and_for_encrypted_kinds(): void
    {
        $meta = ['filename' => 'a.png', 'mime' => 'image/png', 'size' => 1000, 'attachable_type' => 'patient', 'attachable_id' => $this->patient->id];
        $this->actingAs($this->lab['owner'])->postJson('/attachments/uploads', ['kind' => 'imaging'] + $meta)->assertOk()->assertJsonPath('data.mode', 'server')->assertJsonPath('data.upload_url', '/attachments');
        $this->postJson('/attachments/uploads', ['kind' => 'patient_document'] + $meta)->assertOk()->assertJsonPath('data.mode', 'server')->assertJsonPath('data.reason', 'encrypted_kind');
        // allow-list is enforced before anything is reserved
        $this->postJson('/attachments/uploads', ['kind' => 'imaging', 'mime' => 'image/svg+xml'] + $meta)->assertStatus(422);
        $this->postJson('/attachments/uploads', ['kind' => 'imaging', 'size' => 999999999] + $meta)->assertStatus(422);
        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_presigned_direct_upload_init_on_an_s3_disk(): void
    {
        config(['filesystems.disks.phi' => [
            'driver' => 's3', 'key' => 'AKIATESTKEY', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'lab-bucket',
            'endpoint' => 'https://minio.example.test', 'use_path_style_endpoint' => true, 'root' => 'phi', 'throw' => true,
        ]]);
        Storage::purge('phi');

        $res = $this->actingAs($this->lab['owner'])->postJson('/attachments/uploads', [
            'kind' => 'imaging', 'filename' => 'ultrasound.png', 'mime' => 'image/png', 'size' => 2_000_000, 'checksum_sha256' => str_repeat('a', 64),
            'attachable_type' => 'patient', 'attachable_id' => $this->patient->id,
        ])->assertOk()->json('data');

        $this->assertSame('direct', $res['mode']);
        $this->assertSame('PUT', $res['upload']['method']);
        $this->assertStringStartsWith('https://minio.example.test/lab-bucket/phi/'.$this->lab['company']->id.'/'.$this->lab['branch']->id.'/imaging/', $res['upload']['url']);
        $this->assertStringContainsString('X-Amz-Signature=', $res['upload']['url']);
        $this->assertMatchesRegularExpression('/X-Amz-Expires=(899|900)/', $res['upload']['url']);
        $this->assertSame("/attachments/uploads/{$res['attachment_id']}/complete", $res['complete_url']);

        $row = Attachment::query()->findOrFail($res['attachment_id']);
        $this->assertSame('pending', $row->status);
        $this->assertNotNull($row->upload_expires_at);
        $this->assertNull(Attachment::query()->where('status', 'ready')->find($row->id));

        // a pending reservation can not be downloaded or listed
        $this->postJson("/attachments/{$row->id}/link")->assertNotFound();
        $this->getJson("/attachments?attachable_type=patient&attachable_id={$this->patient->id}")->assertJsonCount(0, 'data');
    }

    public function test_completing_a_direct_upload_verifies_size_type_checksum_and_owner(): void
    {
        $png = $this->png();
        $make = function (array $over = []) use ($png): Attachment {
            $path = "{$this->lab['company']->id}/{$this->lab['branch']->id}/imaging/".Str::uuid7().'.png';
            Storage::disk('phi')->put($path, $over['bytes'] ?? $png);
            $a = new Attachment([
                'attachable_type' => $this->patient->getMorphClass(), 'attachable_id' => $this->patient->id, 'collection' => 'default', 'disk' => 'phi', 'path' => $path,
                'original_name' => 'a.png', 'mime_type' => 'image/png', 'size_bytes' => $over['size'] ?? strlen($png), 'checksum_sha256' => $over['sha'] ?? hash('sha256', $png),
                'uploaded_by' => $this->lab['owner']->id, 'branch_id' => $this->lab['branch']->id,
            ]);
            $a->forceFill(['status' => 'pending', 'upload_expires_at' => $over['expires'] ?? now()->addMinutes(10)])->save();
            // saving as a signed-in user warms Spatie's relation cache before the team is bound; request with a fresh instance like production does
            $this->actingAs(User::query()->findOrFail($this->lab['owner']->id));

            return $a;
        };
        $this->actingAs($this->lab['owner']);

        $ok = $make();
        $this->postJson("/attachments/uploads/{$ok->id}/complete")->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertSame(hash('sha256', $png), $ok->fresh()->checksum_sha256);
        $this->assertNotNull($ok->fresh()->thumbnail_path);

        $badSize = $make(['size' => 10]);
        $this->postJson("/attachments/uploads/{$badSize->id}/complete")->assertStatus(422);
        $this->assertNull(Attachment::query()->withTrashed()->find($badSize->id));
        Storage::disk('phi')->assertMissing($badSize->path);

        $html = '<html>x</html>';
        $badType = $make(['bytes' => $html, 'size' => strlen($html), 'sha' => hash('sha256', $html)]);
        $this->postJson("/attachments/uploads/{$badType->id}/complete")->assertStatus(422);
        Storage::disk('phi')->assertMissing($badType->path);

        $badSum = $make(['sha' => str_repeat('b', 64)]);
        $this->postJson("/attachments/uploads/{$badSum->id}/complete")->assertStatus(422);

        $expired = $make(['expires' => now()->subMinute()]);
        $this->postJson("/attachments/uploads/{$expired->id}/complete")->assertStatus(422);

        // somebody else cannot finish my upload
        $mine = $make();
        $this->signIn($this->staff($this->lab, 'Technician'))->postJson("/attachments/uploads/{$mine->id}/complete")->assertNotFound();
    }

    public function test_stale_pending_reservations_are_pruned(): void
    {
        $path = "{$this->lab['company']->id}/shared/imaging/".Str::uuid7().'.png';
        Storage::disk('phi')->put($path, 'x');
        $a = new Attachment([
            'attachable_type' => $this->patient->getMorphClass(), 'attachable_id' => $this->patient->id, 'disk' => 'phi', 'path' => $path, 'original_name' => 'a.png',
            'mime_type' => 'image/png', 'size_bytes' => 1, 'uploaded_by' => $this->lab['owner']->id,
        ]);
        $a->forceFill(['status' => 'pending', 'upload_expires_at' => now()->subDays(3), 'company_id' => $this->lab['company']->id])->saveQuietly();
        $this->asSystem(fn () => $this->assertSame(1, Attachment::query()->where('status', 'pending')->count()));

        Artisan::call('lab:storage:prune-pending');

        $this->asSystem(fn () => $this->assertSame(0, Attachment::query()->withTrashed()->where('status', 'pending')->count()));
        Storage::disk('phi')->assertMissing($path);
    }

    public function test_storage_migrate_copies_repoints_and_only_deletes_the_source_on_request(): void
    {
        $a = $this->upload('patient_document', UploadedFile::fake()->createWithContent('a.png', $this->png(900, 900)))->json('data.id');
        $row = Attachment::query()->findOrFail($a);
        $bytes = Storage::disk('phi')->get($row->path);
        $thumb = $row->thumbnail_path;

        $this->artisan('lab:storage:migrate', ['from' => 'phi', 'to' => 'private', '--dry-run' => true])->expectsOutputToContain('would move')->assertSuccessful();
        $this->assertSame('phi', $row->fresh()->disk);

        $this->artisan('lab:storage:migrate', ['from' => 'phi', 'to' => 'private'])->assertSuccessful();
        $this->asSystem(function () use ($a, $row, $bytes, $thumb) {
            $moved = Attachment::query()->findOrFail($a);
            $this->assertSame('private', $moved->disk);
            $this->assertSame($bytes, Storage::disk('private')->get($row->path), 'copied as stored (still encrypted)');
            Storage::disk('private')->assertExists($thumb);
            Storage::disk('phi')->assertExists($row->path);
        });

        // repoint back and delete the source this time
        $this->asSystem(fn () => Attachment::query()->whereKey($a)->update(['disk' => 'phi']));
        $this->artisan('lab:storage:migrate', ['from' => 'phi', 'to' => 'private', '--delete-source' => true])->assertSuccessful();
        Storage::disk('phi')->assertMissing($row->path);
        $this->artisan('lab:storage:migrate', ['from' => 'phi', 'to' => 'nowhere'])->assertFailed();
        $this->artisan('lab:storage:migrate', ['from' => 'phi', 'to' => 'phi'])->assertFailed();
    }

    public function test_env_driven_disk_configuration(): void
    {
        $load = function (array $env): array {
            $keys = array_keys($env);
            $old = array_map(fn ($k) => $_ENV[$k] ?? null, $keys);
            foreach ($env as $k => $v) {
                putenv("{$k}={$v}");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }

            try {
                return (require config_path('filesystems.php'))['disks'];
            } finally {
                foreach ($keys as $i => $k) {
                    putenv($k);
                    unset($_SERVER[$k]);
                    $old[$i] === null ? ($_ENV[$k] = null) : ($_ENV[$k] = $old[$i]);
                    unset($_ENV[$k]);
                }
            }
        };

        $local = $load(['FILESYSTEM_DISK' => 'local']);
        foreach (['private', 'phi', 'public_assets'] as $d) {
            $this->assertSame('local', $local[$d]['driver']);
        }
        $this->assertFalse($local['phi']['serve']);

        $s3 = $load([
            'FILESYSTEM_DISK' => 's3', 'AWS_ACCESS_KEY_ID' => 'k', 'AWS_SECRET_ACCESS_KEY' => 's', 'AWS_DEFAULT_REGION' => 'eu-west-1', 'AWS_BUCKET' => 'lab',
            'AWS_ENDPOINT' => 'https://minio.local:9000', 'AWS_USE_PATH_STYLE_ENDPOINT' => 'true', 'AWS_SSE' => 'AES256', 'AWS_ROOT_PREFIX' => 'tenant-a',
        ]);
        foreach (['private' => 'private', 'phi' => 'phi', 'public_assets' => 'public'] as $disk => $prefix) {
            $this->assertSame('s3', $s3[$disk]['driver'], $disk);
            $this->assertSame('lab', $s3[$disk]['bucket']);
            $this->assertSame("tenant-a/{$prefix}", $s3[$disk]['root']);
            $this->assertSame('https://minio.local:9000', $s3[$disk]['endpoint']);
            $this->assertTrue($s3[$disk]['use_path_style_endpoint']);
            $this->assertSame('AES256', $s3[$disk]['options']['ServerSideEncryption']);
        }
        $this->assertSame('private', $s3['phi']['visibility']);
        $this->assertSame('public', $s3['public_assets']['visibility']);

        // one disk can stay local while the rest is on S3
        $mixed = $load(['FILESYSTEM_DISK' => 's3', 'AWS_BUCKET' => 'lab', 'LAB_PHI_DISK_DRIVER' => 'local']);
        $this->assertSame('local', $mixed['phi']['driver']);
        $this->assertSame('s3', $mixed['private']['driver']);
    }

    public function test_real_s3_roundtrip_when_credentials_are_provided(): void
    {
        $bucket = env('LAB_S3_TEST_BUCKET');
        if (! $bucket || ! env('LAB_S3_TEST_KEY') || ! env('LAB_S3_TEST_SECRET')) {
            $this->markTestSkipped('S3 integration test skipped: set LAB_S3_TEST_BUCKET, LAB_S3_TEST_KEY and LAB_S3_TEST_SECRET (optionally LAB_S3_TEST_ENDPOINT, LAB_S3_TEST_REGION, LAB_S3_TEST_PATH_STYLE=true for MinIO) to run it against a real bucket.');
        }

        config(['filesystems.disks.s3_it' => [
            'driver' => 's3', 'key' => env('LAB_S3_TEST_KEY'), 'secret' => env('LAB_S3_TEST_SECRET'), 'region' => env('LAB_S3_TEST_REGION', 'us-east-1'), 'bucket' => $bucket,
            'endpoint' => env('LAB_S3_TEST_ENDPOINT'), 'use_path_style_endpoint' => (bool) env('LAB_S3_TEST_PATH_STYLE', false), 'root' => 'lab-it/'.Str::uuid(), 'throw' => true,
        ]]);
        $disk = Storage::disk('s3_it');
        $disk->put('a/b.txt', 'hello');
        $this->assertSame('hello', $disk->get('a/b.txt'));
        $this->assertStringContainsString('X-Amz-Signature', $disk->temporaryUrl('a/b.txt', now()->addMinute()));
        $this->assertStringContainsString('X-Amz-Signature', $disk->temporaryUploadUrl('a/c.txt', now()->addMinute())['url']);
        $disk->delete('a/b.txt');
        $this->assertFalse($disk->exists('a/b.txt'));
    }
}
