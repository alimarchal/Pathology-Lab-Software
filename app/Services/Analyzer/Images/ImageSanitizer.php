<?php

namespace App\Services\Analyzer\Images;

/**
 * Everything a machine (or a person dropping a file in a folder) sends as a "picture" is untrusted. Accepted: PNG, JPEG and BMP by MAGIC BYTES
 * (the declared type / file extension is ignored), within the size and pixel caps. The picture is then decoded and re-encoded with GD, which
 * drops EXIF/ICC/text chunks, trailing bytes and polyglot payloads; BMP is converted to PNG. SVG, HTML, GIF, WebP, PDF and anything else are rejected.
 */
final class ImageSanitizer
{
    /** @return array{bytes: string, mime: string, width: int, height: int} */
    public function clean(string $bytes): array
    {
        $max = (int) config('analyzer.image.max_bytes');
        if ($bytes === '' || strlen($bytes) > $max) {
            throw new ImageRejectedException('The picture is empty or larger than '.intdiv($max, 1024).' KB.');
        }

        $type = match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($bytes, 'BM') && strlen($bytes) > 26 => 'bmp',
            default => throw new ImageRejectedException('Only PNG, JPEG and BMP pictures are accepted.'),
        };

        // dimensions are read from the header BEFORE any decoding, so a tiny file that expands to gigabytes never reaches the decoder
        [$w, $h] = $type === 'bmp' ? $this->bmpSize($bytes) : $this->headerSize($bytes);
        $limit = (int) config('analyzer.image.max_px');
        $min = (int) config('analyzer.image.min_px');
        if ($w < $min || $h < $min || $w > $limit || $h > $limit) {
            throw new ImageRejectedException("The picture must be between {$min} and {$limit} pixels on each side.");
        }

        $img = @imagecreatefromstring($bytes); // the magic bytes above already limit this to PNG / JPEG / BMP
        if ($img === false) {
            throw new ImageRejectedException('The picture could not be decoded.');
        }

        if ($type === 'jpeg') {
            ob_start();
            imagejpeg($img, null, 90);
            $out = (string) ob_get_clean();
            $mime = 'image/jpeg';
        } else {
            imagesavealpha($img, false);
            ob_start();
            imagepng($img, null, 6);
            $out = (string) ob_get_clean();
            $mime = 'image/png';
        }
        unset($img);

        if ($out === '') {
            throw new ImageRejectedException('The picture could not be re-encoded.');
        }

        return ['bytes' => $out, 'mime' => $mime, 'width' => $w, 'height' => $h];
    }

    /** @return array{0: int, 1: int} */
    private function headerSize(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw new ImageRejectedException('The picture header is not valid.');
        }

        return [(int) $info[0], (int) $info[1]];
    }

    /** @return array{0: int, 1: int} */
    private function bmpSize(string $bytes): array
    {
        $dibSize = unpack('V', substr($bytes, 14, 4))[1] ?? 0;
        if ($dibSize === 12) { // BITMAPCOREHEADER
            $u = unpack('vw/vh', substr($bytes, 18, 4));

            return [(int) $u['w'], (int) $u['h']];
        }
        if ($dibSize < 40) {
            throw new ImageRejectedException('The BMP header is not valid.');
        }
        $u = unpack('lw/lh', substr($bytes, 18, 8));

        return [abs((int) $u['w']), abs((int) $u['h'])];
    }
}
