<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Lab\SampleType;
use App\Services\Lab\LabAudit;
use App\Services\Lab\SampleNumberer;
use App\Support\Lab\SampleNumbering;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Sample numbering: how tubes get their number (auto / manual scan / both), per company with an optional per-branch override. settings.update. */
class SampleNumberingController extends Controller
{
    public function __construct(private SampleNumberer $numbers, private CurrentTenant $tenant, private LabAudit $audit) {}

    public function show(Request $request): Response|JsonResponse
    {
        $branch = $request->query('branch');
        $props = $this->props(is_string($branch) && $branch !== '' ? $branch : null, $request->user()->default_branch_id ?? null);

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/SampleNumbering', $props);
    }

    /** Live preview of a draft: the next numbers, problems and analyzer-length warnings, nothing saved. */
    public function preview(Request $request): JsonResponse
    {
        $d = $this->validated($request);
        $s = $this->settingsFrom($d);
        $check = $this->check($s);

        return response()->json(['data' => ['check' => $check, 'next' => $check['errors'] === [] ? $this->numbers->preview($s, $this->previewBranch($d['branch_id'] ?? null), 3, $this->firstType($s)) : []]]);
    }

    public function update(Request $request): JsonResponse
    {
        $d = $this->validated($request);
        $cid = (string) $this->tenant->companyId();
        $branchId = $d['branch_id'] ?? null;
        $s = $this->settingsFrom($d);
        $check = $this->check($s);

        if ($check['errors'] !== []) {
            return response()->json(['message' => reset($check['errors']), 'errors' => array_map(fn ($m) => [$m], $check['errors'])], 422);
        }

        $old = $this->numbers->stored($cid, $branchId);

        DB::transaction(function () use ($cid, $branchId, $s, $d) {
            $this->numbers->save($cid, $branchId, $s);

            if (isset($d['next_number'])) {
                $this->numbers->setNext($cid, $this->previewBranch($branchId), $s, (int) $d['next_number']);
            }
        });
        $this->audit->custom($cid, $branchId, 'sample_numbering_changed', 'settings', $cid, $old, $s + ['next_number' => $d['next_number'] ?? null, 'scope' => $branchId === null ? 'company' : 'branch']);

        return response()->json(['data' => $this->props($branchId, null), 'message' => 'Saved.']);
    }

    /** Remove a branch's own rule so it follows the company default again. */
    public function destroy(Request $request): JsonResponse
    {
        $branchId = $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $cid = (string) $this->tenant->companyId();
        $this->branch($branchId);
        $old = $this->numbers->stored($cid, $branchId);
        $this->numbers->save($cid, $branchId, null);
        $this->audit->custom($cid, $branchId, 'sample_numbering_override_removed', 'settings', $cid, $old, ['scope' => 'branch']);

        return response()->json(['data' => $this->props($branchId, null)]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'branch_id' => ['nullable', 'uuid'], 'mode' => ['required', Rule::in(SampleNumbering::MODES)], 'format' => ['required', 'string', 'max:60'],
            'reset' => ['required', Rule::in(SampleNumbering::RESETS)], 'start' => ['required', 'integer', 'min:1', 'max:999999999'], 'next_number' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'use_type_prefix' => ['boolean'], 'type_prefixes' => ['nullable', 'array', 'max:200'], 'type_prefixes.*' => ['nullable', 'string', 'max:3'],
        ]);
    }

    /** @param  array<string, mixed>  $d */
    private function settingsFrom(array $d): array
    {
        if (! empty($d['branch_id'])) {
            $this->branch($d['branch_id']);
        }

        $known = SampleType::query()->pluck('id')->flip();

        return SampleNumbering::normalize(['type_prefixes' => array_intersect_key((array) ($d['type_prefixes'] ?? []), $known->all())] + $d);
    }

    /** @param  array<string, mixed>  $s */
    private function check(array $s): array
    {
        return SampleNumbering::check($s, (int) (Branch::query()->max(DB::raw('length(code)')) ?: 6));
    }

    private function branch(string $id): Branch
    {
        return Branch::query()->findOrFail($id);
    }

    private function previewBranch(?string $branchId): string
    {
        return $branchId ?? $this->tenant->branchId() ?? (string) Branch::query()->where('is_active', true)->orderBy('name')->value('id');
    }

    /** @param  array<string, mixed>  $s */
    private function firstType(array $s): ?string
    {
        return $s['use_type_prefix'] ? array_key_first($s['type_prefixes']) : null;
    }

    /** @return array<string, mixed> */
    private function props(?string $branchId, ?string $fallbackBranch): array
    {
        $cid = (string) $this->tenant->companyId();
        $branches = Branch::query()->orderBy('name')->get(['id', 'name', 'code']);
        $overrides = DB::table('settings')->where('company_id', $cid)->where('key', SampleNumberer::KEY)->whereNotNull('branch_id')->pluck('branch_id')->all();

        if ($branchId !== null && ! $branches->contains('id', $branchId)) {
            $branchId = null;
        }

        $s = $branchId !== null ? ($this->numbers->stored($cid, $branchId) ?? $this->numbers->settings($cid, null)) : $this->numbers->settings($cid, null);
        $check = $this->check($s);
        $pb = $this->previewBranch($branchId);

        return [
            'scope' => $branchId, 'settings' => $s, 'has_override' => $branchId !== null && in_array($branchId, $overrides, true),
            'branches' => $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'code' => $b->code, 'override' => in_array($b->id, $overrides, true)])->all(),
            'sample_types' => SampleType::query()->orderBy('name')->get(['id', 'code', 'name'])->all(),
            'preview' => ['next' => $check['errors'] === [] ? $this->numbers->preview($s, $pb, 3, $this->firstType($s)) : [], 'check' => $check],
            'limits' => ['max_length' => SampleNumbering::maxLength(), 'analyzer_limit' => SampleNumbering::analyzerLimit()],
        ];
    }
}
