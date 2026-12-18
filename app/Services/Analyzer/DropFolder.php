<?php

namespace App\Services\Analyzer;

use App\Models\Inventory\Instrument;
use Illuminate\Support\Facades\DB;

/**
 * The file-drop folder of one instrument: <drop_root>/<hash(company id)>/<instrument-code>/{inbox,processed,failed}. The path is built from ids
 * and a sanitised code only (never from user-typed paths), so an admin cannot point the watcher at /etc.
 */
final class DropFolder
{
    private const MARKER = '.company-owner';

    private static function code(Instrument $instrument): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $instrument->code)) ?: 'instrument';
    }

    /** Company folder name: a hash of the FULL company id (the old 8-char UUIDv7 prefix was a timestamp, so neighbours collided). */
    private static function companyDir(Instrument $instrument): string
    {
        return substr(hash('sha256', 'drop|'.(string) $instrument->company_id), 0, 24);
    }

    /** The pre-hash location, kept only so existing folders can be moved across. */
    private static function legacyBase(Instrument $instrument): string
    {
        return rtrim((string) config('analyzer.drop_root'), '/').'/'.substr(str_replace('-', '', (string) $instrument->company_id), 0, 8).'/'.self::code($instrument);
    }

    public static function base(Instrument $instrument): string
    {
        $base = rtrim((string) config('analyzer.drop_root'), '/').'/'.self::companyDir($instrument).'/'.self::code($instrument);
        self::adoptLegacy($instrument, $base);

        return $base;
    }

    /**
     * Move an old-style folder to the hashed path, but only when it is provably ours: its marker names this company, or it is unmarked and
     * no other company shares the 8-char prefix. Anything else is left where it is (fail closed).
     */
    private static function adoptLegacy(Instrument $instrument, string $base): void
    {
        $legacy = self::legacyBase($instrument);
        if (is_dir($base) || ! is_dir($legacy) || is_link($legacy)) {
            return;
        }
        $marker = @file_get_contents($legacy.'/'.self::MARKER);
        $mine = $marker !== false
            ? trim($marker) === (string) $instrument->company_id
            : ! DB::table('companies')->where('id', '!=', $instrument->company_id)
                ->whereRaw("replace(id::text, '-', '') like ?", [substr(str_replace('-', '', (string) $instrument->company_id), 0, 8).'%'])->exists();
        if (! $mine) {
            return;
        }
        @mkdir(dirname($base), 0770, true);
        @rename($legacy, $base);
    }

    /** True when the folder is unclaimed (it then gets our marker) or already marked as this company's. A marker for another company fails closed. */
    public static function owned(Instrument $instrument): bool
    {
        $base = self::base($instrument);
        $file = $base.'/'.self::MARKER;
        if (! is_dir($base)) {
            return true;
        }
        if (is_link($file)) {
            return false;
        }
        $found = @file_get_contents($file);
        if ($found === false) {
            return @file_put_contents($file, (string) $instrument->company_id, LOCK_EX) !== false;
        }

        return hash_equals((string) $instrument->company_id, trim($found));
    }

    /** The folder exists and belongs to this instrument's company. */
    public static function usable(Instrument $instrument): bool
    {
        return is_dir(self::inbox($instrument)) && self::owned($instrument);
    }

    public static function inbox(Instrument $instrument): string
    {
        return self::base($instrument).'/inbox';
    }

    public static function ensure(Instrument $instrument): string
    {
        if (! self::owned($instrument)) {
            throw new \RuntimeException('Drop folder belongs to another company.');
        }
        foreach (['inbox', 'processed', 'failed'] as $d) {
            $dir = self::base($instrument).'/'.$d;
            if (! is_dir($dir)) {
                @mkdir($dir, 0770, true);
            }
        }
        self::owned($instrument);

        return self::inbox($instrument);
    }

    /** A referenced picture (HL7 RP / ASTM) is read only from this instrument's inbox and only by bare file name. */
    public static function read(Instrument $instrument, string $name): ?string
    {
        if (! self::owned($instrument)) {
            return null;
        }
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
