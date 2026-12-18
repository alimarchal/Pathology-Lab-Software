<?php

namespace App\Support\Install;

use Throwable;

/**
 * Makes sure public/storage points at storage/app/public (what `php artisan storage:link` does), without asking the user to run it.
 * Repairs a broken or wrong link. If symlink() is disabled it falls back to the documented alternative and reports a warning.
 */
final class StorageLinker
{
    public function __construct(private readonly ?string $link = null, private readonly ?string $target = null) {}

    /** @return array{status: 'ok'|'created'|'repaired'|'warning'|'failed', message: string} */
    public function ensure(): array
    {
        $link = $this->link ?? InstallPaths::publicLink();
        $target = $this->target ?? InstallPaths::storagePublic();
        if (! is_dir($target)) {
            @mkdir($target, 0775, true);
        }

        if (is_link($link)) {
            if (is_dir($link) && realpath($link) === realpath($target)) {
                return ['status' => 'ok', 'message' => 'public/storage already points at storage/app/public'];
            }
            // broken or pointing somewhere else: replace the link (a link is never a data folder, removing it deletes no data)
            @unlink($link);
            $repaired = true;
        } elseif (file_exists($link)) {
            if (is_dir($link) && count(array_diff(scandir($link) ?: [], ['.', '..'])) === 0) {
                @rmdir($link);
                $repaired = true;
            } else {
                return ['status' => 'failed', 'message' => 'public/storage exists as a real file or folder with content. Move or delete it, then press Retry (the installer will not delete real files).'];
            }
        } else {
            $repaired = false;
        }

        try {
            if (! function_exists('symlink') || ! @symlink($target, $link)) {
                throw new \RuntimeException('symlink() failed');
            }
        } catch (Throwable) {
            return ['status' => 'warning', 'message' => 'This server does not allow symbolic links, so public/storage could not be created. Logos and other public files will not show until you do one of these: run "php artisan storage:link" from an SSH account that may create links; ask the host to enable symlink(); or serve storage/app/public at /storage with a web-server alias (see docs/guides/installation.md, section "No symlinks").'];
        }

        return ['status' => $repaired ? 'repaired' : 'created', 'message' => ($repaired ? 'Repaired' : 'Created').' the link public/storage -> storage/app/public'];
    }

    public function isHealthy(): bool
    {
        $link = $this->link ?? InstallPaths::publicLink();

        return is_link($link) && is_dir($link) && realpath($link) === realpath($this->target ?? InstallPaths::storagePublic());
    }
}
