<?php

namespace App\Http\Controllers\Admin;

use App\Models\Party\Referrer;
use App\Models\Party\ReferrerCommissionRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Commission rules of one referrer, read and replaced as a set (the editor works on the whole list). */
class ReferrerRulesController extends AdminController
{
    public function show(string $referrer): JsonResponse
    {
        $ref = Referrer::query()->findOrFail($referrer);

        return $this->ok('ok', ['referrer' => ['id' => $ref->id, 'name' => $ref->name], 'rules' => $this->rules($ref)]);
    }

    public function sync(Request $request, string $referrer): JsonResponse
    {
        $ref = Referrer::query()->findOrFail($referrer);
        $c = $this->companyId();
        $data = $request->validate([
            'rules' => ['present', 'array', 'max:200'],
            'rules.*.id' => ['nullable', 'uuid'],
            'rules.*.scope' => ['required', 'in:all,department,test'],
            'rules.*.department_id' => ['nullable', 'uuid', Rule::exists('departments', 'id')->where('company_id', $c)],
            'rules.*.test_id' => ['nullable', 'uuid', Rule::exists('tests', 'id')->where('company_id', $c)],
            'rules.*.rate_type' => ['required', 'in:percent,fixed'],
            'rules.*.rate' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'rules.*.basis' => ['required', 'in:net,gross'],
            'rules.*.effective_from' => ['nullable', 'date'],
            'rules.*.effective_to' => ['nullable', 'date'],
            'rules.*.is_active' => ['sometimes', 'boolean'],
        ]);

        $errors = [];
        foreach ($data['rules'] as $i => $r) {
            if ($r['scope'] === 'department' && empty($r['department_id'])) {
                $errors["rules.$i.department_id"] = [__('Choose a department.')];
            }
            if ($r['scope'] === 'test' && empty($r['test_id'])) {
                $errors["rules.$i.test_id"] = [__('Choose a test.')];
            }
            if ($r['rate_type'] === 'percent' && (float) $r['rate'] > 100) {
                $errors["rules.$i.rate"] = [__('A percentage cannot exceed 100.')];
            }
            if (! empty($r['effective_to']) && ! empty($r['effective_from']) && $r['effective_to'] < $r['effective_from']) {
                $errors["rules.$i.effective_to"] = [__('The end date is before the start date.')];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($ref, $data) {
            $keep = [];
            foreach ($data['rules'] as $r) {
                $attrs = [
                    'scope' => $r['scope'], 'department_id' => $r['scope'] === 'department' ? $r['department_id'] : null, 'test_id' => $r['scope'] === 'test' ? $r['test_id'] : null,
                    'rate_type' => $r['rate_type'], 'rate' => $r['rate'], 'basis' => $r['basis'], 'effective_from' => $r['effective_from'] ?? now()->toDateString(),
                    'effective_to' => $r['effective_to'] ?? null, 'is_active' => $r['is_active'] ?? true,
                ];
                $row = ! empty($r['id']) ? ReferrerCommissionRule::query()->where('referrer_id', $ref->id)->find($r['id']) : null;
                if ($row) {
                    $row->update($attrs);
                } else {
                    $row = ReferrerCommissionRule::create($attrs + ['referrer_id' => $ref->id]);
                }
                $keep[] = $row->id;
            }
            ReferrerCommissionRule::query()->where('referrer_id', $ref->id)->whereNotIn('id', $keep)->get()->each->delete();
        });

        return $this->ok(__('Commission rules saved.'), ['rules' => $this->rules($ref)]);
    }

    /** @return list<array<string, mixed>> */
    private function rules(Referrer $ref): array
    {
        return ReferrerCommissionRule::query()->where('referrer_id', $ref->id)->with(['department:id,name', 'test:id,name'])->orderBy('scope')->orderBy('effective_from')->get()
            ->map(fn ($r) => ['id' => $r->id, 'scope' => $r->scope, 'department_id' => $r->department_id, 'department' => $r->department?->name, 'test_id' => $r->test_id, 'test' => $r->test?->name,
                'rate_type' => $r->rate_type, 'rate' => (string) $r->rate, 'basis' => $r->basis, 'effective_from' => $r->effective_from?->toDateString(), 'effective_to' => $r->effective_to?->toDateString(), 'is_active' => (bool) $r->is_active])->all();
    }
}
