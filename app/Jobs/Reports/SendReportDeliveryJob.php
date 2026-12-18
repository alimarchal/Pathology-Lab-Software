<?php

namespace App\Jobs\Reports;

use App\Jobs\Concerns\TenantAware;
use App\Models\Result\Report;
use App\Models\Result\ReportAccessToken;
use App\Models\Result\ReportDelivery;
use App\Services\ReportAccessService;
use App\Services\Reports\Delivery\EmailChannel;
use App\Services\Reports\Delivery\ReportDeliveryChannel;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use App\Services\Reports\Delivery\SmsChannel;
use App\Services\Reports\Delivery\WhatsAppCloudChannel;
use App\Services\Sms\ProviderRef;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sends one delivery (e-mail / SMS / WhatsApp Cloud API). Retries with growing back-off (config reports.delivery.backoff); only the delivery id
 * is queued - the link is rebuilt from the token id and the recipient is decrypted from the row, so no secret or PHI sits in the queue payload.
 */
class SendReportDeliveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, TenantAware;

    public int $tries;

    public function __construct(public readonly string $deliveryId)
    {
        $this->tries = (int) config('reports.delivery.tries', 5);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return array_values(config('reports.delivery.backoff', [60, 300, 900, 3600]));
    }

    public function handle(ReportDeliveryService $service, ReportAccessService $access): void
    {
        $delivery = ReportDelivery::query()->findOrFail($this->deliveryId);

        if (in_array($delivery->status, ['sent', 'delivered'], true) || $delivery->recipient_encrypted === null) {
            return;
        }

        $report = Report::query()->findOrFail($delivery->report_id);
        $token = ReportAccessToken::query()->where('delivery_id', $delivery->getKey())->first();
        $key = $token ? $access->linkKey($token) : null;
        $log = $delivery->notificationLog;

        $delivery->forceFill(['attempts' => $delivery->attempts + 1, 'last_attempt_at' => now()])->save();

        if ($key === null || $token->revoked_at !== null) {
            $this->fail($delivery, 'The secure link was revoked or is missing.');

            return;
        }

        $payload = $service->payload($report, (string) $delivery->recipient_encrypted, $key, $delivery->mode, $token->pin_hash !== null, (bool) $token->require_dob);

        try {
            $result = $this->channel($delivery->channel)->send($payload);
        } catch (RetryableDeliveryException $e) {
            $next = $this->backoff()[min($this->attempts() - 1, count($this->backoff()) - 1)] ?? 60;
            $delivery->forceFill(['status' => 'queued', 'last_error' => $e->getMessage(), 'next_retry_at' => now()->addSeconds($next)])->save();
            $log?->forceFill(['status' => 'queued', 'error' => $e->getMessage()])->save();

            throw $e; // the worker releases the job with back-off; failed() runs when the tries are used up
        }

        if (! $result->ok) {
            $this->fail($delivery, (string) $result->error);

            return;
        }

        $delivery->forceFill(['status' => $result->status, 'provider_ref' => $result->providerRef, 'last_error' => null, 'next_retry_at' => null, 'delivered_at' => $result->status === 'delivered' ? now() : null])->save();
        $log?->forceFill(['status' => 'sent', 'provider_ref' => ProviderRef::unique($log, $result->providerRef), 'sent_at' => now(), 'error' => null, 'attempts' => $delivery->attempts, 'provider_status' => $delivery->channel === 'sms' ? 'accepted' : null, 'next_retry_at' => null])->save();
    }

    public function failed(Throwable $e): void
    {
        app(CurrentTenant::class)->runAs((string) $this->tenantCompanyId, $this->tenantBranchId, function () use ($e) {
            $delivery = ReportDelivery::query()->find($this->deliveryId);

            if ($delivery !== null && ! in_array($delivery->status, ['sent', 'delivered'], true)) {
                $this->fail($delivery, mb_substr($e->getMessage(), 0, 300));
            }
        });
    }

    private function fail(ReportDelivery $delivery, string $error): void
    {
        $delivery->forceFill(['status' => 'failed', 'last_error' => mb_substr($error, 0, 500), 'next_retry_at' => null])->save();
        $delivery->notificationLog?->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 500), 'attempts' => $delivery->attempts, 'provider_status' => $delivery->channel === 'sms' ? 'rejected' : null, 'next_retry_at' => null])->save();
    }

    private function channel(string $name): ReportDeliveryChannel
    {
        return match ($name) {
            'email' => app(EmailChannel::class),
            'sms' => app(SmsChannel::class),
            'whatsapp' => app(WhatsAppCloudChannel::class),
            default => throw new \InvalidArgumentException("No sender for channel {$name}."),
        };
    }
}
