<?php

namespace App\Services\Audit;

use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads the partitioned audit_logs for the viewer. Always scoped to ONE company (the caller's, or the company a platform admin entered) and always
 * bounded by a date range, so partition pruning and the (company_id, created_at DESC) index do the work. Paging is keyset ((created_at, id) < cursor):
 * no OFFSET and no count(*), so page 5,000 costs the same as page 1 on tens of millions of rows.
 */
class AuditLogQuery
{
    public const PAGE = 50;

    public const MAX_DAYS = 366;

    /** audit_logs.event CHECK list, in the order the UI shows it. */
    public const EVENTS = ['created', 'updated', 'deleted', 'restored', 'voided', 'viewed', 'exported', 'login', 'logout', 'login_failed', 'lockout', 'branch_switch', 'acting_company', 'role_assigned', 'role_revoked', 'permission_assigned', 'permission_revoked', 'custom'];

    public function __construct(private readonly CurrentTenant $tenant) {}

    /**
     * @param  array{from?: ?string, to?: ?string, user_id?: ?string, branch_id?: ?string, type?: ?string, event?: ?string, q?: ?string}  $f
     * @return array{from: CarbonImmutable, to: CarbonImmutable, tz: string}
     */
    public function window(string $companyId, array $f): array
    {
        $tz = (string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: 'UTC');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $to = ! empty($f['to']) ? CarbonImmutable::parse($f['to'], $tz)->endOfDay() : $today->endOfDay();
        $from = ! empty($f['from']) ? CarbonImmutable::parse($f['from'], $tz)->startOfDay() : $to->startOfDay()->subDays(6);

        if ($from->gt($to)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }

        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'Choose a period of at most one year; export is available for longer reviews in parts.']);
        }

        return ['from' => $from, 'to' => $to, 'tz' => $tz];
    }

    /** The base query with every filter applied (no ordering, no cursor). */
    public function base(User $user, string $companyId, array $f): Builder
    {
        $w = $this->window($companyId, $f);
        $q = DB::table('audit_logs as a')->where('a.company_id', $companyId)->where('a.created_at', '>=', $w['from']->utc())->where('a.created_at', '<=', $w['to']->utc());

        // branch users see their own branches only; owners / platform admins (view_all) see the whole company, including company-level rows
        if ($user->company_id !== null && ! $user->can('branches.view_all')) {
            $q->whereIn('a.branch_id', $this->tenant->accessibleBranchIds($user) ?: ['00000000-0000-0000-0000-000000000000']);
        }

        if (! empty($f['user_id'])) {
            $q->where(fn ($w2) => $w2->where('a.user_id', $f['user_id'])->orWhere('a.platform_user_id', $f['user_id']));
        }

        if (! empty($f['branch_id'])) {
            $q->where('a.branch_id', $f['branch_id']);
        }

        if (! empty($f['type'])) {
            $q->where('a.auditable_type', $f['type']);
        }

        if (! empty($f['event'])) {
            $q->where('a.event', $f['event']);
        }

        if (isset($f['q']) && trim((string) $f['q']) !== '') {
            $needle = strtolower(trim((string) $f['q']));

            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $needle)) {
                $q->where('a.auditable_id', $needle);
            } elseif (preg_match('/^[0-9a-f-]{6,35}$/', $needle)) {
                $q->whereRaw('a.auditable_id::text like ?', [str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle).'%']);
            } else {
                throw ValidationException::withMessages(['q' => 'Type the record id (or its first characters, digits 0-9 and letters a-f).']);
            }
        }

        return $q;
    }

    /**
     * One keyset page, newest first.
     *
     * @return array{rows: list<object>, next: ?string}
     */
    public function page(User $user, string $companyId, array $f, ?string $cursor, int $size = self::PAGE): array
    {
        $q = $this->base($user, $companyId, $f);

        if ($cursor !== null && $cursor !== '') {
            [$at, $id] = $this->decode($cursor);
            $q->whereRaw('(a.created_at, a.id) < (?::timestamptz, ?::uuid)', [$at, $id]);
        }

        $rows = $q->orderByDesc('a.created_at')->orderByDesc('a.id')->limit($size + 1)
            ->get(['a.id', 'a.created_at', 'a.branch_id', 'a.user_id', 'a.platform_user_id', 'a.event', 'a.auditable_type', 'a.auditable_id', 'a.ip_address', 'a.request_id', 'a.old_values', 'a.new_values'])->all();

        $next = null;

        if (count($rows) > $size) {
            array_pop($rows);
            $last = end($rows);
            $next = $this->encode((string) $last->created_at, (string) $last->id);
        }

        return ['rows' => $rows, 'next' => $next];
    }

    public function find(User $user, string $companyId, string $id): ?object
    {
        $q = DB::table('audit_logs as a')->where('a.company_id', $companyId)->where('a.id', $id);

        if ($user->company_id !== null && ! $user->can('branches.view_all')) {
            $q->whereIn('a.branch_id', $this->tenant->accessibleBranchIds($user) ?: ['00000000-0000-0000-0000-000000000000']);
        }

        return $q->first();
    }

    /** Distinct entity types of a company through the (company_id, auditable_type, ...) index: a loose index scan, not a table scan. @return list<string> */
    public function types(string $companyId): array
    {
        return Cache::remember('audit-types:'.$companyId, 300, function () use ($companyId): array {
            $rows = DB::select(<<<'SQL'
WITH RECURSIVE t AS (
    (SELECT auditable_type FROM audit_logs WHERE company_id = ? ORDER BY auditable_type LIMIT 1)
    UNION ALL
    SELECT (SELECT auditable_type FROM audit_logs WHERE company_id = ? AND auditable_type > t.auditable_type ORDER BY auditable_type LIMIT 1)
    FROM t WHERE t.auditable_type IS NOT NULL
)
SELECT auditable_type FROM t WHERE auditable_type IS NOT NULL LIMIT 200
SQL, [$companyId, $companyId]);

            return array_map(fn ($r) => (string) $r->auditable_type, $rows);
        });
    }

    /** "App\Models\Party\Patient" -> "Patient". */
    public static function shortType(string $type): string
    {
        return str_contains($type, '\\') ? substr($type, (int) strrpos($type, '\\') + 1) : $type;
    }

    /** What happened, in one line: custom events name their action. */
    public static function label(string $event, mixed $new): string
    {
        if ($event === 'custom' && is_array($new) && isset($new['action']) && is_string($new['action'])) {
            return $new['action'];
        }

        return $event;
    }

    private function encode(string $at, string $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$at, $id], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string} */
    private function decode(string $cursor): array
    {
        $raw = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($raw) || count($raw) !== 2 || ! is_string($raw[0]) || ! is_string($raw[1])
            || ! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}(:?\d{2})?|Z)?$/', $raw[0]) || ! preg_match('/^[0-9a-f-]{36}$/', $raw[1])) {
            throw ValidationException::withMessages(['cursor' => 'This page link is not valid any more. Start again from the first page.']);
        }

        return [$raw[0], $raw[1]];
    }
}
