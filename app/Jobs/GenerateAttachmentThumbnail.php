<?php

namespace App\Jobs;

use App\Jobs\Concerns\TenantAware;
use App\Models\Platform\Attachment;
use App\Services\Storage\AttachmentService;
use App\Support\Storage\EncryptedStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/** Creates a small JPEG next to an image attachment (same disk, same encryption) so lists and viewers do not download megabyte originals. */
class GenerateAttachmentThumbnail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, TenantAware;

    public int $tries = 2;

    public function __construct(public readonly string $attachmentId) {}

    public function handle(AttachmentService $files, EncryptedStorage $encrypted): void
    {
        if (! function_exists('imagecreatefromstring')) {
            return;
        }

        $attachment = Attachment::query()->whereKey($this->attachmentId)->where('status', 'ready')->first();

        if ($attachment === null || $attachment->thumbnail_path !== null) {
            return;
        }

        $source = @imagecreatefromstring($files->contents($attachment));

        if ($source === false) {
            return;
        }

        $max = (int) config('access.storage.thumbnail_px', 320);
        [$w, $h] = [imagesx($source), imagesy($source)];
        $scale = min(1, $max / max($w, $h));
        $thumb = imagescale($source, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        ob_start();
        imagejpeg($thumb, null, 80);
        $jpeg = (string) ob_get_clean();

        $path = preg_replace('#/[^/]+$#', '/thumbs/'.pathinfo($attachment->path, PATHINFO_FILENAME).'.jpg', $attachment->path);

        if ($attachment->is_encrypted) {
            $encrypted->put($path, $jpeg);
        } else {
            Storage::disk($attachment->disk)->put($path, $jpeg, ['visibility' => 'private']);
        }

        $attachment->forceFill(['thumbnail_path' => $path])->save();
    }
}
