<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Lab\LabController;
use App\Http\Requests\Ai\AcceptAiConsentRequest;
use App\Http\Requests\Ai\UpdateAiSettingsRequest;
use App\Models\Ai\AiAnalysis;
use App\Services\Ai\AiAnalysisService;
use App\Services\Ai\AiSettings;
use App\Support\Ai\AiWarning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** One simple settings screen (on/off, consent, recommended models, language, budget) plus a collapsed advanced block. Never returns a key. */
class AiSettingsController extends LabController
{
    public function __construct(private AiSettings $settings, private AiAnalysisService $service) {}

    public function show(Request $request): Response|JsonResponse
    {
        $this->allow('configure', AiAnalysis::class);

        return $this->page($request, 'Lab/Ai/Settings', ['settings' => $this->settings->publicView(), 'terms' => $this->terms(), 'can_auto' => $request->user()->isPlatformAdmin(), 'ai_warning' => AiWarning::payload()]);
    }

    public function update(UpdateAiSettingsRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('configure', AiAnalysis::class);
        $this->settings->update($request->validated(), $request->user());

        return $this->done($request, 'AI settings saved.', ['settings' => $this->settings->publicView()]);
    }

    public function consent(AcceptAiConsentRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('configure', AiAnalysis::class);
        $this->settings->acceptConsent($request->user());

        return $this->done($request, 'Terms accepted.', ['settings' => $this->settings->publicView()]);
    }

    public function usage(Request $request): Response|JsonResponse
    {
        $this->allow('configure', AiAnalysis::class);
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return $this->page($request, 'Lab/Ai/Usage', ['usage' => $this->service->usage($request->query('month'))]);
    }

    /** @return array<string, mixed> */
    private function terms(): array
    {
        return [
            'version' => config('ai.terms_version'),
            'en' => 'AI analysis is decision support only. De-identified results (age band, sex, scrubbed note, values, ranges and up to two earlier values of the same tests) are sent to the AI providers selected for your lab; no name, CNIC, phone, address, MRN or order number is sent. The output can be wrong and must be reviewed by a doctor before use. You are responsible for your use of it.',
            'ur' => 'AI تجزیہ صرف فیصلہ سازی میں مدد کے لیے ہے۔ شناخت ہٹائے گئے نتائج (عمر کا گروپ، جنس، صاف کیا گیا نوٹ، ویلیوز، رینجز اور انہی ٹیسٹوں کی پچھلی دو ویلیوز) منتخب AI فراہم کنندگان کو بھیجے جاتے ہیں؛ نام، CNIC، فون، پتہ، MRN یا آرڈر نمبر نہیں بھیجا جاتا۔ نتیجہ غلط ہو سکتا ہے اور استعمال سے پہلے ڈاکٹر کا جائزہ ضروری ہے۔',
        ];
    }

    protected function done(Request $request, string $message, array $data = [], int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $message, 'data' => $data, 'ai_warning' => AiWarning::payload()], $status) : back()->with('success', $message);
    }
}
