<?php

namespace App\Services\Storage;

use App\Jobs\GenerateAttachmentThumbnail;
use App\Models\Platform\Attachment;
use App\Models\User;
use App\Support\Storage\EncryptedStorage;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every uploaded file goes through here: tenant path prefix `{company}/{branch}/{kind}/{uuid}.{ext}`, real-content MIME check against
 * the kind's allow-list, size cap, sha-256 checksum, optional app-level encryption (EncryptedStorage), signed temporary download links,
 * and direct-to-S3 presigned uploads for big non-encrypted kinds (imaging). No public URL is ever stored.
 */
class AttachmentService
{
    private const EXT = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
        'application/dicom' => 'dcm', 'text/csv' => 'csv', 'text/plain' => 'txt',
    ];

    public function __construct(private readonly EncryptedStorage $encrypted, private readonly CurrentTenant $tenant) {}

    /** @return array<string, mixed> */
    public function kind(string $kind): array
    {
        $cfg = config("access.attachment_kinds.{$kind}");

        if (! is_array($cfg)) {
            throw ValidationException::withMessages(['kind' => 'Unknown attachment kind.']);
        }

        return $cfg;
    }

    public function disk(string $kind): string
    {
        return $this->kind($kind)['disk'];
    }

    /** Direct browser-to-S3 upload needs an S3 disk and bytes the server does not have to encrypt itself. */
    public function directUploadSupported(string $kind): bool
    {
        $cfg = $this->kind($kind);

        return ! $cfg['encrypt'] && config("filesystems.disks.{$cfg['disk']}.driver") === 's3';
    }

    public function path(string $companyId, ?string $branchId, string $kind, string $ext): string
    {
        return $companyId.'/'.($branchId ?? 'shared').'/'.$kind.'/'.Str::uuid7()->toString().'.'.$ext;
    }

    /**
     * Server-side upload (local disk, S3 without presign, or encrypted kinds).
     *
     * @param  UploadedFile|string  $file  an uploaded file or raw bytes (generated PDFs/images)
     */
    public function store(Model $attachable, UploadedFile|string $file, string $kind, ?User $by = null, ?string $originalName = null, ?string $caption = null, string $collection = 'default'): Attachment
    {
        $cfg = $this->kind($kind);
        $bytes = $file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : $file;
        $name = $this->cleanName($originalName ?? ($file instanceof UploadedFile ? $file->getClientOriginalName() : 'file'));
        $mime = $this->detectMime($bytes, $name);
        $this->assertAllowed($kind, $mime, strlen($bytes));

        $companyId = (string) $this->tenant->companyId();
        $branchId = $this->tenant->branchId();
        $path = $this->path($companyId, $branchId, $kind, self::EXT[$mime]);
        $sha = hash('sha256', $bytes);

        if ($cfg['encrypt']) {
            $this->encrypted->put($path, $bytes);
        } else {
            Storage::disk($cfg['disk'])->put($path, $bytes, ['visibility' => 'private']);
        }

        try {
            $attachment = new Attachment([
                'attachable_type' => $attachable->getMorphClass(), 'attachable_id' => $attachable->getKey(), 'collection' => $collection,
                'disk' => $cfg['disk'], 'path' => $path, 'original_name' => $name, 'mime_type' => $mime, 'size_bytes' => strlen($bytes),
                'checksum_sha256' => $sha, 'caption' => $caption, 'is_encrypted' => $cfg['encrypt'], 'uploaded_by' => $by?->getKey(), 'branch_id' => $branchId,
            ]);
            $attachment->forceFill(['status' => 'ready'])->save();
        } catch (\Throwable $e) {
            Storage::disk($cfg['disk'])->delete($path);   // never leave an orphan object behind a failed insert

            throw $e;
        }

        $this->queueThumbnail($attachment, $kind);

        return $attachment;
    }

    /** Plain (decrypted) bytes. */
    public function contents(Attachment $attachment): string
    {
        return $attachment->is_encrypted ? $this->encrypted->get($attachment->path) : (string) Storage::disk($attachment->disk)->get($attachment->path);
    }

    public function exists(Attachment $attachment): bool
    {
        return Storage::disk($attachment->disk)->exists($attachment->path);
    }

    public function delete(Attachment $attachment): void
    {
        DB::transaction(function () use ($attachment): void {
            $paths = array_filter([$attachment->path, $attachment->thumbnail_path]);
            $disk = $attachment->disk;
            $attachment->delete();   // soft delete (audited); the bytes go right away, PHI is not kept past deletion
            Storage::disk($disk)->delete(array_values($paths));
        });
    }

    /** Download response. S3 plain files redirect to a 60-second presigned URL; everything else streams through the app. */
    public function download(Attachment $attachment, bool $thumbnail = false): Response
    {
        $path = $thumbnail && $attachment->thumbnail_path ? $attachment->thumbnail_path : $attachment->path;
        $mime = $thumbnail && $attachment->thumbnail_path ? 'image/jpeg' : $attachment->mime_type;
        $name = $thumbnail ? 'thumb-'.pathinfo($attachment->original_name, PATHINFO_FILENAME).'.jpg' : $attachment->original_name;
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        $disposition = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true) ? 'inline' : 'attachment';

        if (! $attachment->is_encrypted && config("filesystems.disks.{$attachment->disk}.driver") === 's3') {
            return redirect()->away(Storage::disk($attachment->disk)->temporaryUrl($path, now()->addSeconds(60), [
                'ResponseContentType' => $mime, 'ResponseContentDisposition' => $disposition.'; filename="'.addslashes($name).'"',
            ]));
        }

        $bytes = $attachment->is_encrypted ? $this->encrypted->get($path) : (string) Storage::disk($attachment->disk)->get($path);

        return response($bytes, 200, $headers + ['Content-Disposition' => $disposition.'; filename="'.addslashes($name).'"', 'Content-Length' => (string) strlen($bytes)]);
    }

    /**
     * Short-lived link bound to one user + one attachment. The caller has already checked tenant and permission; the download route
     * checks them again against the user named in the link, so a leaked link stops working when the user loses access.
     *
     * @return array{url: string, expires_at: string}
     */
    public function signedUrl(Attachment $attachment, User $user, bool $thumbnail = false, ?CarbonInterface $expires = null): array
    {
        $expires ??= now()->addMinutes((int) config('access.storage.download_ttl_minutes'));
        $params = ['attachment' => $attachment->getKey(), 'u' => $user->getKey()] + ($thumbnail ? ['thumb' => 1] : []);

        return ['url' => URL::temporarySignedRoute('attachments.download', $expires, $params), 'expires_at' => $expires->toIso8601String()];
    }

    /**
     * Step 1 of a direct upload: reserve the row + key and hand the browser a presigned PUT. Falls back to the server upload endpoint.
     *
     * @param  array{kind: string, filename: string, mime: string, size: int, checksum_sha256?: ?string, collection?: ?string, caption?: ?string}  $meta
     * @return array<string, mixed>
     */
    public function initUpload(Model $attachable, User $user, array $meta): array
    {
        $kind = $meta['kind'];
        $cfg = $this->kind($kind);
        $this->assertAllowed($kind, $meta['mime'], (int) $meta['size']);

        if (! $this->directUploadSupported($kind)) {
            return ['mode' => 'server', 'upload_url' => route($this->routeName('store'), [], false), 'method' => 'POST', 'reason' => $cfg['encrypt'] ? 'encrypted_kind' : 'local_storage'];
        }

        $companyId = (string) $this->tenant->companyId();
        $branchId = $this->tenant->branchId();
        $path = $this->path($companyId, $branchId, $kind, self::EXT[$meta['mime']]);
        $expires = now()->addMinutes((int) config('access.storage.presign_ttl_minutes'));

        $attachment = new Attachment([
            'attachable_type' => $attachable->getMorphClass(), 'attachable_id' => $attachable->getKey(), 'collection' => $meta['collection'] ?? 'default',
            'disk' => $cfg['disk'], 'path' => $path, 'original_name' => $this->cleanName($meta['filename']), 'mime_type' => $meta['mime'], 'size_bytes' => (int) $meta['size'],
            'checksum_sha256' => $meta['checksum_sha256'] ?? null, 'caption' => $meta['caption'] ?? null, 'is_encrypted' => false, 'uploaded_by' => $user->getKey(), 'branch_id' => $branchId,
        ]);
        $attachment->forceFill(['status' => 'pending', 'upload_expires_at' => $expires])->save();

        ['url' => $url, 'headers' => $headers] = Storage::disk($cfg['disk'])->temporaryUploadUrl($path, $expires, ['ContentType' => $meta['mime']]);

        return [
            'mode' => 'direct', 'attachment_id' => $attachment->getKey(),
            'upload' => ['method' => 'PUT', 'url' => $url, 'headers' => $headers + ['Content-Type' => $meta['mime']]],
            'complete_url' => route($this->routeName('uploads.complete'), ['attachment' => $attachment->getKey()], false), 'expires_at' => $expires->toIso8601String(),
        ];
    }

    /** Step 2: the browser says it is done; verify the object really is what was announced before the row becomes usable. */
    public function completeUpload(Attachment $attachment, User $user): Attachment
    {
        if ($attachment->status !== 'pending' || $attachment->uploaded_by !== $user->getKey()) {
            abort(404);
        }

        $disk = Storage::disk($attachment->disk);
        $reject = function (string $message) use ($attachment, $disk): never {
            $disk->delete($attachment->path);
            $attachment->forceDelete();

            throw ValidationException::withMessages(['file' => $message]);
        };

        if ($attachment->upload_expires_at !== null && $attachment->upload_expires_at->isPast()) {
            $reject('The upload link expired. Start the upload again.');
        }

        if (! $disk->exists($attachment->path)) {
            throw ValidationException::withMessages(['file' => 'The file has not arrived in storage yet.']);
        }

        $size = (int) $disk->size($attachment->path);
        $cfg = $this->kindForAttachment($attachment);

        if ($size !== (int) $attachment->size_bytes || $size > $cfg['max_kb'] * 1024) {
            $reject('The uploaded file size does not match what was announced.');
        }

        $stream = $disk->readStream($attachment->path);
        $head = $stream ? (string) fread($stream, 8192) : '';
        $stream && fclose($stream);
        $mime = $this->detectMime($head, $attachment->original_name);

        if (! in_array($mime, $cfg['mimes'], true) || $mime !== $attachment->mime_type) {
            $reject('The file content does not match the announced type.');
        }

        $sha = $attachment->checksum_sha256;
        if ($size <= (int) config('access.storage.checksum_verify_max_bytes')) {
            $ctx = hash_init('sha256');
            $s = $disk->readStream($attachment->path);
            while ($s && ! feof($s)) {
                hash_update($ctx, (string) fread($s, 1048576));
            }
            $s && fclose($s);
            $computed = hash_final($ctx);

            if ($sha !== null && ! hash_equals(strtolower($sha), $computed)) {
                $reject('The checksum does not match: the upload was corrupted.');
            }

            $sha = $computed;
        }

        $attachment->forceFill(['status' => 'ready', 'upload_expires_at' => null, 'checksum_sha256' => $sha, 'mime_type' => $mime, 'size_bytes' => $size])->save();
        $this->queueThumbnail($attachment, $this->kindName($attachment));

        return $attachment;
    }

    /** Kind of a stored attachment = the first configured kind on its disk whose path segment matches (`{company}/{branch}/{kind}/file`). */
    public function kindName(Attachment $attachment): string
    {
        $segment = explode('/', $attachment->path)[2] ?? '';

        return array_key_exists($segment, config('access.attachment_kinds')) ? $segment : 'order_file';
    }

    /** @return array<string, mixed> */
    public function kindForAttachment(Attachment $attachment): array
    {
        return $this->kind($this->kindName($attachment));
    }

    public function assertAllowed(string $kind, string $mime, int $size): void
    {
        $cfg = $this->kind($kind);

        if (! in_array($mime, $cfg['mimes'], true)) {
            throw ValidationException::withMessages(['file' => 'This file type is not allowed here ('.$mime.'). Allowed: '.implode(', ', $cfg['mimes']).'.']);
        }

        if ($size <= 0 || $size > $cfg['max_kb'] * 1024) {
            throw ValidationException::withMessages(['file' => 'The file must be between 1 byte and '.$cfg['max_kb'].' KB.']);
        }
    }

    /** MIME from the CONTENT (finfo), never from the client; csv is text/plain to finfo so the extension decides between the two. */
    public function detectMime(string $bytes, string $name = ''): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes, 0, 16384)) ?: 'application/octet-stream';

        if ($mime === 'text/plain' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'csv') {
            return 'text/csv';
        }

        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && strlen($bytes) < 16384 && @getimagesizefromstring($bytes) === false) {
            return 'application/octet-stream';   // claims to be an image but is not decodable
        }

        return $mime;
    }

    /** Web (session) and API (token) expose the same file endpoints under different route names. */
    private function routeName(string $suffix): string
    {
        return (request()->is('api/*') ? 'api.v1.attachments.' : 'attachments.').$suffix;
    }

    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"<>|*?:]+/u', '', $name) ?? 'file';

        return mb_substr(trim($name) !== '' ? trim($name) : 'file', 0, 255);
    }

    private function queueThumbnail(Attachment $attachment, string $kind): void
    {
        $cfg = $this->kind($kind);

        if (($cfg['thumbnail'] ?? false) && str_starts_with($attachment->mime_type, 'image/') && $attachment->mime_type !== 'application/dicom') {
            dispatch((new GenerateAttachmentThumbnail($attachment->getKey()))->forTenant((string) $attachment->company_id, $attachment->branch_id));
        }
    }
}
