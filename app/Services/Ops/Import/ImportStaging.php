<?php

namespace App\Services\Ops\Import;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Uploaded import files wait here between the wizard's steps (private disk, per company, never web-served); removed after the import or after a day. */
class ImportStaging
{
    private function disk()
    {
        return Storage::disk('private');
    }

    private function path(string $companyId, string $token, string $ext): string
    {
        return "import-staging/{$companyId}/{$token}.{$ext}";
    }

    public function put(string $companyId, string $csvBytes, ?string $zipTmpPath = null): string
    {
        $token = Str::uuid7()->toString();
        $this->disk()->put($this->path($companyId, $token, 'csv'), $csvBytes);
        if ($zipTmpPath !== null) {
            $in = fopen($zipTmpPath, 'rb');
            $this->disk()->writeStream($this->path($companyId, $token, 'zip'), $in);
            is_resource($in) && fclose($in);
        }

        return $token;
    }

    public function csv(string $companyId, string $token): ?string
    {
        return Str::isUuid($token) && $this->disk()->exists($p = $this->path($companyId, $token, 'csv')) ? (string) $this->disk()->get($p) : null;
    }

    /** Local path of the staged zip (copied to a temp file: the disk may be S3). */
    public function zipToTemp(string $companyId, string $token): ?string
    {
        if (! Str::isUuid($token) || ! $this->disk()->exists($p = $this->path($companyId, $token, 'zip'))) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        $out = fopen($tmp, 'wb');
        $in = $this->disk()->readStream($p);
        stream_copy_to_stream($in, $out);
        fclose($out);
        is_resource($in) && fclose($in);

        return $tmp;
    }

    public function forget(string $companyId, string $token): void
    {
        foreach (['csv', 'zip'] as $ext) {
            $this->disk()->delete($this->path($companyId, $token, $ext));
        }
    }

    public function prune(int $hours = 24): int
    {
        $n = 0;
        foreach ($this->disk()->allFiles('import-staging') as $f) {
            if ($this->disk()->lastModified($f) < now()->subHours($hours)->getTimestamp()) {
                $this->disk()->delete($f);
                $n++;
            }
        }

        return $n;
    }
}
