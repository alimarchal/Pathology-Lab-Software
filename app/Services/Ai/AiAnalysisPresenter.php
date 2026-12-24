<?php

namespace App\Services\Ai;

use App\Models\Ai\AiAnalysis;
use App\Models\Ai\AiAnalysisFinding;
use App\Models\Order\Order;
use App\Support\Ai\AiWarning;

/** Shapes analyses for the API (full detail) and for the report renderer (print payload). Raw model output and the sent payload never leave. */
class AiAnalysisPresenter
{
    public function __construct(private AiSettings $settings) {}

    /** @return array<string, mixed> expects findings (and reviewedBy) loaded; runs optional */
    public function toArray(AiAnalysis $a, bool $detail = true): array
    {
        $reviewed = $a->isReviewedForUse();
        $hidden = $a->urdu_status === 'hidden';

        $base = [
            'id' => $a->id, 'order_id' => $a->order_id, 'order_item_id' => $a->order_item_id, 'status' => $a->status, 'source' => $a->source,
            'specialist' => Specialist::label(((array) $a->payload)['specialist'] ?? null),
            'created_at' => $a->created_at?->toIso8601String(), 'finished_at' => $a->finished_at?->toIso8601String(),
            'pending_review' => $a->status === 'done' && $a->review_decision === null,
            'label' => $reviewed ? null : ['en' => AiWarning::PENDING_EN, 'ur' => AiWarning::PENDING_UR],
            'confidence' => $a->confidence_score === null ? null : ['score' => (float) $a->confidence_score, 'percent' => (int) round((float) $a->confidence_score * 100), 'label' => $a->confidence_label, 'models_disagree' => $a->models_disagree],
            'urgency' => $a->urgency, 'review_decision' => $a->review_decision, 'printed_on_report' => $a->printed_on_report, 'print_language' => $a->print_language,
            'error' => $a->error,
        ];

        if (! $detail || $a->status !== 'done') {
            return $base + ($a->status === 'done' ? ['doctor_note' => ['en' => $a->doctor_note_en, 'ur' => $hidden ? null : $a->doctor_note_ur]] : []);
        }

        return $base + [
            'prompt_version' => $a->prompt_version, 'schema_version' => $a->schema_version, 'payload_hash' => $a->payload_hash, 'providers' => $a->providers,
            'summary' => ['en' => $a->summary_en, 'ur' => $hidden ? null : $a->summary_ur],
            'urdu' => ['status' => $a->urdu_status, 'hidden' => $hidden],
            'doctor_note' => ['en' => $a->doctor_note_en, 'ur' => $hidden ? null : $a->doctor_note_ur],
            'urgency_text' => $a->urgency_text,
            'interpretations' => $a->interpretations ?? [], 'also_consider' => $a->also_consider ?? [], 'could_be_wrong' => $a->could_be_wrong ?? [],
            'followup_tests' => $a->followup_tests ?? [],
            'confidence_breakdown' => $a->confidence_breakdown,
            'findings' => $a->relationLoaded('findings') ? $a->findings->map(fn (AiAnalysisFinding $f) => $this->finding($f))->values()->all() : [],
            'review' => $a->review_decision === null ? null : [
                'decision' => $a->review_decision, 'by' => $a->relationLoaded('reviewedBy') ? $a->reviewedBy?->name : null, 'at' => $a->reviewed_at?->toIso8601String(),
                'text_en' => $a->reviewed_text, 'text_ur' => $a->reviewed_text_ur, 'note' => $a->review_note,
            ],
            'patient_summary' => $a->patient_summary === null ? null : ['text' => $a->patient_summary, 'language' => $a->patient_summary_lang, 'approved' => $a->patient_summary_approved_at !== null, 'approved_at' => $a->patient_summary_approved_at?->toIso8601String()],
            'usage' => ['tokens_in' => $a->tokens_in, 'tokens_out' => $a->tokens_out, 'cost_estimate' => (float) $a->cost_estimate, 'latency_ms' => $a->latency_ms],
            'runs' => $a->relationLoaded('runs') ? $a->runs->map(fn ($r) => ['provider' => $r->provider, 'model' => $r->model, 'purpose' => $r->purpose, 'parsed_ok' => $r->parsed_ok, 'repaired' => $r->repaired, 'refused' => $r->refused, 'tokens_in' => $r->tokens_in, 'tokens_out' => $r->tokens_out, 'latency_ms' => $r->latency_ms, 'error' => $r->error])->values()->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    public function finding(AiAnalysisFinding $f): array
    {
        $b = $f->confidence_breakdown ?? [];
        $why = [];
        $why[] = ($b['agreement']['neutral_single_model'] ?? false) ? 'Only one model answered.' : "{$f->models_agreeing} of {$f->models_total} model(s) report this.";

        foreach ((array) ($b['rules']['reasons'] ?? []) as $r) {
            $why[] = $r;
        }

        foreach ((array) ($b['caps'] ?? []) as $c) {
            $why[] = match ($c) {
                'contradicts_lab_data' => 'Capped at Low: it contradicts the laboratory data.', 'single_model' => 'Capped at Medium: no second model to compare.', default => $c
            };
        }

        return [
            'id' => $f->id, 'parameter_id' => $f->parameter_id, 'parameter_code' => $f->parameter_code, 'direction' => $f->direction, 'cluster' => $f->cluster, 'urgency' => $f->urgency,
            'text' => ['en' => $f->finding_text, 'ur' => $f->finding_text_ur], 'evidence' => $f->evidence,
            'confidence' => ['score' => (float) $f->confidence, 'percent' => (int) round((float) $f->confidence * 100), 'label' => $f->confidence_label, 'why' => $why],
            'agreement' => ['models_agreeing' => $f->models_agreeing, 'models_total' => $f->models_total, 'value' => (float) $f->agreement, 'models_disagree' => $f->models_disagree],
            'rule_check' => $f->rule_check, 'model_certainty' => $f->model_certainty === null ? null : (float) $f->model_certainty,
            'followup_codes' => $f->followup_codes, 'breakdown' => $b,
        ];
    }

    /**
     * Print payload for the report renderer: the latest accepted/edited analysis of the order that was switched on for printing.
     * Bilingual: English LTR, Urdu RTL (render each block in its own `dir`), the fixed warning always travels with it.
     *
     * With $itemIds (the lines of one report) an analysis of one of those tests wins; else an analysis of the whole visit prints on each of its reports.
     *
     * @param  list<string>|null  $itemIds
     * @return array<string, mixed>|null
     */
    public function printable(Order $order, ?array $itemIds = null): ?array
    {
        $a = AiAnalysis::query()->where('order_id', $order->getKey())->where('printed_on_report', true)->whereIn('review_decision', ['accepted', 'edited'])->where('status', 'done')
            ->when($itemIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('order_item_id', $itemIds)->orWhereNull('order_item_id'))->orderByRaw('order_item_id IS NULL'))
            ->with('reviewedBy:id,name')->latest('reviewed_at')->first();

        if ($a === null) {
            return null;
        }

        // the choice made on this report beats the lab's own language
        $langs = match ($a->print_language) {
            'both' => ['en', 'ur'], 'en' => ['en'], 'ur' => ['ur'], default => $this->settings->languages(),
        };
        $hidden = $a->urdu_status === 'hidden';
        $en = in_array('en', $langs, true);
        $ur = in_array('ur', $langs, true) && ! $hidden;

        return [
            'analysis_id' => $a->id,
            'print_language' => $a->print_language,
            'warning' => AiWarning::payload(),
            'title' => ['en' => 'AI-assisted analysis (not a diagnosis)', 'ur' => 'مصنوعی ذہانت کی مدد سے تجزیہ (تشخیص نہیں)'],
            'languages' => ['en' => $en, 'ur' => $ur],
            'dir' => ['en' => 'ltr', 'ur' => 'rtl'],
            'text' => [
                'en' => $en ? ($a->reviewed_text ?? $a->summary_en) : null,
                'ur' => $ur ? ($a->reviewed_text_ur ?? ($a->review_decision === 'edited' && $a->reviewed_text_ur === null ? null : $a->summary_ur)) : null,
            ],
            'doctor_note' => ['en' => $en ? $a->doctor_note_en : null, 'ur' => $ur ? $a->doctor_note_ur : null],
            'also_consider' => $this->pairs($a->also_consider ?? [], $en, $ur),
            'could_be_wrong' => $this->pairs($a->could_be_wrong ?? [], $en, $ur),
            'follow_up' => array_values(array_filter(array_map(fn ($f) => $f['name'] ?? $f['code'] ?? null, array_slice($a->followup_tests ?? [], 0, 4)))),
            'confidence' => ['percent' => (int) round((float) $a->confidence_score * 100), 'label' => $a->confidence_label, 'models_disagree' => $a->models_disagree, 'models' => count((array) $a->providers)],
            'urgency' => $a->urgency,
            'reviewed_by' => $a->reviewedBy?->name, 'reviewed_at' => $a->reviewed_at?->toIso8601String(), 'decision' => $a->review_decision,
            'layout' => ['a4_safe' => true, 'stack' => true, 'isolate_latin_in_urdu' => 'wrap Latin runs in <bdi dir="ltr"> / unicode-bidi: isolate'],
        ];
    }

    /** @param  list<array{en: string, ur: ?string}>  $pairs  @return list<array{en: ?string, ur: ?string}> */
    private function pairs(array $pairs, bool $en, bool $ur): array
    {
        return array_map(fn ($p) => ['en' => $en ? $p['en'] : null, 'ur' => $ur ? ($p['ur'] ?? null) : null], $pairs);
    }

    /** Approved patient summary for the patient-facing views (null until a doctor approved it). @return array<string, mixed>|null */
    public function patientSummary(Order $order): ?array
    {
        $a = AiAnalysis::query()->where('order_id', $order->getKey())->where('status', 'done')->whereNotNull('patient_summary_approved_at')->latest('patient_summary_approved_at')->first();

        return $a === null ? null : [
            'text' => $a->patient_summary, 'language' => $a->patient_summary_lang, 'dir' => $a->patient_summary_lang === 'ur' ? 'rtl' : 'ltr',
            'warning' => AiWarning::payload(), 'approved_at' => $a->patient_summary_approved_at?->toIso8601String(),
        ];
    }
}
