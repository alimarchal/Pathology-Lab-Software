<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportDesigns;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/** Draws the pictures of Settings > Report design > Templates: every template with an invented lab. Needs `pdftoppm` (poppler). Run after changing a template. */
class ReportDesignsCommand extends Command
{
    protected $signature = 'lab:reports:designs {--out= : folder for the pictures (default public/images/report-designs)}';

    protected $description = 'Draw the preview pictures of the report templates';

    public function handle(ReportRenderer $renderer): int
    {
        $out = (string) ($this->option('out') ?: public_path('images/report-designs'));
        is_dir($out) || mkdir($out, 0755, true);

        foreach (array_keys(ReportDesigns::ALL) as $id) {
            $pdf = $renderer->render(SampleReports::make('lipid', ['verify_url' => 'https://lab.example/v/sample-sample-sample-sample-sample']), SampleReports::fullStyle(['design' => $id]))['pdf'];
            (new Process(['pdftoppm', '-r', '72', '-f', '1', '-singlefile', '-png', '-', "{$out}/{$id}"], input: $pdf))->mustRun();
            $this->line($id);
        }

        return self::SUCCESS;
    }
}
