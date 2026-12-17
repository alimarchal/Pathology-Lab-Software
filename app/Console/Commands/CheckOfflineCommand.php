<?php

namespace App\Console\Commands;

use App\Support\Offline\ExternalReferenceScanner;
use Illuminate\Console\Command;

/** Fails (exit 1) when views, front-end sources or public assets reference an external host. Run it in CI after the asset build. */
class CheckOfflineCommand extends Command
{
    protected $signature = 'lab:check-offline {--path=* : Extra files/directories to scan (default: resources/views, resources/js, resources/css, public)}';

    protected $description = 'Fail if any view, script, style or public asset loads a CDN / external host (fonts, scripts, icons): the ERP must run fully offline';

    public function handle(ExternalReferenceScanner $scanner): int
    {
        $paths = $this->option('path') ?: [resource_path('views'), resource_path('js'), resource_path('css'), public_path()];
        $hits = $scanner->scan($paths);

        foreach ($hits as $h) {
            $this->error(sprintf('%s:%d  [%s]  %s', str_replace(base_path().'/', '', $h['file']), $h['line'], $h['rule'], $h['snippet']));
        }

        if ($hits !== []) {
            $this->error(count($hits).' external reference(s) found. Bundle the asset locally (see addendum 18).');

            return self::FAILURE;
        }

        $this->info('Offline check passed: no external hosts referenced.');

        return self::SUCCESS;
    }
}
