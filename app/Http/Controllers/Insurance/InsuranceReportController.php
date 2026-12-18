<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Services\Insurance\InsuranceReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Response;

class InsuranceReportController extends LabController
{
    public const REPORTS = ['status', 'rejections', 'aging', 'turnaround', 'outstanding'];

    public function __construct(private readonly InsuranceReports $reports) {}

    public function index(Request $request): Response|JsonResponse
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'insurer_id' => ['nullable', 'uuid'], 'as_of' => ['nullable', 'date']]);

        return $this->page($request, 'Insurance/Reports/Index', ['filters' => $f] + $this->data($f));
    }

    /** CSV of one report (Excel opens it directly). */
    public function csv(Request $request, string $report): HttpResponse
    {
        abort_unless(in_array($report, self::REPORTS, true), 404);
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'insurer_id' => ['nullable', 'uuid'], 'as_of' => ['nullable', 'date']]);
        $d = $this->data($f);

        [$headers, $rows] = match ($report) {
            'status' => [['Status', 'Claims', 'Billed', 'Outstanding'], array_map(fn ($k, $v) => [$k, $v['count'], $v['billed'], $v['outstanding']], array_keys($d['status']), $d['status'])],
            'rejections' => [['Code', 'Reason', 'Category', 'Lines', 'Amount'], array_map(fn ($r) => array_values($r), $d['rejections'])],
            'aging' => [['Insurer', ...InsuranceReports::BUCKETS, 'Total', 'Claims'], array_map(fn ($r) => [$r['insurer'], ...array_values($r['buckets']), $r['total'], $r['claims']], $d['aging'])],
            'turnaround' => [['Insurer', 'Decided', 'Avg days to decision', 'Paid', 'Avg days to payment'], array_map(fn ($r) => array_values($r), $d['turnaround'])],
            'outstanding' => [['Insurer', 'Claims', 'Billed', 'Paid', 'Written off', 'Outstanding'], array_map(fn ($r) => array_values($r), $d['outstanding'])],
        };

        return response($this->reports->csv($headers, $rows), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"insurance-{$report}.csv\""]);
    }

    /** @param  array<string, mixed>  $f @return array<string, mixed> */
    private function data(array $f): array
    {
        return [
            'status' => $this->reports->byStatus($f['from'] ?? null, $f['to'] ?? null, $f['insurer_id'] ?? null), 'rejections' => $this->reports->rejectionReasons($f['from'] ?? null, $f['to'] ?? null, $f['insurer_id'] ?? null),
            'aging' => $this->reports->aging($f['as_of'] ?? null, $f['insurer_id'] ?? null), 'turnaround' => $this->reports->turnaround(), 'outstanding' => $this->reports->outstandingByInsurer(),
        ];
    }
}
