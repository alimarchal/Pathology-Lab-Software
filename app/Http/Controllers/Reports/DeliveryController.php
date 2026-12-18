<?php

namespace App\Http\Controllers\Reports;

use App\Exceptions\ReportHeldException;
use App\Http\Controllers\Controller;
use App\Models\Result\ReportAccessToken;
use App\Models\Result\ReportDelivery;
use App\Services\Messaging\WhatsApp\AutoReportSender;
use App\Services\ReportAccessService;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\ReportAudit;
use App\Support\Access\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/** Sending a report: print / e-mail / SMS / WhatsApp (wa.me link or Cloud API) / portal; delivery history; retry; revoke a shared link. */
class DeliveryController extends Controller
{
    public function __construct(private readonly ReportDeliveryService $deliveries, private readonly ReportAccessService $access, private readonly ReportAudit $audit) {}

    public function index(string $labReport): JsonResponse
    {
        $report = ReportsController::find($labReport);
        $rows = ReportDelivery::query()->with('notificationLog:id,read_at,provider_status')->where('report_id', $report->getKey())->orderByDesc('created_at')->limit(100)->get();
        $tokens = ReportAccessToken::query()->where('report_id', $report->getKey())->whereIn('delivery_id', $rows->pluck('id'))->get()->keyBy('delivery_id');

        return response()->json([
            'data' => $rows->map(fn (ReportDelivery $d) => $this->row($d, $tokens->get($d->id)))->values(),
            // WhatsApp banner: Cloud API connected? automatic sending on? messages waiting because WhatsApp is offline? (addendum 25)
            'whatsapp' => Features::whatsapp() ? app(AutoReportSender::class)->statusFor($report) + ['waiting' => $rows->where('channel', 'whatsapp')->where('status', 'queued')->count()] : null,
        ]);
    }

    public function store(Request $request, string $labReport): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'in:print,email,sms,whatsapp,portal'],
            'recipient' => ['nullable', 'string', 'max:190'],
            'mode' => ['nullable', 'in:attachment,link'],
            'via' => ['nullable', 'in:api,link'],
            'pin' => ['nullable', 'boolean'],
            'require_dob' => ['nullable', 'boolean'],
            'expires_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'bundle' => ['nullable', 'boolean'], // send every released report of the visit behind one link
        ]);
        if ($data['channel'] === 'whatsapp' && ! Features::whatsapp()) {
            return response()->json(['message' => 'WhatsApp is not switched on for this lab.', 'code' => 'feature_off'], 422);
        }

        $report = ReportsController::find($labReport);

        try {
            $bundle = ($data['bundle'] ?? false) && in_array($data['channel'], ['email', 'sms', 'whatsapp'], true);
            $out = $bundle
                ? $this->deliveries->sendBundle($report->order, $data['channel'], $data['recipient'] ?? null, $data, $request->user())
                : $this->deliveries->send($report, $data['channel'], $data['recipient'] ?? null, $data, $request->user());
        } catch (ReportHeldException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'report_held_unpaid', 'balance' => $e->balance], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'invalid_delivery'], 422);
        }

        $this->audit->custom((string) $report->company_id, (string) $report->order->branch_id, 'report_delivery_'.$data['channel'], $report->getMorphClass(), (string) $report->getKey(), null, ['delivery_id' => $out['delivery']->getKey()]);

        // the PIN and the wa.me URL are shown exactly once, in this response
        return response()->json(['data' => $this->row($out['delivery']), 'wa_url' => $out['wa_url'], 'pin' => $out['pin']], 201);
    }

    public function retry(string $reportDelivery): JsonResponse
    {
        $d = $this->find($reportDelivery);

        try {
            return response()->json(['data' => $this->row($this->deliveries->retry($d))]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'not_retryable'], 422);
        }
    }

    /** Kill the secure link that was sent in this delivery. */
    public function revoke(Request $request, string $reportToken): JsonResponse
    {
        $token = ReportAccessToken::query()->whereHas('report.order')->findOrFail($reportToken);
        $this->access->revoke($token, $request->user());

        return response()->json(['data' => ['id' => $token->id, 'revoked' => true]]);
    }

    private function find(string $id): ReportDelivery
    {
        return ReportDelivery::query()->whereHas('report.order')->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function row(ReportDelivery $d, ?ReportAccessToken $t = null): array
    {
        return [
            'id' => $d->id, 'report_id' => $d->report_id, 'channel' => $d->channel, 'mode' => $d->mode, 'recipient' => $d->recipient, 'status' => $d->status, 'attempts' => $d->attempts,
            'last_error' => $d->last_error, 'read_at' => ($ra = $d->notificationLog?->read_at) ? Carbon::parse($ra)->toIso8601String() : null, 'auto' => $d->created_by === null && $d->channel === 'whatsapp', 'next_retry_at' => $d->next_retry_at?->toIso8601String(), 'delivered_at' => $d->delivered_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(),
            'token' => $t ? ['id' => $t->id, 'expires_at' => $t->expires_at?->toIso8601String(), 'revoked' => $t->revoked_at !== null, 'locked' => $t->locked_until?->isFuture() ?? false, 'access_count' => $t->access_count] : null,
        ];
    }
}
