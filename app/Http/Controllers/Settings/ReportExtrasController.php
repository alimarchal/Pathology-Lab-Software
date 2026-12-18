<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Feedback\FeedbackService;
use App\Services\Lab\LabAudit;
use App\Services\Reports\ReportExtras;
use App\Support\Reports\ParameterGlossary;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Report extras: range bars, trend page, smart (patient-friendly) page and patient feedback. All OFF by default; settings.update. */
class ReportExtrasController extends Controller
{
    public function show(Request $request, ReportExtras $extras, FeedbackService $feedback, CurrentTenant $tenant): Response|JsonResponse
    {
        $props = $this->props((string) $tenant->companyId(), $extras, $feedback);

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/ReportExtras', $props);
    }

    public function update(Request $request, ReportExtras $extras, FeedbackService $feedback, CurrentTenant $tenant, LabAudit $audit): JsonResponse
    {
        $d = $request->validate([
            'range_bar' => ['sometimes', 'boolean'], 'trend_chart' => ['sometimes', 'boolean'], 'smart_page' => ['sometimes', 'boolean'],
            'glossary_reviewed' => ['sometimes', 'boolean'], 'feedback_enabled' => ['sometimes', 'boolean'], 'feedback_days' => ['sometimes', 'integer', 'between:1,90'],
        ]);
        $cid = (string) $tenant->companyId();
        $old = $this->props($cid, $extras, $feedback);

        // the glossary is a DRAFT: a lab must say that its clinician has reviewed the wording before the plain-language page can print
        if (($d['smart_page'] ?? false) && ! ($d['glossary_reviewed'] ?? false) && ! $old['smart_page']) {
            return response()->json(['message' => 'Confirm that a clinician has reviewed the explanations before switching the plain-language page on.', 'errors' => ['glossary_reviewed' => ['Required.']]], 422);
        }

        foreach (['range_bar', 'trend_chart', 'smart_page'] as $k) {
            if (array_key_exists($k, $d)) {
                $extras->put($cid, null, $k, (bool) $d[$k]);
            }
        }

        if (array_key_exists('feedback_enabled', $d) || array_key_exists('feedback_days', $d)) {
            $feedback->configure($cid, (bool) ($d['feedback_enabled'] ?? $old['feedback']['enabled']), (int) ($d['feedback_days'] ?? $old['feedback']['days']));
        }

        $new = $this->props($cid, $extras, $feedback);
        $audit->custom($cid, null, 'report_extras_changed', 'settings', $cid, $old, $new + ['glossary_reviewed_by_lab' => (bool) ($d['glossary_reviewed'] ?? false)]);

        return response()->json(['data' => $new]);
    }

    /** @return array<string, mixed> */
    private function props(string $cid, ReportExtras $extras, FeedbackService $feedback): array
    {
        $s = $extras->settings($cid, null);

        return [
            'range_bar' => (bool) ($s['range_bar'] ?? false), 'trend_chart' => (bool) ($s['trend_chart'] ?? false), 'smart_page' => (bool) ($s['smart_page'] ?? false),
            'feedback' => ['enabled' => $feedback->enabled($cid), 'days' => $feedback->expiryDays($cid)],
            'glossary' => ParameterGlossary::status() + ['count' => ParameterGlossary::count()],
        ];
    }
}
