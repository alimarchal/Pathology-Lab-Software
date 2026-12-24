<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Billing\DiscountPolicy;
use App\Models\Platform\Setting;
use App\Services\Lab\DiscountTypes;
use App\Services\Lab\LabAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Discounts: the lab's kinds of discount with their ceilings, and how much each role gives without approval. */
class DiscountSettingsController extends Controller
{
    public function __construct(private readonly CurrentTenant $tenant, private readonly DiscountTypes $types, private readonly LabAudit $audit) {}

    public function show(Request $request): Response|JsonResponse
    {
        return $request->expectsJson() ? response()->json($this->props()) : Inertia::render('Settings/Discounts', $this->props());
    }

    public function update(Request $request): JsonResponse
    {
        $d = $request->validate([
            'types' => ['sometimes', 'array', 'max:20'], 'types.*.key' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/', 'distinct'],
            'types.*.name' => ['required', 'string', 'min:2', 'max:80'], 'types.*.name_ur' => ['nullable', 'string', 'max:80'], 'types.*.mode' => ['required', 'in:percent,amount'],
            'types.*.value' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'types.*.max_percent' => ['required', 'numeric', 'gt:0', 'max:100'], 'types.*.active' => ['required', 'boolean'],
            'limits' => ['sometimes', 'array'], 'limits.*.role' => ['required', 'string', 'max:100'], 'limits.*.max_percent' => ['required', 'numeric', 'between:0,100'], 'limits.*.max_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        foreach ($d['types'] ?? [] as $i => $t) {
            if ($t['mode'] === 'percent' && (float) $t['value'] > (float) $t['max_percent']) {
                return response()->json(['message' => 'The usual discount is above the limit of its type.', 'errors' => ["types.{$i}.value" => ['Above the limit.']]], 422);
            }
        }

        $cid = (string) $this->tenant->companyId();
        $old = $this->props();
        $this->tenant->runAs($cid, null, fn () => DB::transaction(function () use ($d) {   // company-wide, whatever branch the person is working in
            if (isset($d['types'])) {
                Setting::put('billing', DiscountTypes::KEY, array_map(fn ($t) => [
                    'key' => ($t['key'] ?? null) ?: 't-'.Str::lower(Str::random(8)), 'name' => trim($t['name']), 'name_ur' => trim((string) ($t['name_ur'] ?? '')), 'mode' => $t['mode'],
                    'value' => (float) $t['value'], 'max_percent' => (float) $t['max_percent'], 'active' => (bool) $t['active'],
                ], array_values($d['types'])));
            }
            $known = array_column($this->roles(), 'approves', 'role');
            foreach ($d['limits'] ?? [] as $l) {
                if (($known[$l['role']] ?? true) === false) {   // only roles that give discounts and do not approve them have a limit
                    // one limit per role for the whole lab: a leftover row of a single branch would silently win over what is set here
                    DiscountPolicy::query()->whereNotNull('branch_id')->where('scope_type', 'role')->whereRaw('lower(scope_name) = ?', [mb_strtolower($l['role'])])->get()->each->delete();
                    DiscountPolicy::query()->updateOrCreate(
                        ['branch_id' => null, 'scope_type' => 'role', 'scope_name' => $l['role']],
                        ['max_percent' => $l['max_percent'], 'max_amount' => $l['max_amount'] ?? null, 'is_active' => true],
                    );
                }
            }
        }));
        $new = $this->props();
        $this->audit->custom($cid, null, 'discount_settings_changed', 'settings', $cid, $old, $new);

        return response()->json(['data' => $new]);
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        return $this->tenant->runAs((string) $this->tenant->companyId(), null, fn () => ['types' => $this->types->all(), 'limits' => $this->roles()]);
    }

    /** Roles of this lab that may give discounts. @return list<array{role: string, approves: bool, max_percent: float, max_amount: ?float}> */
    private function roles(): array
    {
        // the lab-wide limit, or the one of a branch while there is no other: never show 0 when somebody can give more
        $policies = DiscountPolicy::query()->where('scope_type', 'role')->where('is_active', true)->orderByRaw('branch_id IS NULL')->orderBy('max_percent')->get()->keyBy(fn ($p) => mb_strtolower($p->scope_name));
        $has = fn (string $perm) => DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->whereColumn('rp.role_id', 'roles.id')->where('p.name', $perm);

        return DB::table('roles')->forCompany()->whereExists($has('discounts.apply'))->orderBy('name')->select('name')->selectRaw('EXISTS ('.$has('discounts.approve')->selectRaw('1')->toRawSql().') AS approves')->get()
            ->map(fn ($r) => ['role' => $r->name, 'approves' => (bool) $r->approves, 'max_percent' => (float) ($policies[mb_strtolower($r->name)]->max_percent ?? 0), 'max_amount' => isset($policies[mb_strtolower($r->name)]->max_amount) ? (float) $policies[mb_strtolower($r->name)]->max_amount : null])->all();
    }
}
