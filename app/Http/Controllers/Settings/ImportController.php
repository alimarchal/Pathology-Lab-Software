<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Party\Patient;
use App\Services\Lab\LabAudit;
use App\Services\Ops\Import\CsvTable;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\ImportKind;
use App\Services\Ops\Import\ImportService;
use App\Services\Ops\Import\ImportStaging;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** Settings > Import: upload, map columns, preview (first 20 rows with their errors), confirm. Same engine and rules as `php artisan lab:import`. */
class ImportController extends Controller
{
    public function __construct(private readonly ImportService $import, private readonly ImportStaging $staging, private readonly CurrentTenant $tenant, private readonly LabAudit $audit) {}

    public function show(Request $request): InertiaResponse|JsonResponse
    {
        $user = $request->user();
        $kinds = [];
        foreach (array_keys(ImportService::KINDS) as $key) {
            $kind = $this->import->kind($key);
            if (! $user->can($kind->permission())) {
                continue;
            }
            $kinds[] = ['key' => $kind->key(), 'label' => $kind->label(), 'template' => route('settings.import.template', ['kind' => $kind->key()], false),
                'fields' => collect($kind->fields())->map(fn ($d, $f) => ['field' => $f] + $d)->values()->all()];
        }
        abort_if($kinds === [], 403, 'You are not allowed to import data.');

        $props = [
            'kinds' => $kinds,
            'limits' => ['rows' => (int) config('import.web_max_rows'), 'csv_kb' => (int) config('import.web_max_kb'), 'zip_kb' => (int) config('import.web_zip_max_kb')],
            'recent' => DB::table('import_runs')->where('company_id', $this->companyId())->orderByDesc('created_at')->limit(10)->get(['id', 'kind', 'file_name', 'status', 'totals', 'created_at'])
                ->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'file' => $r->file_name, 'status' => $r->status, 'totals' => json_decode((string) $r->totals, true), 'at' => $r->created_at])->all(),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/Import', $props);
    }

    public function template(Request $request, string $kind): Response
    {
        $k = $this->kindFor($request, $kind);
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
        foreach ($k->template() as $row) {
            fputcsv($h, $row, ',', '"', '\\');
        }
        rewind($h);
        $csv = stream_get_contents($h);
        fclose($h);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="pathlab-import-'.$k->key().'-template.csv"', 'Cache-Control' => 'no-store']);
    }

    public function upload(Request $request, string $kind): JsonResponse
    {
        $k = $this->kindFor($request, $kind);
        $request->validate([
            'file' => ['required', 'file', 'max:'.(int) config('import.web_max_kb'), 'mimes:csv,txt'],
            'zip' => ['nullable', 'file', 'max:'.(int) config('import.web_zip_max_kb'), 'mimes:zip'],
        ]);

        try {
            $bytes = (string) file_get_contents($request->file('file')->getRealPath());
            $table = CsvTable::fromString($bytes, (int) config('import.web_max_rows'));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => 'bad_file'], 422);
        }

        $token = $this->staging->put($this->companyId(), $bytes, $request->file('zip')?->getRealPath());

        return response()->json([
            'token' => $token, 'headers' => $table->headers, 'rows' => count($table->rows), 'mapping' => $this->import->autoMap($k, $table->headers),
            'sample' => array_map(fn ($r) => $r['cells'], array_slice($table->rows, 0, 3)), 'needs_zip' => $k->key() === 'legacy_reports',
        ]);
    }

    public function preview(Request $request, string $kind): JsonResponse
    {
        return $this->process($request, $kind, dry: true);
    }

    public function commit(Request $request, string $kind): JsonResponse
    {
        return $this->process($request, $kind, dry: false);
    }

    private function process(Request $request, string $kind, bool $dry): JsonResponse
    {
        $k = $this->kindFor($request, $kind);
        $d = $request->validate(['token' => ['required', 'uuid'], 'mapping' => ['required', 'array'], 'mapping.*' => ['nullable', 'string', 'max:200'], 'go_live_date' => ['nullable', 'date_format:Y-m-d'], 'skip_invalid' => ['sometimes', 'boolean'], 'file_name' => ['nullable', 'string', 'max:255']]);
        $company = $this->companyId();
        $bytes = $this->staging->csv($company, $d['token']);
        if ($bytes === null) {
            return response()->json(['message' => 'The uploaded file expired. Upload it again.', 'reason' => 'expired'], 410);
        }

        $zip = $this->staging->zipToTemp($company, $d['token']);
        try {
            $table = CsvTable::fromString($bytes, (int) config('import.web_max_rows'));
            $mapping = array_filter($d['mapping'], fn ($h) => $h !== null && $h !== '');
            $branch = $this->tenant->branchId() ?? $this->import->companyBranchId($company);
            $ctx = new ImportContext($company, $branch, $request->user(), $dry, ['go_live_date' => $d['go_live_date'] ?? null, 'zip' => $zip]);
            $report = $this->import->run($k, $table, $mapping, $ctx, (bool) ($d['skip_invalid'] ?? false), $d['file_name'] ?? 'upload.csv');
        } finally {
            if ($zip !== null) {
                @unlink($zip);
            }
        }

        if (! $dry && $report['committed']) {
            $this->staging->forget($company, $d['token']);
        }

        return response()->json($report);
    }

    /** Read-only list of the historical reports attached to a patient. */
    public function legacyReports(Request $request, string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $this->audit->viewed($p, ['via' => 'legacy-reports']);

        $rows = DB::table('legacy_reports as l')->join('attachments as a', fn ($j) => $j->on('a.id', '=', 'l.attachment_id')->on('a.company_id', '=', 'l.company_id'))
            ->where('l.company_id', $this->companyId())->where('l.patient_id', $p->id)->whereNull('a.deleted_at')->orderByDesc('l.report_date')
            ->get(['l.id', 'l.title', 'l.source_lab', 'l.report_date', 'l.attachment_id', 'a.original_name', 'a.mime_type', 'a.size_bytes']);

        return response()->json(['data' => $rows, 'note' => 'Historical documents from an earlier system. They are not structured results.']);
    }

    private function kindFor(Request $request, string $kind): ImportKind
    {
        try {
            $k = $this->import->kind($kind);
        } catch (\InvalidArgumentException) {
            abort(404);
        }
        abort_unless($request->user()->can($k->permission()), 403, 'You are not allowed to import this kind of data.');

        return $k;
    }

    private function companyId(): string
    {
        return $this->tenant->companyId() ?? abort(403, 'Choose a company first.');
    }
}
