<?php

namespace App\Support\Storage;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Storage;

/**
 * Encrypt-then-store helper for PHI files (report PDFs, imaging, signatures) on the private "phi" disk.
 * Files are small (a few MB at most), so whole-file AES-256 through the application encrypter is simple and safe; the
 * checksum is taken over the PLAINTEXT so integrity can be verified after decryption.
 */
class EncryptedStorage
{
    public function __construct(private readonly Encrypter $encrypter) {}

    public function disk(): string
    {
        return (string) config('lab.phi_disk', 'phi');
    }

    /** @return array{disk: string, path: string, sha256: string, size: int} */
    public function put(string $path, string $contents): array
    {
        Storage::disk($this->disk())->put($path, $this->encrypter->encrypt($contents, false));

        return ['disk' => $this->disk(), 'path' => $path, 'sha256' => hash('sha256', $contents), 'size' => strlen($contents)];
    }

    public function get(string $path): string
    {
        return $this->encrypter->decrypt(Storage::disk($this->disk())->get($path), false);
    }

    public function exists(string $path): bool
    {
        return Storage::disk($this->disk())->exists($path);
    }

    public function delete(string $path): bool
    {
        return Storage::disk($this->disk())->delete($path);
    }
}
