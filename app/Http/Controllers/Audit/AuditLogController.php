<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogQuery;
use App\Services\Audit\AuditMasker;
use App\Services\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Audit-log viewer (permission audit.view): filter, keyset paging, masked before/after diff, CSV export. Strictly one company:
 * a company user sees their own company, a platform admin the company they entered (audited). Read-only; the table itself is append-only.
 */
class AuditLogController extends Controller
{
    private const EXPORT_MAX = 50000;

    public function __construct(private readonly AuditLogQuery $query) {}

    public function page(Request $request): Response
    {
        return Inertia::render('Audit/Index', ['events' => AuditLogQuery::EVENTS, 'export_max' => self::EXPORT_MAX]);
    }

    /** Filter options: people, branches, entity types. Small, cached types. */
    public function lookups(Request $request): JsonResponse
    {
        $company = $this->company();
        $branches = $this->branches($request);

        return response()->json(['data' => [
            'users' => DB::table('users')->where('company_id', $company)->where('account_type', 'staff')->orderBy('name')->limit(500)->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all(),
            'branches' => $branches,
            'types' => array_map(fn (string $t) => ['value' => $t, 'label' => AuditLogQuery::shortType($t)], $this->query->types($company)),
            'events' => AuditLogQuery::EVENTS,
        ]]);
    }

    public function data(Request $request): JsonResponse
    {
        $company = $this->company();
        $f = $this->filters($request);
        $page = $this->query->page($request->user(), $company, $f, $request->query('cursor'));
        $window = $this->query->window($company, $f);

        return response()->json([
            'data' => $this->shape($company, $page['rows']),
            'next_cursor' => $page['next'],
            'range' => ['from' => $window['from']->toIso8601String(), 'to' => $window['to']->toIso8601String(), 'tz' => $window['tz']],
        ]);
    }

    /** One entry with a masked field-by-field difference. */
    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->query->find($request->user(), $this->company(), $id);
        abort_if($row === null, 404);

        $old = $this->json($row->old_values);
        $new = $this->json($row->new_values);
        $shaped = $this->shape($row->company_id, [$row])[0];

        return response()->json(['data' => $shaped + ['diff' => AuditMasker::diff($old, $new)]]);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $company = $this->company();
        $user = $request->user();
        $f = $this->filters($request);
        $window = $this->query->window($company, $f);
        $name = 'audit-log-'.$window['from']->format('Ymd').'-'.$window['to']->format('Ymd').'.csv';

        // the export itself is evidence: who exported which period
        $audit->custom($company, app(CurrentTenant::class)->branchId(), 'exported', 'audit_logs', $company, null, ['from' => $window['from']->toDateString(), 'to' => $window['to']->toDateString(), 'filters' => array_filter($f, fn ($v) => $v !== null && $v !== '' && ! in_array($v, [$window['from']->toDateString(), $window['to']->toDateString()], true))]);

        return response()->streamDownload(function () use ($user, $company, $f): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens Urdu names correctly
            fputcsv($out, ['Time (UTC)', 'Event', 'Action', 'User', 'Branch', 'Entity type', 'Entity id', 'IP', 'Request id', 'Changed fields (masked)']);
            $cursor = null;
            $written = 0;

            do {
                $page = $this->query->page($user, $company, $f, $cursor, 1000);

                foreach ($this->shape($company, $page['rows'], 25) as $r) {
                    fputcsv($out, array_map([$this, 'cell'], [$r['at'], $r['event'], $r['action'], $r['user_name'] ?? '', $r['branch_name'] ?? '', $r['type_label'], $r['entity_id'], $r['ip'] ?? '', $r['request_id'] ?? '', implode('; ', $r['fields'])]));
                    $written++;
                }

                $cursor = $page['next'];
            } while ($cursor !== null && $written < self::EXPORT_MAX);

            if ($cursor !== null) {
                fputcsv($out, ['(export stopped at '.self::EXPORT_MAX.' rows: narrow the period or filters and export again)']);
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Spreadsheet formulas in a cell would run when the file is opened: neutralise them. */
    private function cell(mixed $v): string
    {
        $s = (string) $v;

        return $s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$s : $s;
    }

    /** @return array<string, ?string> */
    private function filters(Request $request): array
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'user_id' => ['nullable', 'uuid'], 'branch_id' => ['nullable', 'uuid'],
            'type' => ['nullable', 'string', 'max:100'], 'event' => ['nullable', 'in:'.implode(',', AuditLogQuery::EVENTS)], 'q' => ['nullable', 'string', 'max:40'], 'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        unset($v['cursor']);

        return $v;
    }

    private function company(): string
    {
        $id = app(CurrentTenant::class)->companyId();
        abort_if($id === null, 403, 'Enter a company first.');

        return $id;
    }

    /** @return list<array{id: string, name: string}> */
    private function branches(Request $request): array
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds($request->user());

        return DB::table('branches')->where('company_id', $this->company())->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all();
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function shape(string $company, array $rows, int $maxFields = 4): array
    {
        $userIds = array_values(array_unique(array_filter(array_merge(array_column($rows, 'user_id'), array_column($rows, 'platform_user_id')))));
        $branchIds = array_values(array_unique(array_filter(array_column($rows, 'branch_id'))));
        $users = $userIds === [] ? collect() : DB::table('users')->forCompany()->whereIn('id', $userIds)->pluck('name', 'id');
        $branches = $branchIds === [] ? collect() : DB::table('branches')->where('company_id', $company)->whereIn('id', $branchIds)->pluck('name', 'id');

        return array_map(function ($r) use ($users, $branches, $maxFields) {
            $fields = array_slice(array_column(AuditMasker::diff($this->json($r->old_values), $this->json($r->new_values)), 'field'), 0, $maxFields);

            return [
                'id' => $r->id,
                'at' => CarbonImmutable::parse((string) $r->created_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'event' => $r->event,
                'action' => AuditLogQuery::label($r->event, $this->json($r->new_values)),
                'user_id' => $r->user_id ?? $r->platform_user_id,
                'user_name' => $users[$r->user_id ?? $r->platform_user_id] ?? null,
                'by_platform' => $r->platform_user_id !== null,
                'branch_id' => $r->branch_id,
                'branch_name' => $branches[$r->branch_id] ?? null,
                'type' => $r->auditable_type,
                'type_label' => AuditLogQuery::shortType($r->auditable_type),
                'entity_id' => $r->auditable_id,
                'ip' => $r->ip_address,
                'request_id' => $r->request_id,
                'fields' => $fields,
                'has_changes' => $r->old_values !== null || $r->new_values !== null,
            ];
        }, $rows);
    }

    /** @return array<string, mixed>|null */
    private function json(mixed $v): ?array
    {
        if ($v === null) {
            return null;
        }

        $d = is_string($v) ? json_decode($v, true) : $v;

        return is_array($d) ? $d : null;
    }
}
