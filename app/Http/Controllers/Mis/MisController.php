<?php

namespace App\Http\Controllers\Mis;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Mis\MisCatalog;
use App\Services\Mis\MisReportService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** MIS report library: hub, one report screen, JSON data, CSV export. Print uses the screen's A4 print layout. */
class MisController extends Controller
{
    public function __construct(private readonly MisReportService $reports) {}

    public function index(Request $request): Response
    {
        $list = [];

        foreach ($this->reports->available($request->user()) as $key => $d) {
            $list[] = ['key' => $key, 'group' => $d['group'], 'title' => $d['title'], 'money' => $d['perm'] === 'money', 'summary' => $d['summary']];
        }

        return Inertia::render('Mis/Index', ['reports' => $list, 'groups' => MisCatalog::GROUPS]);
    }

    public function show(Request $request, string $key): Response
    {
        $def = $this->definition($request, $key);
        $company = $this->company();

        return Inertia::render('Mis/Report', [
            'report' => ['key' => $key, 'group' => $def['group'], 'title' => $def['title'], 'money' => $def['perm'] === 'money', 'summary' => $def['summary'], 'filters' => $def['filters'], 'columns' => $def['columns']],
            'branches' => DB::table('branches')->where('company_id', $company)->whereIn('id', $this->reports->allowedBranches($request->user(), $company))->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all(),
            'departments' => in_array('department', $def['filters'], true) ? DB::table('departments')->where('company_id', $company)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->all() : [],
            'screen_rows' => MisReportService::SCREEN_ROWS, 'export_rows' => MisReportService::EXPORT_ROWS,
        ]);
    }

    public function data(Request $request, string $key): JsonResponse
    {
        $this->definition($request, $key);
        $company = $this->company();
        $f = $this->reports->filters($request->user(), $company, $this->input($request));
        $res = $this->reports->run($key, $f);

        return response()->json(['data' => $res + ['range' => ['from' => $f['from']->toDateString(), 'to' => $f['to']->toDateString(), 'tz' => $f['tz']], 'generated_at' => now()->toIso8601String()]]);
    }

    public function export(Request $request, string $key, AuditLogger $audit): StreamedResponse
    {
        $def = $this->definition($request, $key);
        $company = $this->company();
        $f = $this->reports->filters($request->user(), $company, $this->input($request));
        $res = $this->reports->run($key, $f, MisReportService::EXPORT_ROWS);
        $name = 'mis-'.$key.'-'.$f['from']->format('Ymd').'-'.$f['to']->format('Ymd').'.csv';

        // money leaves the building: record who exported which report and period
        $audit->custom($company, app(CurrentTenant::class)->branchId(), 'exported', 'mis_report', $company, null, ['report' => $key, 'from' => $f['from']->toDateString(), 'to' => $f['to']->toDateString(), 'rows' => count($res['rows']), 'branches' => $f['all_branches'] ? 'all' : count($f['branches'])]);

        return response()->streamDownload(function () use ($def, $res): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_column($def['columns'], 'label'));

            foreach ($res['rows'] as $row) {
                fputcsv($out, array_map(fn ($c) => $this->cell($row[$c['key']] ?? ''), $def['columns']));
            }

            fputcsv($out, array_map(fn ($c, $i) => $i === 0 ? 'Total' : $this->cell($res['totals'][$c['key']] ?? ''), $def['columns'], array_keys($def['columns'])));

            if ($res['truncated']) {
                fputcsv($out, ['(stopped at '.MisReportService::EXPORT_ROWS.' rows: narrow the period or branch and export again)']);
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Spreadsheet formulas in a cell would run when the file is opened: neutralise them (numbers stay numbers). */
    private function cell(mixed $v): string
    {
        $s = (string) $v;

        return $s !== '' && ! is_numeric($s) && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$s : $s;
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'branch_ids' => ['nullable', 'string', 'max:1000'], 'department_id' => ['nullable', 'uuid'],
            'party' => ['nullable', 'in:all,patient,corporate'], 'overdue' => ['nullable', 'boolean'], 'live' => ['nullable', 'boolean'], 'days' => ['nullable', 'integer', 'between:1,365'],
        ]);
    }

    /** @return array<string, mixed> */
    private function definition(Request $request, string $key): array
    {
        $def = MisCatalog::all()[$key] ?? null;
        abort_if($def === null, 404);
        abort_unless($this->reports->allowed($request->user(), $def), 403);

        return $def;
    }

    private function company(): string
    {
        $id = app(CurrentTenant::class)->companyId();
        abort_if($id === null, 403, 'Enter a company first.');

        return $id;
    }
}
