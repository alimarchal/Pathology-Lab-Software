<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Platform\Setting;
use App\Services\Ai\AiSettings;
use App\Services\Feedback\FeedbackService;
use App\Services\Lab\LabAudit;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportExtras;
use App\Support\Ai\AiWarning;
use App\Support\Lab\LabSettings;
use App\Support\Reports\ParameterGlossary;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Report extras: earlier results beside today's and the line chart under them (on by default); range bars, trend page, smart (patient-friendly) page and patient feedback (off by default); settings.update. */
class ReportExtrasController extends Controller
{
    /** Print an AI interpretation that a doctor accepted and marked for the report (ReportLifecycleService::aiPayload). Default on. */
    private const PRINT_AI = 'reports.print_ai_interpretation';

    /** What only a holder of ai.configure sees and changes on this page. */
    private const AI_FIELDS = ['print_ai', 'ai_language', 'ai_note', 'ai_warning', 'ai_active'];

    public function show(Request $request, ReportExtras $extras, FeedbackService $feedback, CurrentTenant $tenant): Response|JsonResponse
    {
        $props = $this->props((string) $tenant->companyId(), $extras, $feedback);

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/ReportExtras', $props);
    }

    public function update(Request $request, ReportExtras $extras, FeedbackService $feedback, CurrentTenant $tenant, LabAudit $audit): JsonResponse
    {
        $d = $request->validate([
            'range_bar' => ['sometimes', 'boolean'], 'trend_chart' => ['sometimes', 'boolean'], 'smart_page' => ['sometimes', 'boolean'],
            'previous_results' => ['sometimes', 'integer', 'between:0,2'], 'previous_graph' => ['sometimes', 'boolean'], 'result_chart' => ['sometimes', 'boolean'], 'print_ai' => ['sometimes', 'boolean'], 'ai_language' => ['sometimes', Rule::in(ReportEngine::AI_LANGUAGES)], 'ai_note' => ['sometimes', 'array:on,text'], 'ai_note.on' => ['required_with:ai_note', 'boolean'], 'ai_note.text' => ['nullable', 'string', 'max:200'],
            'ai_warning' => ['sometimes', 'array:en,ur'], 'ai_warning.en' => ['nullable', 'string', 'max:300'], 'ai_warning.ur' => ['nullable', 'string', 'max:300'],
            'glossary_reviewed' => ['sometimes', 'boolean'], 'feedback_enabled' => ['sometimes', 'boolean'], 'feedback_days' => ['sometimes', 'integer', 'between:1,90'],
        ]);
        // the AI part of this page belongs to whoever was given AI settings, not to everybody who may change settings
        abort_if(array_intersect(array_keys($d), self::AI_FIELDS) !== [] && ! $request->user()->can('ai.configure'), 403);
        $cid = (string) $tenant->companyId();
        $old = $this->props($cid, $extras, $feedback);

        // the glossary is a DRAFT: a lab must say that its clinician has reviewed the wording before the plain-language page can print
        if (($d['smart_page'] ?? false) && ! ($d['glossary_reviewed'] ?? false) && ! $old['smart_page']) {
            return response()->json(['message' => 'Confirm that a clinician has reviewed the explanations before switching the plain-language page on.', 'errors' => ['glossary_reviewed' => ['Required.']]], 422);
        }

        foreach (['range_bar', 'trend_chart', 'smart_page', 'previous_graph', 'result_chart'] as $k) {
            if (array_key_exists($k, $d)) {
                $extras->put($cid, null, $k, (bool) $d[$k]);
            }
        }

        if (array_key_exists('previous_results', $d)) {
            $extras->put($cid, null, 'previous_results', (int) $d['previous_results']);
        }

        if (array_key_exists('print_ai', $d)) {
            $tenant->runAs($cid, null, fn () => Setting::put('reports', self::PRINT_AI, (bool) $d['print_ai'])); // company-wide row whatever branch the person is working in
        }

        if (isset($d['ai_note'])) {
            $tenant->runAs($cid, null, fn () => Setting::put('reports', ReportEngine::AI_NOTE, ['on' => (bool) $d['ai_note']['on'], 'text' => (string) ($d['ai_note']['text'] ?? '')]));
        }

        if (isset($d['ai_warning'])) {
            $tenant->runAs($cid, null, fn () => Setting::put('reports', AiWarning::KEY, ['en' => (string) ($d['ai_warning']['en'] ?? ''), 'ur' => (string) ($d['ai_warning']['ur'] ?? '')]));
        }

        if (array_key_exists('ai_language', $d)) {
            $tenant->runAs($cid, null, fn () => Setting::put('reports', ReportEngine::AI_LANGUAGE, $d['ai_language']));
        }

        if (array_key_exists('feedback_enabled', $d) || array_key_exists('feedback_days', $d)) {
            $feedback->configure($cid, (bool) ($d['feedback_enabled'] ?? $old['feedback']['enabled']), (int) ($d['feedback_days'] ?? $old['feedback']['days']));
        }

        $new = $this->props($cid, $extras, $feedback);
        $audit->custom($cid, null, 'report_extras_changed', 'settings', $cid, $old, $new + ['glossary_reviewed_by_lab' => (bool) ($d['glossary_reviewed'] ?? false)]);

        return response()->json(['data' => $new]);
    }

    /** Lab default for what the Print buttons render (reports and invoices): `print.colour_mode` = colour|mono. Download / WhatsApp / e-mail stay colour. */
    public function printMode(Request $request, CurrentTenant $tenant, LabAudit $audit): JsonResponse
    {
        $d = $request->validate(['colour_mode' => ['required', 'string', Rule::in(BrandingResolver::COLOUR_MODES)]]);
        $cid = (string) $tenant->companyId();
        $old = LabSettings::get('print.colour_mode', 'colour');
        $tenant->runAs($cid, null, fn () => Setting::put('print', 'print.colour_mode', $d['colour_mode'])); // company-wide row whatever branch the person is working in
        $audit->custom($cid, null, 'print_colour_mode_changed', 'settings', $cid, ['colour_mode' => $old], ['colour_mode' => $d['colour_mode']]);

        return response()->json(['data' => ['colour_mode' => $d['colour_mode']]]);
    }

    /** Optional "Samples" (tube type + barcode) list on the printed invoice: `invoices.print_sample_ids`, default off. */
    public function printSampleIds(Request $request, CurrentTenant $tenant, LabAudit $audit): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $cid = (string) $tenant->companyId();
        $old = (bool) LabSettings::get('invoices.print_sample_ids', false);
        $tenant->runAs($cid, null, fn () => Setting::put('invoices', 'invoices.print_sample_ids', (bool) $d['enabled'])); // company-wide row whatever branch the person is working in
        $audit->custom($cid, null, 'print_sample_ids_changed', 'settings', $cid, ['enabled' => $old], ['enabled' => (bool) $d['enabled']]);

        return response()->json(['data' => ['enabled' => (bool) $d['enabled']]]);
    }

    /** @return array<string, mixed> */
    private function props(string $cid, ReportExtras $extras, FeedbackService $feedback): array
    {
        $s = $extras->settings($cid, null);

        $props = [
            'print_colour_mode' => LabSettings::get('print.colour_mode', 'colour'),
            'print_sample_ids' => (bool) LabSettings::get('invoices.print_sample_ids', false),
            'range_bar' => (bool) ($s['range_bar'] ?? false), 'trend_chart' => (bool) ($s['trend_chart'] ?? false), 'smart_page' => (bool) ($s['smart_page'] ?? false),
            'previous_results' => $s['previous_results'] ?? ReportExtras::PREVIOUS_DEFAULT, 'previous_graph' => $s['previous_graph'] ?? true, 'result_chart' => $s['result_chart'] ?? ($s['previous_results'] ?? ReportExtras::PREVIOUS_DEFAULT) > 0,
            'print_ai' => (bool) (Setting::query()->withoutGlobalScopes()->where('company_id', $cid)->whereNull('branch_id')->where('key', self::PRINT_AI)->first()?->value ?? true), 'ai_language' => app(ReportEngine::class)->aiLanguage($cid), 'ai_note' => app(ReportEngine::class)->aiNoteSetting($cid), 'ai_warning' => AiWarning::texts(LabSettings::get(AiWarning::KEY)), 'ai_active' => app(AiSettings::class)->isActive(),
            'feedback' => ['enabled' => $feedback->enabled($cid), 'days' => $feedback->expiryDays($cid)],
            'glossary' => ParameterGlossary::status() + ['count' => ParameterGlossary::count()],
        ];

        return request()->user()?->can('ai.configure') ? $props : array_diff_key($props, array_flip(self::AI_FIELDS));
    }
}
