<?php

namespace App\Services\Reports;

use App\Support\Storage\EncryptedStorage;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Thin wrapper over the filesystem for everything the report engine reads or writes: logos, signatures, imaging pictures, PDFs.
 * Nothing here knows whether the disk is local or S3. Report PDFs go through EncryptedStorage (AES at rest); branding images are read
 * from whatever disk their row names (fallback: the private disk) and transparently decrypted when they were stored encrypted.
 */
class ReportStorage
{
    public function __construct(private readonly EncryptedStorage $encrypted, private readonly Encrypter $encrypter) {}

    public function privateDiskName(): string
    {
        return (string) (config('reports.assets_disk') ?: config('lab.disks.private', 'local'));
    }

    public function privateDisk(): Filesystem
    {
        return Storage::disk($this->privateDiskName());
    }

    /** Key layout {company}/{branch|all}/{kind}/{uuid}.{ext}, same as the attachment service so a bucket stays tidy. */
    public function assetPath(string $companyId, ?string $branchId, string $kind, string $extension): string
    {
        return sprintf('%s/%s/%s/%s.%s', $companyId, $branchId ?? 'all', $kind, (string) Str::uuid7(), ltrim($extension, '.'));
    }

    /** @return array{disk: string, path: string, sha256: string, size: int} */
    public function putAsset(string $path, string $bytes, bool $encrypt = false): array
    {
        $disk = $this->privateDiskName();
        $this->privateDisk()->put($path, $encrypt ? $this->encrypter->encrypt($bytes, false) : $bytes);

        return ['disk' => $disk, 'path' => $path, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)];
    }

    public function deleteAsset(?string $disk, ?string $path): void
    {
        if ($path !== null && $path !== '') {
            try {
                Storage::disk($disk ?: $this->privateDiskName())->delete($path);
            } catch (Throwable) {
                // a missing file is already what we want
            }
        }
    }

    /** Raw image bytes or null (missing file, unreadable disk). Never throws: a missing logo must not stop a report. */
    public function readAsset(?string $disk, ?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            $bytes = Storage::disk($disk ?: $this->privateDiskName())->get($path);
        } catch (Throwable) {
            return null;
        }

        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        if ($this->looksLikeImage($bytes)) {
            return $bytes;
        }

        try {
            $plain = $this->encrypter->decrypt($bytes, false);

            return is_string($plain) && $this->looksLikeImage($plain) ? $plain : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** data: URI for mPDF/HTML, shrunk to keep a page small; null when the file is missing. */
    public function dataUri(?string $disk, ?string $path, int $maxWidth = 900, int $maxHeight = 900): ?string
    {
        $bytes = $this->readAsset($disk, $path);

        return $bytes === null ? null : ImageTools::dataUri($bytes, $maxWidth, $maxHeight);
    }

    // ---- report PDFs (encrypted) -------------------------------------------------------------------------------

    /** @return array{disk: string, path: string, sha256: string, size: int} */
    public function putPdf(string $path, string $pdf): array
    {
        return $this->encrypted->put($path, $pdf);
    }

    public function getPdf(string $path): string
    {
        return $this->encrypted->get($path);
    }

    public function pdfExists(string $path): bool
    {
        return $this->encrypted->exists($path);
    }

    public function pdfPath(string $companyId, ?string $branchId, string $reportId): string
    {
        return sprintf('%s/%s/reports/%s.pdf', $companyId, $branchId ?? 'all', $reportId);
    }

    private function looksLikeImage(string $bytes): bool
    {
        return str_starts_with($bytes, "\x89PNG") || str_starts_with($bytes, "\xFF\xD8\xFF") || str_starts_with($bytes, 'GIF8')
            || (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP');
    }
}
