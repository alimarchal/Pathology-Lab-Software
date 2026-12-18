<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppSetting;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies a signature-verified webhook payload. Idempotent: every status / inbound message claims a unique event key first (ON CONFLICT DO
 * NOTHING), so Meta's retries and replays change nothing; a late "sent" never overwrites "read"; "failed" never overwrites "delivered".
 * Each item runs in its own transaction: if applying fails the claim rolls back and Meta's retry is processed normally.
 */
class WebhookProcessor
{
    private const RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private readonly CurrentTenant $tenant, private readonly OptOuts $optOuts, private readonly WhatsAppAudit $audit) {}

    /** @return array{statuses: int, inbound: int, duplicates: int} */
    public function handle(array $payload): array
    {
        $out = ['statuses' => 0, 'inbound' => 0, 'duplicates' => 0];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');

                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $r = DB::transaction(fn () => $this->status((array) $status));
                    $r === 'duplicate' ? $out['duplicates']++ : ($r === 'applied' ? $out['statuses']++ : null);
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $r = DB::transaction(fn () => $this->inbound((array) $message, $phoneId));
                    $r === 'duplicate' ? $out['duplicates']++ : ($r === 'applied' ? $out['inbound']++ : null);
                }
            }
        }

        return $out;
    }

    private function claim(string $kind, string $key, ?string $ref): bool
    {
        return DB::table('whatsapp_webhook_events')->insertOrIgnore(['id' => Str::uuid7()->toString(), 'event_key' => hash('sha256', $key), 'kind' => $kind, 'provider_ref' => $ref, 'received_at' => now()]) === 1;
    }

    /** @param  array<string, mixed>  $s */
    private function status(array $s): string
    {
        $ref = (string) ($s['id'] ?? '');
        $status = strtolower((string) ($s['status'] ?? ''));

        if ($ref === '' || ! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return 'ignored';
        }

        if (! $this->claim('status', "status|{$ref}|{$status}|".($s['timestamp'] ?? ''), $ref)) {
            return 'duplicate';
        }

        $companyId = $this->tenant->withoutTenancy(fn () => DB::table('whatsapp_messages')->where('provider_ref', $ref)->value('company_id')
            ?? DB::table('notification_logs')->where('channel', 'whatsapp')->where('provider_ref', $ref)->value('company_id')
            ?? DB::table('report_deliveries')->where('provider_ref', $ref)->value('company_id'));

        if ($companyId === null) {
            return 'ignored'; // not ours (another environment on the same number) - acknowledged, nothing to update
        }

        $at = isset($s['timestamp']) && is_numeric($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp']) : now();
        $err = (array) (($s['errors'][0] ?? null) ?: []);
        $code = isset($err['code']) ? (string) $err['code'] : null;
        $reason = FailureReasons::describe($code, (string) ($err['error_data']['details'] ?? $err['message'] ?? $err['title'] ?? ''));

        $this->tenant->runAs((string) $companyId, null, function () use ($ref, $status, $at, $code, $reason): void {
            $this->applyToMessage($ref, $status, $at, $code, $reason);
            $this->applyToLog($ref, $status, $at, $code, $reason);
            $this->applyToDelivery($ref, $status, $at, $reason);
        });

        return 'applied';
    }

    private function applyToMessage(string $ref, string $status, Carbon $at, ?string $code, string $reason): void
    {
        $m = WhatsAppMessage::query()->where('provider_ref', $ref)->first();

        if ($m === null) {
            return;
        }

        $current = self::RANK[$m->status] ?? null;
        $attrs = ['provider_status' => $status];

        if ($status === 'failed') {
            if ($current !== null && $current >= self::RANK['delivered']) {
                return; // a failure receipt cannot undo a delivery
            }
            $attrs += ['status' => 'failed', 'error_code' => $code, 'error' => $reason, 'failed_at' => $at];
        } else {
            if ($m->status === 'failed' && $status === 'sent') {
                return;
            }
            if ($current === null || self::RANK[$status] > $current) {
                $attrs['status'] = $status;
            }
            $attrs += match ($status) {
                'sent' => ['sent_at' => $m->sent_at ?? $at],
                'delivered' => ['delivered_at' => $m->delivered_at ?? $at, 'sent_at' => $m->sent_at ?? $at],
                'read' => ['read_at' => $m->read_at ?? $at, 'delivered_at' => $m->delivered_at ?? $at, 'sent_at' => $m->sent_at ?? $at],
            };
            if ($m->status === 'failed') {
                $attrs += ['error' => null, 'error_code' => null]; // a delivery after an earlier "failed" wins (receipts can arrive out of order)
            }
        }

        $m->forceFill($attrs)->save();
        $this->audit->message($m, 'whatsapp_'.$status);
    }

    private function applyToLog(string $ref, string $status, Carbon $at, ?string $code, string $reason): void
    {
        $q = DB::table('notification_logs')->where('company_id', $this->tenant->companyId())->where('channel', 'whatsapp')->where('provider_ref', $ref);
        $log = (clone $q)->first(['status', 'delivered_at', 'read_at']);

        if ($log === null) {
            return;
        }

        $attrs = ['provider_status' => $status, 'updated_at' => now()];

        if ($status === 'failed') {
            if (in_array($log->status, ['delivered'], true)) {
                return;
            }
            $attrs += ['status' => 'failed', 'error' => $reason];
        } elseif ($status === 'delivered' || $status === 'read') {
            $attrs += ['status' => 'delivered', 'delivered_at' => $log->delivered_at ?? $at, 'error' => null] + ($status === 'read' ? ['read_at' => $log->read_at ?? $at] : []);
        } elseif ($log->status === 'queued') {
            $attrs += ['status' => 'sent'];
        }

        $q->update($attrs);
    }

    private function applyToDelivery(string $ref, string $status, Carbon $at, string $reason): void
    {
        $q = DB::table('report_deliveries')->where('company_id', $this->tenant->companyId())->where('provider_ref', $ref);
        $d = (clone $q)->first(['status', 'delivered_at']);

        if ($d === null) {
            return;
        }

        if ($status === 'failed' && $d->status !== 'delivered') {
            $q->update(['status' => 'failed', 'last_error' => $reason, 'next_retry_at' => null, 'updated_at' => now()]);
        } elseif ($status === 'delivered' || $status === 'read') {
            $q->update(['status' => 'delivered', 'delivered_at' => $d->delivered_at ?? $at, 'last_error' => null, 'updated_at' => now()]);
        }
    }

    /** @param  array<string, mixed>  $m */
    private function inbound(array $m, string $phoneId): string
    {
        $id = (string) ($m['id'] ?? '');
        $from = preg_replace('/\D+/', '', (string) ($m['from'] ?? '')) ?? '';

        if ($id === '' || $from === '') {
            return 'ignored';
        }

        if (! $this->claim('inbound', "in|{$id}", $id)) {
            return 'duplicate';
        }

        $type = (string) ($m['type'] ?? 'text');
        $text = $type === 'text' ? (string) ($m['text']['body'] ?? '') : ($type === 'button' ? (string) ($m['button']['text'] ?? '') : '');
        $keyword = $this->optOuts->keyword($text);
        $companies = $this->candidateCompanies($phoneId);
        $contextRef = (string) ($m['context']['id'] ?? '');
        if ($keyword === 'out') {
            // a STOP also reaches the company that actually wrote to this recipient (the wamid being replied to, or any company holding an outbound to the number)
            $companies = array_values(array_unique([...$companies, ...$this->owningCompanies($contextRef, $from)]));
        }
        $at = isset($m['timestamp']) && is_numeric($m['timestamp']) ? Carbon::createFromTimestamp((int) $m['timestamp']) : now();

        foreach ($companies as $companyId) {
            $this->tenant->runAs($companyId, null, function () use ($companyId, $from, $keyword, $id, $type, $text, $at, $companies): void {
                $hash = PhoneNumber::hash($companyId, $from);
                $known = WhatsAppMessage::query()->where('direction', 'out')->where('recipient_hash', $hash)->exists();

                if ($keyword === 'out') {
                    $this->optOuts->optOut($companyId, $from, 'inbound');
                    $this->audit->event($companyId, 'whatsapp_opt_out');
                } elseif ($keyword === 'in') {
                    $this->optOuts->resume($companyId, $from);
                    $this->audit->event($companyId, 'whatsapp_opt_in');
                }

                // minimal inbound log: only for the company that has written to this number (or the only company on this sender)
                if ($known || count($companies) === 1) {
                    $row = new WhatsAppMessage([
                        'direction' => 'in', 'purpose' => $keyword === null ? 'inbound' : 'inbound_'.($keyword === 'out' ? 'stop' : 'start'),
                        'kind' => in_array($type, ['image', 'document'], true) ? $type : 'text', 'recipient_hash' => $hash, 'recipient_masked' => PhoneNumber::mask($from),
                        'recipient_encrypted' => $from, 'status' => 'received', 'provider_ref' => $id, 'provider_status' => $type,
                        'body_encrypted' => $text !== '' ? mb_substr($text, 0, 500) : '['.$type.']', 'created_at' => $at,
                    ]);
                    $row->save();
                }
            });
        }

        return 'applied';
    }

    /** @return list<string> */
    private function candidateCompanies(string $phoneId): array
    {
        return $this->tenant->withoutTenancy(function () use ($phoneId): array {
            // the platform's own sender id can never be claimed by a tenant row (validated on save, unique-indexed); ignore any legacy claim
            $platform = array_filter([(string) config('whatsapp.phone_number_id'), (string) config('reports.whatsapp.phone_number_id')]);
            $own = $phoneId === '' || in_array($phoneId, $platform, true) ? [] : WhatsAppSetting::query()->where('phone_number_id', $phoneId)->pluck('company_id')->all();

            return array_map('strval', $own !== [] ? $own : WhatsAppSetting::query()->whereNull('phone_number_id')->pluck('company_id')->all());
        });
    }

    /** @return list<string> companies that sent the replied-to message, or hold an outbound message to this number */
    private function owningCompanies(string $contextRef, string $from): array
    {
        return $this->tenant->withoutTenancy(function () use ($contextRef, $from): array {
            $ids = [];
            if ($contextRef !== '') {
                $ids = DB::table('whatsapp_messages')->where('direction', 'out')->where('provider_ref', $contextRef)->pluck('company_id')->all();
            }
            foreach (DB::table('whatsapp_settings')->pluck('company_id') as $companyId) {
                if (DB::table('whatsapp_messages')->where('company_id', $companyId)->where('direction', 'out')->where('recipient_hash', PhoneNumber::hash((string) $companyId, $from))->exists()) {
                    $ids[] = $companyId;
                }
            }

            return array_values(array_unique(array_map('strval', $ids)));
        });
    }
}
