<?php

namespace App\Services\Ai;

use App\Exceptions\LabRuleViolation;
use App\Jobs\Ai\RunAiAnalysisJob;
use App\Models\Ai\AiAnalysis;
use App\Models\Ai\AiAnalysisRun;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\User;
use App\Services\Ai\Providers\AiRequest;
use App\Services\Lab\LabAudit;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Ai\AiSchemas;
use App\Support\Ai\UrduGuard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Request / review / print / patient-summary use cases. Every request and decision is audited. Never mutates results. */
class AiAnalysisService
{
    public function __construct(
        private AiSettings $settings, private AiPayloadBuilder $builder, private LabAudit $audit, private AiProviderFactory $factory,
        private StructuredRunner $structured, private PromptRepository $prompts,
    ) {}

    /** @return array{analysis: AiAnalysis, created: bool} */
    public function request(Order $order, ?User $user, ?OrderItem $item = null, string $source = 'manual'): array
    {
        $this->assertUsable();

        if ($order->status === 'cancelled') {
            throw new LabRuleViolation('This order is cancelled.', 'order_cancelled', 409);
        }

        if ($item !== null && (string) $item->order_id !== (string) $order->getKey()) {
            throw new LabRuleViolation('That order line belongs to another order.', 'order_item_mismatch', 422);
        }

        $providers = $this->settings->resolveProviders();

        if ($providers === []) {
            throw new LabRuleViolation('No AI model is configured: add a provider key in .env or in the advanced AI settings.', 'no_providers', 422);
        }

        $payload = $this->builder->build($order, $item, $this->settings->allowedDepartments());
        $planned = array_map(fn ($p) => ['provider' => $p['name'], 'model' => $p['model']], $providers);
        $sorted = $planned;
        usort($sorted, fn ($a, $b) => [$a['provider'], $a['model']] <=> [$b['provider'], $b['model']]);
        $inputHash = hash('sha256', implode('|', [$payload->hash, config('ai.prompt_version'), config('ai.schema_version'), json_encode($sorted)]));

        if ($existing = $this->existing($order, $inputHash)) {
            return ['analysis' => $existing, 'created' => false];
        }

        $this->assertWithinLimits();

        try {
            $analysis = DB::transaction(function () use ($order, $item, $user, $source, $payload, $planned, $inputHash): AiAnalysis {
                $a = AiAnalysis::query()->create([
                    'branch_id' => $order->branch_id, 'order_id' => $order->getKey(), 'order_item_id' => $item?->getKey(), 'requested_by' => $user?->getKey(),
                    'source' => $source, 'status' => 'queued', 'prompt_version' => config('ai.prompt_version'), 'schema_version' => config('ai.schema_version'),
                    'payload_hash' => $payload->hash, 'input_hash' => $inputHash,
                    'payload' => ['sent' => $payload->data, 'index' => $payload->index, 'ordered' => $payload->orderedTestCodes, 'specialist' => $payload->specialist],
                    'consent_snapshot' => $this->settings->consentSnapshot(), 'providers' => $planned,
                ]);

                $this->audit->custom((string) $a->company_id, $a->branch_id, 'ai_analysis_requested', $a->getMorphClass(), (string) $a->getKey(), null, [
                    'order_id' => $order->getKey(), 'source' => $source, 'payload_hash' => $payload->hash, 'prompt_version' => $a->prompt_version, 'providers' => $planned,
                ]);

                return $a;
            });
        } catch (UniqueConstraintViolationException) {
            return ['analysis' => $this->existing($order, $inputHash) ?? throw new LabRuleViolation('Analysis already in progress.', 'already_requested', 409), 'created' => false];
        }

        // the automatic job already runs after the response: a second deferral from inside it would never start
        $queue = (string) config('ai.queue', 'deferred');
        RunAiAnalysisJob::dispatch((string) $analysis->getKey())->forTenant((string) $analysis->company_id, $analysis->branch_id)
            ->onConnection($queue === 'deferred' && $source === 'auto' ? 'sync' : $queue)->afterCommit();

        return ['analysis' => $analysis->refresh(), 'created' => true];
    }

    /** The same input again: the stored answer (or the one still being written), so no tokens are spent twice. */
    private function existing(Order $order, string $inputHash): ?AiAnalysis
    {
        // a run cut off by a server restart must not block the button for ever
        AiAnalysis::query()->where('order_id', $order->getKey())->whereIn('status', ['queued', 'running'])->where('created_at', '<', now()->subMinutes(10))
            ->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'The analysis was interrupted. Please try again.']);

        return AiAnalysis::query()->where('order_id', $order->getKey())->where('input_hash', $inputHash)->where('status', '<>', 'failed')
            ->where(fn ($q) => $q->whereNull('review_decision')->orWhere('review_decision', '<>', 'rejected'))->latest('created_at')->first();
    }

    /** Resolved late: the report engine is heavy and only the print switch needs it. */
    private function reports(): ReportLifecycleService
    {
        return app(ReportLifecycleService::class);
    }

    /** Platform switch, company switch, current consent. */
    public function assertUsable(): void
    {
        if (! config('ai.enabled')) {
            throw new LabRuleViolation('AI analysis is switched off on this server.', 'ai_disabled', 403);
        }

        $raw = $this->settings->raw();

        if ($raw['enabled'] !== true) {
            throw new LabRuleViolation('AI analysis is not enabled for this lab.', 'ai_disabled', 403);
        }

        if (! $this->settings->consentIsCurrent($raw)) {
            throw new LabRuleViolation('The lab has not accepted the current AI terms.', 'consent_required', 403);
        }
    }

    public function assertWithinLimits(): void
    {
        $rate = $this->settings->ratePerHour();

        if ($rate > 0 && AiAnalysis::query()->where('created_at', '>=', now()->subHour())->count() >= $rate) {
            throw new LabRuleViolation("The lab reached its limit of {$rate} AI analyses per hour.", 'rate_limited', 429);
        }

        if ($this->monthSpend() >= $this->settings->monthlyBudget()) {
            throw new LabRuleViolation('The monthly AI budget is used up.', 'budget_exceeded', 429);
        }
    }

    public function monthSpend(?\DateTimeInterface $month = null): float
    {
        $from = ($month ? CarbonImmutable::instance(Carbon::instance($month)) : now()->toImmutable())->startOfMonth();

        return (float) AiAnalysisRun::query()->where('created_at', '>=', $from)->where('created_at', '<', $from->addMonth())->sum('cost_estimate');
    }

    public function review(AiAnalysis $a, User $by, string $decision, ?string $editedEn = null, ?string $editedUr = null, ?string $note = null): AiAnalysis
    {
        if ($a->status !== 'done') {
            throw new LabRuleViolation('Only a finished analysis can be reviewed.', 'not_done', 409);
        }

        if ($decision === 'edited') {
            if (trim((string) $editedEn) === '') {
                throw new LabRuleViolation('Edited text is required.', 'edited_text_required', 422);
            }

            if ($editedUr !== null && trim($editedUr) !== '' && ($p = UrduGuard::check($editedUr, (string) $editedEn)) !== []) {
                throw new LabRuleViolation('The Urdu text looks broken ('.implode(', ', $p).'). Fix it or leave Urdu empty.', 'urdu_invalid', 422);
            }
        }

        $old = ['decision' => $a->review_decision];

        $a->forceFill([
            'review_decision' => $decision, 'reviewed_by' => $by->getKey(), 'reviewed_at' => now(),
            'reviewed_text' => $decision === 'edited' ? $editedEn : null, 'reviewed_text_ur' => $decision === 'edited' && trim((string) $editedUr) !== '' ? $editedUr : null,
            'review_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'printed_on_report' => $decision === 'rejected' ? false : $a->printed_on_report,
        ])->save();

        $this->audit->custom((string) $a->company_id, $a->branch_id, 'ai_analysis_reviewed', $a->getMorphClass(), (string) $a->getKey(), $old, ['decision' => $decision, 'by' => $by->getKey()]);

        // what the doctor accepted goes on the report by itself (and out again when it is rejected); the switch beside it can still take it off
        return $this->setPrint($a, $by, $decision !== 'rejected');
    }

    /** @param  string|null  $language  both|ur|en for this report only; null leaves it as it is (at first: the lab's setting) */
    public function setPrint(AiAnalysis $a, User $by, bool $print, ?string $language = null): AiAnalysis
    {
        if ($print && ! $a->isReviewedForUse()) {
            throw new LabRuleViolation('Accept or edit the analysis before it can print on the report.', 'not_reviewed', 409);
        }

        if ($print) {
            // one printed analysis per test, and one for the whole visit: the latest accepted one replaces the earlier
            AiAnalysis::query()->where('order_id', $a->order_id)->where('order_item_id', $a->order_item_id)->where('printed_on_report', true)->whereKeyNot($a->getKey())->get()->each(fn (AiAnalysis $o) => $o->forceFill(['printed_on_report' => false])->save());
        }

        $a->forceFill(['printed_on_report' => $print] + ($language === null ? [] : ['print_language' => $language]))->save();
        $this->audit->custom((string) $a->company_id, $a->branch_id, 'ai_print_toggled', $a->getMorphClass(), (string) $a->getKey(), null, ['print' => $print, 'language' => $a->print_language, 'by' => $by->getKey()]);

        // a report that is already issued takes the text in (or drops it) now, in the same version: no result changes, so it is not an amendment
        $this->reports()->syncAi(Order::query()->findOrFail($a->order_id));

        return $a;
    }

    public function generatePatientSummary(AiAnalysis $a, User $by, string $language): AiAnalysis
    {
        $this->assertUsable();

        if (! $a->isReviewedForUse()) {
            throw new LabRuleViolation('A doctor must accept the analysis before a patient summary is written.', 'not_reviewed', 409);
        }

        if (! in_array($language, $this->settings->languages(), true)) {
            throw new LabRuleViolation('That language is not enabled for this lab.', 'language_not_enabled', 422);
        }

        $this->assertWithinLimits();
        $cfg = $this->settings->resolveProviders()[0] ?? throw new LabRuleViolation('No AI model is configured.', 'no_providers', 422);
        $envelope = (array) $a->payload;
        $reviewed = $language === 'ur' ? ($a->reviewed_text_ur ?? $a->summary_ur ?? $a->reviewed_text ?? $a->summary_en) : ($a->reviewed_text ?? $a->summary_en);

        $user = "Language: {$language}\n<reviewed_summary>\n".str_replace(['<', '>'], ['‹', '›'], (string) $reviewed)."\n</reviewed_summary>\n<lab_data>\n"
            .json_encode(['patient' => $envelope['sent']['patient'] ?? [], 'results' => $envelope['sent']['results'] ?? []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n</lab_data>";
        $request = new AiRequest($this->prompts->get((string) config('ai.summary_prompt_version')), $user, AiSchemas::patientSummary(), 'patient_summary', 1500);

        $outcome = $this->structured->run($this->factory->make($cfg), $request, function (array $d) use ($language): array {
            $p = [];
            ($d['language'] ?? null) !== $language && $p[] = 'language must be '.$language;
            $language === 'ur' && $p = array_merge($p, UrduGuard::check((string) ($d['text'] ?? ''), ''));

            return $p;
        });

        $cost = AiPricing::estimate((array) ($cfg['pricing'] ?? []), $outcome->tokensIn, $outcome->tokensOut);
        AiAnalysisRun::query()->create([
            'analysis_id' => $a->getKey(), 'provider' => $cfg['name'], 'model' => $cfg['model'], 'purpose' => 'patient_summary', 'raw_output' => $outcome->raw !== '' ? $outcome->raw : null,
            'parsed_ok' => $outcome->ok && $outcome->semanticProblems === [], 'repaired' => $outcome->repaired, 'refused' => $outcome->refused, 'attempts' => max(1, $outcome->attempts),
            'tokens_in' => $outcome->tokensIn, 'tokens_out' => $outcome->tokensOut, 'latency_ms' => $outcome->latencyMs, 'cost_estimate' => $cost, 'error' => $outcome->error ? mb_substr($outcome->error, 0, 500) : null,
        ]);

        if (! $outcome->ok || $outcome->semanticProblems !== []) {
            throw new LabRuleViolation($language === 'ur' && $outcome->ok ? 'The Urdu summary did not pass the quality check. Try again or write it by hand.' : 'The AI could not write the patient summary.', 'ai_failed', 502);
        }

        $a->forceFill([
            'patient_summary' => (string) $outcome->data['text'], 'patient_summary_lang' => $language, 'patient_summary_by' => $by->getKey(),
            'patient_summary_approved_by' => null, 'patient_summary_approved_at' => null,
        ])->save();

        $this->audit->custom((string) $a->company_id, $a->branch_id, 'ai_patient_summary_generated', $a->getMorphClass(), (string) $a->getKey(), null, ['language' => $language, 'by' => $by->getKey()]);

        return $a;
    }

    public function approvePatientSummary(AiAnalysis $a, User $by, ?string $editedText = null): AiAnalysis
    {
        if ($a->patient_summary === null) {
            throw new LabRuleViolation('There is no patient summary to approve.', 'no_patient_summary', 409);
        }

        if ($editedText !== null && trim($editedText) !== '') {
            if ($a->patient_summary_lang === 'ur' && ($p = UrduGuard::check($editedText, '')) !== []) {
                throw new LabRuleViolation('The Urdu text looks broken ('.implode(', ', $p).').', 'urdu_invalid', 422);
            }

            $a->patient_summary = $editedText;
        }

        $a->forceFill(['patient_summary_approved_by' => $by->getKey(), 'patient_summary_approved_at' => now()])->save();
        $this->audit->custom((string) $a->company_id, $a->branch_id, 'ai_patient_summary_approved', $a->getMorphClass(), (string) $a->getKey(), null, ['by' => $by->getKey(), 'edited' => $editedText !== null]);

        return $a;
    }

    /** Calls, tokens and estimated cost for one month (default: this one). @return array<string, mixed> */
    public function usage(?string $month = null): array
    {
        $from = ($month ? CarbonImmutable::createFromFormat('!Y-m', $month) : now()->toImmutable())->startOfMonth();
        $to = $from->addMonth();

        $byProvider = AiAnalysisRun::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw('provider, model, count(*) as calls, sum(case when parsed_ok then 1 else 0 end) as ok_calls, coalesce(sum(tokens_in),0) as tokens_in, coalesce(sum(tokens_out),0) as tokens_out, coalesce(sum(cost_estimate),0) as cost')
            ->groupBy('provider', 'model')->orderBy('provider')->get()
            ->map(fn ($r) => ['provider' => $r->provider, 'model' => $r->model, 'calls' => (int) $r->calls, 'ok_calls' => (int) $r->ok_calls, 'tokens_in' => (int) $r->tokens_in, 'tokens_out' => (int) $r->tokens_out, 'cost_estimate' => round((float) $r->cost, 6)])->all();

        $analyses = AiAnalysis::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw("count(*) as total, sum(case when status='done' then 1 else 0 end) as done, sum(case when status='failed' then 1 else 0 end) as failed")->first();

        $cost = array_sum(array_column($byProvider, 'cost_estimate'));
        $budget = $this->settings->monthlyBudget();

        return [
            'month' => $from->format('Y-m'),
            'analyses' => ['total' => (int) $analyses->total, 'done' => (int) $analyses->done, 'failed' => (int) $analyses->failed],
            'calls' => array_sum(array_column($byProvider, 'calls')), 'tokens_in' => array_sum(array_column($byProvider, 'tokens_in')), 'tokens_out' => array_sum(array_column($byProvider, 'tokens_out')),
            'cost_estimate_usd' => round($cost, 6), 'monthly_budget_usd' => $budget, 'budget_used_percent' => $budget > 0 ? round($cost / $budget * 100, 1) : null,
            'by_provider' => $byProvider, 'note' => 'Cost is an estimate from token counts and configured per-model prices, not an invoice.',
        ];
    }
}
