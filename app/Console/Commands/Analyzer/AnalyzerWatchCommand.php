<?php

namespace App\Console\Commands\Analyzer;

use App\Services\Analyzer\DropFolder;
use App\Services\Analyzer\FileDropWatcher;
use Illuminate\Console\Command;

class AnalyzerWatchCommand extends Command
{
    protected $signature = 'analyzer:watch {--once : Scan every inbox once and exit} {--interval=5 : Seconds between scans} {--init : Create the inbox/processed/failed folders of file and picture instruments}';

    protected $description = 'File-drop watcher: imports result files (.csv .txt .hl7 .astm) and machine pictures (.png .jpg .bmp) dropped into an instrument inbox.';

    public function handle(FileDropWatcher $watcher): int
    {
        $stop = false;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $sig) {
                pcntl_signal($sig, function () use (&$stop) {
                    $stop = true;
                });
            }
        }

        do {
            foreach ($watcher->instruments((bool) $this->option('init')) as $instrument) {
                $r = $watcher->scan($instrument);
                if ($r['processed'] + $r['failed'] > 0 || $this->option('init')) {
                    $this->line("{$instrument->code}: processed {$r['processed']}, failed {$r['failed']}  ".DropFolder::inbox($instrument));
                }
            }
            if ($this->option('once')) {
                return self::SUCCESS;
            }
            for ($i = 0; $i < max(1, (int) $this->option('interval')) && ! $stop; $i++) {
                sleep(1);
            }
        } while (! $stop);

        return self::SUCCESS;
    }
}
