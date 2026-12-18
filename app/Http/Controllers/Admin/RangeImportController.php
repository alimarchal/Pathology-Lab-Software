<?php

namespace App\Http\Controllers\Admin;

use App\Services\Catalog\RangeCoverage;
use App\Services\Catalog\RangeImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Settings > Catalog > Import reference ranges: coverage figures, the fill-in template, the review export, and the CSV import (dry run, then apply). */
class RangeImportController extends AdminController
{
    public function __construct(private readonly RangeImporter $importer, private readonly RangeCoverage $coverage) {}

    public function page(): Response
    {
        return Inertia::render('Admin/Catalog/RangeImport', ['coverage' => $this->coverage->summary($this->companyId())]);
    }

    public function coverage(): JsonResponse
    {
        return response()->json(['data' => $this->coverage->summary($this->companyId())]);
    }

    /** multipart `file` (CSV). `dry_run=1` previews; without it the whole file is applied in one transaction or not at all. */
    public function import(Request $request): JsonResponse
    {
        $d = $request->validate(['file' => ['required', 'file', 'max:4096', 'mimes:csv,txt'], 'dry_run' => ['sometimes', 'boolean']]);
        $dry = (bool) ($d['dry_run'] ?? true);

        $result = $this->importer->run($this->companyId(), $request->file('file')->getRealPath(), $request->user(), $dry, mb_substr($request->file('file')->getClientOriginalName(), 0, 120));

        if ($result['file_errors'] !== []) {
            return response()->json(['message' => $result['file_errors'][0], 'errors' => ['file' => $result['file_errors']]], 422);
        }

        $message = match (true) {
            $dry => $result['ok'] ? 'Checked: the file is valid. Nothing is saved until you confirm.' : 'Checked: fix the rows marked as errors. Nothing was saved.',
            $result['ok'] => 'Ranges imported.',
            default => 'Nothing was saved: fix the rows marked as errors.',
        };

        // an apply that finds a bad row (the data changed since the check) saves nothing: 422 with the row report in `context` so the screen can show it
        if (! $dry && ! $result['ok']) {
            return response()->json(['message' => $message, 'errors' => ['file' => [$message]], 'context' => $result], 422);
        }

        return response()->json(['message' => $message, 'data' => $result + ['coverage' => $dry ? null : $this->coverage->summary($this->companyId())]]);
    }

    public function template(): StreamedResponse
    {
        return $this->csv('reference-ranges-template-'.now()->format('Ymd').'.csv', $this->coverage->template($this->companyId()));
    }

    public function export(): StreamedResponse
    {
        return $this->csv('reference-ranges-current-'.now()->format('Ymd').'.csv', $this->coverage->export($this->companyId()));
    }

    /** @param iterable<list<string>> $rows */
    private function csv(string $name, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel opens UTF-8 (units such as x10^3/uL, names) correctly
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
