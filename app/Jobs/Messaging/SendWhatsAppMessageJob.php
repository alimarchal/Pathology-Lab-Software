<?php

namespace App\Jobs\Messaging;

use App\Jobs\Concerns\TenantAware;
use App\Jobs\Middleware\RunAsTenant;
use App\Models\Messaging\WhatsAppMessage;
use App\Services\Messaging\WhatsApp\MessageSender;
use App\Services\Messaging\WhatsApp\RateLimitMiddleware;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sends one queued WhatsApp message. Only the message id is queued (the number and text are read from the encrypted row at send time).
 * Transient errors re-throw so the worker releases the job with back-off (config whatsapp.backoff); the rate limiter releases without an
 * error. After `tries` real errors failed() marks the row failed with a clear reason and the Integrations page offers Retry.
 */
class SendWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, TenantAware;

    /** generous release budget: rate-limit releases are not errors */
    public int $tries = 30;

    public int $maxExceptions;

    public function __construct(public readonly string $messageId)
    {
        $this->maxExceptions = max(1, (int) config('whatsapp.tries', 5));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return array_values((array) config('whatsapp.backoff', [30, 120, 600, 3600]));
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new RunAsTenant, new RateLimitMiddleware];
    }

    public function handle(MessageSender $sender): void
    {
        $message = WhatsAppMessage::query()->find($this->messageId);

        if ($message === null || $message->status !== 'queued') {
            return;
        }

        $sender->deliver($message);
    }

    public function failed(Throwable $e): void
    {
        app(CurrentTenant::class)->runAs((string) $this->tenantCompanyId, $this->tenantBranchId, function () use ($e) {
            $m = WhatsAppMessage::query()->find($this->messageId);

            if ($m !== null) {
                app(MessageSender::class)->giveUp($m, 'Could not reach WhatsApp after several tries: '.mb_substr($e->getMessage(), 0, 200));
            }
        });
    }
}
