<?php

namespace App\Services\Insurance;

use App\Exceptions\LabRuleViolation;
use App\Models\Insurance\Preauthorization;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Pre-authorisation: asking the insurer's permission before the tests are done, and remembering its answer (code, amount, validity). */
class PreauthService
{
    public function __construct(private readonly NumberSequenceService $numbers, private readonly CoverageService $coverages, private readonly PanelPricing $pricing, private readonly CurrentTenant $tenant) {}

    /**
     * @param  array{patient_coverage_id: string, items: list<array{type: string, id: string}>, estimated_amount?: float|int|string|null, notes?: ?string}  $d
     */
    public function request(array $d, User $by): Preauthorization
    {
        $branch = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch first.', 'branch_required', 409);
        $company = (string) $this->tenant->companyId();

        return DB::transaction(function () use ($d, $by, $branch, $company) {
            $ctx = $this->coverages->load($d['patient_coverage_id']) ?? throw new LabRuleViolation('This coverage was not found.', 'coverage_not_found', 404);
            $today = now()->toDateString();
            $this->coverages->assertUsable($ctx, $today);

            $tests = collect($d['items'])->where('type', 'test')->pluck('id')->all();
            $packages = collect($d['items'])->where('type', 'package')->pluck('id')->all();
            $names = DB::table('tests')->where('company_id', $company)->whereIn('id', $tests ?: [null])->pluck('name', 'id')->all() + [];
            $pnames = DB::table('packages')->where('company_id', $company)->whereIn('id', $packages ?: [null])->pluck('name', 'id')->all();
            if (count($names) !== count($tests) || count($pnames) !== count($packages)) {
                throw new LabRuleViolation('A requested test or package does not exist.', 'unknown_test', 422);
            }
            if ($d['items'] === []) {
                throw new LabRuleViolation('Choose at least one test.', 'preauth_items', 422);
            }

            // the quote per line: the panel's contract price (standard price when the panel has none)
            $std = DB::table('price_list_items as pi')->join('price_lists as pl', fn ($j) => $j->on('pl.id', '=', 'pi.price_list_id')->on('pl.company_id', '=', 'pi.company_id'))
                ->where('pi.company_id', $company)->where('pl.is_default', true)->get(['pi.test_id', 'pi.package_id', 'pi.price']);
            $lines = [];
            foreach ($d['items'] as $it) {
                $row = $std->first(fn ($r) => ($it['type'] === 'test' ? $r->test_id : $r->package_id) === $it['id']);
                $lines[] = ['type' => $it['type'], 'id' => $it['id'], 'price_cents' => $row ? Money::cents($row->price) : 0];
            }
            $prices = $this->pricing->contractPrices($ctx, $lines)['prices'];

            $p = new Preauthorization([
                'preauth_no' => $this->numbers->next('preauth', null, null, $company), 'patient_coverage_id' => $ctx->coverage_id, 'requested_by' => $by->getKey(), 'requested_at' => now(),
                'estimated_amount' => isset($d['estimated_amount']) ? Money::fmt(Money::cents($d['estimated_amount'])) : Money::fmt(array_sum($prices)), 'notes' => $d['notes'] ?? null,
            ]);
            $p->forceFill(['status' => 'requested', 'branch_id' => $branch])->save();

            DB::table('preauthorization_items')->insert(array_map(fn ($it, $i) => [
                'id' => Str::uuid7()->toString(), 'company_id' => $company, 'preauth_id' => $p->id, 'test_id' => $it['type'] === 'test' ? $it['id'] : null, 'package_id' => $it['type'] === 'package' ? $it['id'] : null,
                'description' => mb_substr($it['type'] === 'test' ? $names[$it['id']] : $pnames[$it['id']], 0, 255), 'quoted_amount' => Money::fmt($prices[$i]), 'decision' => 'pending',
            ], $d['items'], array_keys($d['items'])));

            return $p;
        });
    }

    /**
     * Record the insurer's answer. `items` = [item id => 'approved'|'rejected']; with none, approved decides all, rejected rejects all.
     *
     * @param  array{decision: string, approval_code?: ?string, approved_amount?: float|int|string|null, valid_until?: ?string, items?: array<string, string>, note?: ?string, insurer_reference?: ?string}  $d
     */
    public function decide(string $id, array $d, User $by): Preauthorization
    {
        return DB::transaction(function () use ($id, $d, $by) {
            $p = Preauthorization::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'requested') {
                throw new LabRuleViolation("This request is already {$p->status}.", 'preauth_state', 409);
            }
            $decision = $d['decision'];
            $items = DB::table('preauthorization_items')->where('company_id', $p->company_id)->where('preauth_id', $p->id)->lockForUpdate()->get();
            $map = $d['items'] ?? [];

            foreach ($items as $it) {
                $one = $map[$it->id] ?? ($decision === 'rejected' ? 'rejected' : 'approved');
                DB::table('preauthorization_items')->forCompany()->where('id', $it->id)->update(['decision' => $decision === 'rejected' ? 'rejected' : $one]);
            }
            $decided = DB::table('preauthorization_items')->where('company_id', $p->company_id)->where('preauth_id', $p->id)->get();
            $approvedLines = $decided->where('decision', 'approved');
            $status = match (true) {
                $decision === 'rejected' || $approvedLines->isEmpty() => 'rejected',
                $approvedLines->count() < $decided->count() => 'partially_approved',
                default => 'approved',
            };

            $attrs = ['decided_by' => $by->getKey(), 'decided_at' => now(), 'decision_note' => isset($d['note']) ? mb_substr($d['note'], 0, 500) : null, 'insurer_reference' => $d['insurer_reference'] ?? null];
            if ($status !== 'rejected') {
                $code = trim((string) ($d['approval_code'] ?? ''));
                if ($code === '') {
                    throw new LabRuleViolation('Enter the approval code the insurer gave.', 'approval_code_required', 422);
                }
                $amount = isset($d['approved_amount']) ? Money::cents($d['approved_amount']) : Money::cents($approvedLines->sum('quoted_amount'));
                $window = (int) (app(InsuranceSettings::class)->show()['preauth_validity_days'] ?? 15);
                $until = $d['valid_until'] ?? now()->addDays($window)->toDateString();
                if ($until < now()->toDateString()) {
                    throw new LabRuleViolation('The validity date is in the past.', 'preauth_validity', 422);
                }
                $attrs += ['approval_code' => mb_substr($code, 0, 60), 'approved_amount' => Money::fmt($amount), 'valid_until' => $until];
            }
            $p->forceFill($attrs + ['status' => $status])->save();

            return $p;
        });
    }

    public function cancel(string $id, User $by): Preauthorization
    {
        return DB::transaction(function () use ($id) {
            $p = Preauthorization::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['requested', 'approved', 'partially_approved'], true)) {
                throw new LabRuleViolation("A {$p->status} request cannot be cancelled.", 'preauth_state', 409);
            }
            if (DB::table('order_coverages')->where('company_id', $p->company_id)->where('preauth_id', $p->id)->where('status', 'active')->exists()) {
                throw new LabRuleViolation('An order already uses this pre-authorisation.', 'preauth_in_use', 409);
            }
            $p->forceFill(['status' => 'cancelled'])->save();

            return $p;
        });
    }

    /** Approved requests past their date become `expired` (nothing uses an expired one). Returns how many changed. */
    public function expireDue(?string $companyId = null): int
    {
        $companyId ??= (string) $this->tenant->companyId();

        return DB::table('preauthorizations')->where('company_id', $companyId)->whereIn('status', ['approved', 'partially_approved'])->where('valid_until', '<', now()->toDateString())
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }
}
