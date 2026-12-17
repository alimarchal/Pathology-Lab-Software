<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\CriticalCallRequest;
use App\Http\Requests\Lab\NarrativeImageRequest;
use App\Http\Requests\Lab\NarrativeSaveRequest;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Result\NarrativeResult;
use App\Services\Results\NarrativeResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** Ultrasound / X-ray / ECG / histopathology reports: template -> fill -> impression -> verify -> sign -> amend. */
class NarrativeController extends LabController
{
    public function __construct(private NarrativeResultService $service) {}

    public function show(Request $request, string $item): Response|JsonResponse
    {
        $this->allow('viewAny', NarrativeResult::class);

        return $this->page($request, 'Lab/Narrative/Edit', ['report' => $this->service->load($this->line($item), $request->user())]);
    }

    public function save(NarrativeSaveRequest $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', NarrativeResult::class);
        $d = $request->validated();
        $r = $this->service->save($this->line($item), $d['sections'] ?? [], $d['impression'] ?? null, $d['recommendation'] ?? null, (bool) ($d['is_critical'] ?? false), $request->user());

        return $this->done($request, 'Report saved.', $r->only(['id', 'status', 'is_critical']));
    }

    public function submit(Request $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', NarrativeResult::class);

        return $this->done($request, 'Report submitted.', $this->service->submit($this->line($item), $request->user())->only(['id', 'status']));
    }

    public function confirmSection(Request $request, string $item, string $key): JsonResponse|RedirectResponse
    {
        $this->allow('enter', NarrativeResult::class);

        return $this->done($request, 'Section confirmed.', $this->service->confirmSection($this->line($item), $key, $request->user())->only(['id', 'status']));
    }

    public function confirmAll(Request $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', NarrativeResult::class);

        return $this->done($request, 'All sections confirmed.', $this->service->confirmAll($this->line($item), $request->user())->only(['id', 'status', 'confirm_all_at']));
    }

    public function normalImpression(Request $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', NarrativeResult::class);

        return $this->done($request, 'Normal impression inserted.', $this->service->insertNormalImpression($this->line($item), $request->user())->only(['id', 'status', 'impression']));
    }

    public function verify(Request $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('verify', NarrativeResult::class);

        return $this->done($request, 'Report verified.', $this->service->verify($this->line($item), $request->user())->only(['id', 'status']));
    }

    public function approve(Request $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('approve', NarrativeResult::class);

        return $this->done($request, 'Report signed.', $this->service->approve($this->line($item), $request->user())->only(['id', 'status', 'approved_at']));
    }

    public function criticalCall(CriticalCallRequest $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('notifyCritical', NarrativeResult::class);
        $d = $request->validated();
        $r = $this->service->logCriticalCall($this->line($item), $request->user(), $d['called_to'], $d['role'], true, $d['contact'] ?? null, $d['notes'] ?? null);

        return $this->done($request, 'Critical call logged.', $r->only(['id', 'critical_notified_at']), 201);
    }

    public function amend(NarrativeSaveRequest $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('amend', NarrativeResult::class);
        $d = $request->validated();
        $r = $this->service->amend($this->line($item), $d['sections'] ?? [], $d['impression'] ?? null, $d['recommendation'] ?? null, $d['reason'], $request->user());

        return $this->done($request, 'Report amended.', $r->only(['id', 'status']), 201);
    }

    public function attach(NarrativeImageRequest $request, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', NarrativeResult::class);
        $a = $this->service->attachImage($this->line($item), $request->file('image'), $request->validated('caption'), $request->user());

        return $this->done($request, 'Image attached.', $a->only(['id', 'original_name', 'mime_type', 'size_bytes', 'caption', 'sort_order']), 201);
    }

    private function line(string $id): OrderItem
    {
        $line = OrderItem::query()->findOrFail($id);
        Order::query()->findOrFail($line->order_id); // branch scope

        return $line;
    }
}
