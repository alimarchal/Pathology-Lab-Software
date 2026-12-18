<?php

namespace App\Services\Analyzer;

use App\Models\Inventory\Instrument;
use App\Models\Result\AnalyzerImage;
use App\Services\Analyzer\Images\AnalyzerImageService;
use App\Services\Analyzer\Images\ImageRejectedException;
use App\Support\Analyzer\AnalyzerMode;
use App\Support\Tenancy\CurrentTenant;
use Throwable;

/**
 * File-drop interface: the analyzer software (or a person) saves result files and pictures into <drop root>/<company>/<instrument>/inbox.
 * Text files (.csv .txt .hl7 .astm) go through the normal ingestion (parser, mode, mapping, idempotency). Pictures (.png .jpg .jpeg .bmp) are named
 * `<sample barcode or order number>[__<kind>].<ext>` (kind: wbc_histogram, rbc_histogram, plt_histogram, scattergram, urine_image, ecg, ultrasound, microscope)
 * and are linked by that barcode. A file is touched only after it has stopped changing; handled files move to processed/, bad ones to failed/ (never deleted).
 */
class FileDropWatcher
{
    private const TEXT = ['csv', 'txt', 'hl7', 'astm', 'dat'];

    private const PICTURE = ['png', 'jpg', 'jpeg', 'bmp'];

    public function __construct(private AnalyzerIngestionService $ingestion, private AnalyzerImageService $images, private CurrentTenant $tenant) {}

    /** @return list<Instrument> instruments whose inbox exists */
    public function instruments(bool $init = false): array
    {
        $list = $this->tenant->withoutTenancy(fn () => Instrument::query()->where('is_active', true)->where('status', 'active')->get());
        $out = [];
        foreach ($list as $i) {
            if ($init && ($i->interface_type === 'file' || $i->image_kind !== null)) {
                if (! DropFolder::owned($i)) {
                    report(new \RuntimeException('Drop folder ownership mismatch for instrument '.$i->id));

                    continue;
                }
                DropFolder::ensure($i);
            }
            if (DropFolder::usable($i)) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /** @return array{processed: int, failed: int, skipped: int} */
    public function scan(Instrument $instrument): array
    {
        $stats = ['processed' => 0, 'failed' => 0, 'skipped' => 0];
        if (AnalyzerMode::effective($instrument) === AnalyzerMode::Off) {
            return $stats; // `off`: the folder is left alone
        }
        if (! DropFolder::usable($instrument)) {
            return $stats; // not ours (marker mismatch) or missing: fail closed
        }
        $dir = DropFolder::inbox($instrument);
        $files = glob($dir.'/*') ?: [];
        sort($files);

        foreach (array_slice($files, 0, 200) as $file) {
            $name = basename($file);
            if (is_link($file) || ! is_file($file) || str_starts_with($name, '.') || time() - (int) filemtime($file) < (int) config('analyzer.drop_stable_seconds')) {
                $stats['skipped']++;

                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (filesize($file) > (int) config('analyzer.drop_max_file_bytes') || ! in_array($ext, [...self::TEXT, ...self::PICTURE], true)) {
                $this->fail($instrument, $file, 'Unsupported or oversized file.');
                $stats['failed']++;

                continue;
            }

            try {
                $bytes = (string) file_get_contents($file);
                $this->tenant->runAs((string) $instrument->company_id, (string) $instrument->branch_id, function () use ($instrument, $bytes, $ext, $name) {
                    if (in_array($ext, self::PICTURE, true)) {
                        [$barcode, $kind] = $this->parseName($name);
                        $this->images->store($instrument, $bytes, $barcode, $kind ?? 'FILE', $kind === null ? null : str_replace('_', ' ', $kind), 'file', null, $kind);
                    } else {
                        $this->ingestion->ingest($instrument, $bytes, $ext === 'csv' ? 'file' : null);
                    }
                });
                DropFolder::archive($instrument, $file, 'processed');
                $stats['processed']++;
            } catch (AnalyzerParseException|ImageRejectedException $e) {
                $this->fail($instrument, $file, $e->getMessage());
                $stats['failed']++;
            } catch (Throwable $e) {
                report($e);
                $this->fail($instrument, $file, 'Internal error: '.get_class($e));
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /** @return array{0: ?string, 1: ?string} barcode, kind */
    public function parseName(string $name): array
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        [$barcode, $kind] = array_pad(explode('__', $base, 2), 2, null);
        $barcode = preg_match('/^[A-Za-z0-9._-]{1,80}$/', (string) $barcode) ? $barcode : null;
        $kind = $kind !== null && in_array(strtolower($kind), AnalyzerImage::KINDS, true) ? strtolower($kind) : null;

        return [$barcode, $kind];
    }

    private function fail(Instrument $instrument, string $file, string $reason): void
    {
        @file_put_contents(DropFolder::base($instrument).'/failed/'.date('Ymd-His').'-'.basename($file).'.reason.txt', $reason."\n");
        DropFolder::archive($instrument, $file, 'failed');
    }
}
