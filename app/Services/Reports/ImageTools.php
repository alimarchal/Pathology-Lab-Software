<?php

namespace App\Services\Reports;

/** GD helpers: normalise uploaded pictures (strips metadata/active content) and shrink them for embedding. */
final class ImageTools
{
    /** @return array{0: string, 1: string}|null [bytes, mime] re-encoded PNG/JPEG within the limits, or null when the bytes are not a usable image */
    public static function normalise(string $bytes, int $maxWidth, int $maxHeight): ?array
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        // decompression-bomb guard: refuse absurd pixel counts before GD allocates the bitmap
        if ($info[0] * $info[1] > 40_000_000) {
            return null;
        }

        $src = @imagecreatefromstring($bytes);

        if ($src === false) {
            return null;
        }

        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min(1, $maxWidth / $w, $maxHeight / $h);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        $png = $info[2] !== IMAGETYPE_JPEG;

        if ($png) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        } else {
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        $png ? imagepng($dst, null, 6) : imagejpeg($dst, null, 85);
        $out = (string) ob_get_clean();

        return [$out, $png ? 'image/png' : 'image/jpeg'];
    }

    /** High-contrast greyscale copy of a data-URI picture on a white ground (logo / header / footer images for mono printing); the original when it cannot be read. */
    public static function monoDataUri(?string $uri): ?string
    {
        if ($uri === null || ! preg_match('#^data:image/[a-z+]+;base64,(.+)$#', $uri, $m)) {
            return $uri;
        }

        $src = @imagecreatefromstring((string) base64_decode($m[1]));

        if ($src === false) {
            return $uri;
        }

        [$w, $h] = [imagesx($src), imagesy($src)];
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h); // alpha is composited onto white
        imagefilter($dst, IMG_FILTER_GRAYSCALE);
        imagefilter($dst, IMG_FILTER_CONTRAST, -45);
        ob_start();
        imagepng($dst, null, 6);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public static function dataUri(string $bytes, int $maxWidth, int $maxHeight): ?string
    {
        $norm = self::normalise($bytes, $maxWidth, $maxHeight);

        return $norm === null ? null : 'data:'.$norm[1].';base64,'.base64_encode($norm[0]);
    }
}
