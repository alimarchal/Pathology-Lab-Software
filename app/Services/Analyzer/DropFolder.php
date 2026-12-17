<?php

namespace App\Services\Analyzer;

use App\Models\Inventory\Instrument;

/**
 * The file-drop folder of one instrument: <drop_root>/<company-prefix>/<instrument-code>/{inbox,processed,failed}. The path is built from ids
 * and a sanitised code only (never from user-typed paths), so an admin cannot point the watcher at /etc.
 */
final class DropFolder
{
    public static function base(Instrument $instrument): string
    {
        $code = strtolower((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $instrument->code)) ?: 'instrument';

        return rtrim((string) config('analyzer.drop_root'), '/').'/'.substr(str_replace('-', '', (string) $instrument->company_id), 0, 8).'/'.$code;
    }

    public static function inbox(Instrument $instrument): string
    {
        return self::base($instrument).'/inbox';
    }

    public static function ensure(Instrument $instrument): string
    {
        foreach (['inbox', 'processed', 'failed'] as $d) {
            $dir = self::base($instrument).'/'.$d;
            if (! is_dir($dir)) {
                @mkdir($dir, 0770, true);
            }
        }

        return self::inbox($instrument);
    }

    /** A referenced picture (HL7 RP / ASTM) is read only from this instrument's inbox and only by bare file name. */
    public static function read(Instrument $instrument, string $name): ?string
    {
        $name = basename(str_replace('\\', '/', $name));
        $dir = realpath(self::inbox($instrument));
        $file = $dir === false ? false : realpath($dir.'/'.$name);
        if ($dir === false || $file === false || dirname($file) !== $dir || ! is_file($file) || is_link($dir.'/'.$name) || filesize($file) > (int) config('analyzer.image.max_bytes')) {
            return null;
        }

        $bytes = @file_get_contents($file);
        if ($bytes === false) {
            return null;
        }
        self::archive($instrument, $file, 'processed');

        return $bytes;
    }

    /** Move a handled file out of the inbox (never delete a clinical source file). */
    public static function archive(Instrument $instrument, string $file, string $to): void
    {
        self::ensure($instrument);
        $target = self::base($instrument).'/'.$to.'/'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'-'.basename($file);
        @rename($file, $target);
    }
}
