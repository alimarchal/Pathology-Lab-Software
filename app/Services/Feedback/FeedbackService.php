<?php

namespace App\Services\Feedback;

use App\Models\Order\Order;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Patient feedback: one short request per order (rating 1-5 + optional comment) reached by a link that needs no login.
 *
 * The link token is `<request id>.<HMAC of the id with the app key>`: it cannot be guessed or forged, and staff can show the same link again (receipt,
 * message) without the secret being stored. Only sha256(token) is stored. A response carries no patient reference; staff screens show rating, comment,
 * branch and date only. One response per token (unique index), the link expires, and the whole feature is OFF until a lab turns it on.
 */
class FeedbackService
{
    public const KEY_ENABLED = 'feedback.enabled';

    public const KEY_DAYS = 'feedback.expiry_days';

    public const DEFAULT_DAYS = 14;

    public function enabled(string $companyId): bool
    {
        return $this->setting($companyId, self::KEY_ENABLED) === true;
    }

    public function expiryDays(string $companyId): int
    {
        $v = $this->setting($companyId, self::KEY_DAYS);

        return is_int($v) && $v >= 1 && $v <= 90 ? $v : self::DEFAULT_DAYS;
    }

    public function configure(string $companyId, bool $enabled, int $days): void
    {
        $this->put($companyId, self::KEY_ENABLED, $enabled);
        $this->put($companyId, self::KEY_DAYS, max(1, min(90, $days)));
    }

    /** The request of this order (created on first ask); null while the feature is off. @return array{id: string, url: string, expires_at: string, answered: bool}|null */
    public function linkFor(Order $order, string $channel = 'link', ?string $reportId = null, ?string $by = null): ?array
    {
        $cid = (string) $order->company_id;

        if (! $this->enabled($cid)) {
            return null;
        }

        $row = DB::table('feedback_requests')->where('company_id', $cid)->where('order_id', $order->getKey())->first();

        if ($row === null) {
            $id = (string) Str::uuid7();
            DB::table('feedback_requests')->insert([
                'id' => $id, 'company_id' => $cid, 'branch_id' => $order->branch_id, 'order_id' => $order->getKey(), 'report_id' => $reportId,
                'token_hash' => hash('sha256', $this->token($id)), 'channel' => $channel, 'expires_at' => now()->addDays($this->expiryDays($cid)),
                'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = DB::table('feedback_requests')->forCompany()->where('id', $id)->first();
        }

        return ['id' => $row->id, 'url' => url('/feedback/'.$this->token($row->id)), 'expires_at' => CarbonImmutable::parse($row->expires_at)->toIso8601String(), 'answered' => $row->answered_at !== null];
    }

    public function token(string $requestId): string
    {
        return $requestId.'.'.substr(hash_hmac('sha256', 'feedback:'.$requestId, (string) config('app.key')), 0, 40);
    }

    /**
     * Resolve a link to its request. 'invalid' (malformed, forged or unknown), 'expired', 'answered' or 'open'.
     *
     * @return array{state: string, request: ?object}
     */
    public function resolve(string $token): array
    {
        if (! preg_match('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.([0-9a-f]{40})$/', $token, $m) || ! hash_equals($this->token($m[1]), $token)) {
            return ['state' => 'invalid', 'request' => null];
        }

        $row = app(CurrentTenant::class)->withoutTenancy(fn () => DB::table('feedback_requests as f')->join('companies as c', 'c.id', '=', 'f.company_id')
            ->where('f.id', $m[1])->first(['f.*', 'c.name as lab_name']));

        if ($row === null || ! $this->enabled($row->company_id)) {
            return ['state' => 'invalid', 'request' => null];
        }

        return ['state' => match (true) {
            $row->answered_at !== null => 'answered',
            CarbonImmutable::parse($row->expires_at)->isPast() => 'expired',
            default => 'open',
        }, 'request' => $row];
    }

    /** Store the answer. Returns false when the link was already used or expired (nothing is stored then). */
    public function submit(string $token, int $rating, ?string $comment): bool
    {
        $r = $this->resolve($token);

        if ($r['state'] !== 'open') {
            return false;
        }

        $comment = $comment === null ? null : trim(strip_tags($comment));
        $comment = $comment === null || $comment === '' ? null : mb_substr($comment, 0, 1000);

        return app(CurrentTenant::class)->withoutTenancy(fn () => DB::transaction(function () use ($r, $rating, $comment): bool {
            $req = DB::table('feedback_requests')->where('id', $r['request']->id)->lockForUpdate()->first();

            if ($req->answered_at !== null || CarbonImmutable::parse($req->expires_at)->isPast()) {
                return false;
            }

            DB::table('feedback_responses')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $req->company_id, 'branch_id' => $req->branch_id, 'request_id' => $req->id,
                'rating' => max(1, min(5, $rating)), 'comment' => $comment, 'created_at' => now(),
            ]);
            DB::table('feedback_requests')->forCompany()->where('id', $req->id)->update(['answered_at' => now(), 'updated_at' => now()]);

            return true;
        }));
    }

    /**
     * Dashboard numbers for one company (optionally one branch): average, count, response rate, 8-week trend and the latest low scores (<= 2).
     *
     * @return array<string, mixed>
     */
    public function summary(string $companyId, string|array|null $branchId = null, int $days = 90): array
    {
        $from = now()->subDays($days);
        $branchIds = $branchId === null ? null : (array) $branchId; // one branch, a list of branches (empty = none), or null = every branch
        $base = fn () => DB::table('feedback_responses as r')->where('r.company_id', $companyId)->when($branchIds !== null, fn ($q) => $q->whereIn('r.branch_id', $branchIds))->where('r.created_at', '>=', $from);
        $agg = $base()->selectRaw('count(*) AS n, round(avg(rating)::numeric, 2) AS avg')->first();
        $asked = DB::table('feedback_requests')->where('company_id', $companyId)->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))->where('created_at', '>=', $from)->count();
        $weeks = $base()->selectRaw("date_trunc('week', r.created_at) AS wk, count(*) AS n, round(avg(rating)::numeric, 2) AS avg")->groupBy('wk')->orderBy('wk')->get()
            ->map(fn ($w) => ['week' => CarbonImmutable::parse($w->wk)->toDateString(), 'n' => (int) $w->n, 'avg' => (float) $w->avg])->all();
        $dist = $base()->selectRaw('rating, count(*) AS n')->groupBy('rating')->pluck('n', 'rating')->all();
        $low = $base()->leftJoin('branches as b', fn ($j) => $j->on('b.company_id', '=', 'r.company_id')->on('b.id', '=', 'r.branch_id'))
            ->where('r.rating', '<=', 2)->orderByDesc('r.created_at')->limit(20)->get(['r.rating', 'r.comment', 'r.created_at', 'b.name as branch'])
            ->map(fn ($x) => ['rating' => (int) $x->rating, 'comment' => $x->comment, 'at' => CarbonImmutable::parse($x->created_at)->toIso8601String(), 'branch' => $x->branch])->all();

        return [
            'days' => $days, 'responses' => (int) $agg->n, 'average' => $agg->avg === null ? null : (float) $agg->avg, 'asked' => $asked,
            'response_rate' => $asked === 0 ? null : round(100 * (int) $agg->n / $asked, 1),
            'distribution' => array_map(fn ($s) => (int) ($dist[$s] ?? 0), [1, 2, 3, 4, 5]), 'weeks' => $weeks, 'low' => $low,
        ];
    }

    private function setting(string $companyId, string $key): mixed
    {
        $v = DB::table('settings')->where('company_id', $companyId)->whereNull('branch_id')->where('key', $key)->value('value');

        return $v === null ? null : json_decode((string) $v, true);
    }

    private function put(string $companyId, string $key, mixed $value): void
    {
        $scope = DB::table('settings')->where('company_id', $companyId)->whereNull('branch_id')->where('key', $key);

        if ($scope->exists()) {
            $scope->update(['value' => json_encode($value), 'updated_at' => now()]);

            return;
        }

        if (! is_bool($value) && ! is_int($value)) {
            throw new DomainException('Unsupported setting value.');
        }

        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $companyId, 'branch_id' => null, 'group' => 'feedback', 'key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }
}
