<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Platform\NotificationLog;
use App\Services\AuditLogger;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use App\Services\Reports\Delivery\SmsProvider;
use App\Services\Sms\ProviderRef;
use App\Services\Sms\SmsGatewayProvider;
use App\Services\Sms\SmsLength;
use App\Services\Sms\SmsNumber;
use App\Services\Sms\SmsOptOuts;
use App\Services\Sms\SmsRejected;
use App\Services\Sms\SmsSettings;
use App\Services\Sms\SmsTemplates;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > SMS gateway: what is configured (never a secret), the company's sender id and texts, a test send, the opt-out list and recent messages. */
class SmsController extends Controller
{
    public function __construct(private readonly SmsSettings $settings, private readonly SmsTemplates $templates, private readonly SmsOptOuts $optOuts) {}

    public function page(): Response
    {
        return Inertia::render('Integrations/Sms');
    }

    public function status(): JsonResponse
    {
        return response()->json(['data' => $this->payload()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'sender_id' => ['nullable', 'string', 'max:15', 'regex:'.SmsSettings::SENDER_RULE],
            'templates' => ['nullable', 'array'], 'templates.*' => ['nullable', 'array'], 'templates.*.*' => ['nullable', 'string', 'max:2000'],
        ], ['sender_id.regex' => 'The sender id is 3 to 15 letters, digits, spaces, dots, dashes or underscores.']);

        $clean = $this->templates->validate((array) ($data['templates'] ?? []));
        $this->settings->save($data['sender_id'] ?? null, (bool) $data['enabled'], $clean);
        app(AuditLogger::class)->custom($this->company(), app(CurrentTenant::class)->branchId(), 'custom', 'sms_settings', $this->company(), null, ['action' => 'sms_settings_changed', 'enabled' => (bool) $data['enabled'], 'sender_id' => $data['sender_id'] ?? null, 'templates_customised' => array_keys($clean)]);

        return response()->json(['message' => 'SMS settings saved.', 'data' => $this->payload()]);
    }

    /** Send one message to a number typed by staff, through the same provider real reports use. Recorded in notification_logs; no patient data. */
    public function test(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30'], 'locale' => ['required', 'in:en,ur']]);
        $company = $this->company();

        try {
            $number = SmsNumber::parse($data['phone']);
        } catch (SmsRejected $e) {
            throw ValidationException::withMessages(['phone' => $e->getMessage()]);
        }

        $lab = (string) DB::table('companies')->where('id', $company)->value('name');
        $text = $this->templates->render('test', $data['locale'], ['lab' => $lab], $company);
        $size = SmsLength::estimate($text);

        $log = NotificationLog::query()->create([
            'branch_id' => app(CurrentTenant::class)->branchId(), 'channel' => 'sms', 'recipient' => SmsNumber::mask($number['digits']), 'template' => 'sms_test', 'subject' => 'SMS test',
            'body' => $text, 'status' => 'queued', 'attempts' => 1,
        ]);

        $provider = app((string) config('reports.sms.provider_class', SmsGatewayProvider::class));
        $result = ['ok' => false, 'status' => 'failed', 'error' => null, 'provider_ref' => null];

        try {
            if (! $provider instanceof SmsProvider) {
                throw new SmsRejected('The SMS provider is not configured correctly.');
            }

            $ref = $provider->send($number['digits'], $text);
            $log->forceFill(['status' => 'sent', 'sent_at' => now(), 'provider_ref' => ProviderRef::unique($log, $ref), 'provider_status' => 'accepted'])->save();
            $result = ['ok' => true, 'status' => 'sent', 'error' => null, 'provider_ref' => $ref];
        } catch (RetryableDeliveryException $e) {
            $log->forceFill(['status' => 'failed', 'error' => $e->getMessage(), 'provider_status' => 'unavailable'])->save();
            $result['error'] = $e->getMessage();
        } catch (SmsRejected $e) {
            $log->forceFill(['status' => 'failed', 'error' => $e->getMessage(), 'provider_status' => 'rejected'])->save();
            $result['error'] = $e->getMessage();
        }

        app(AuditLogger::class)->custom($company, app(CurrentTenant::class)->branchId(), 'custom', 'sms_settings', $company, null, ['action' => 'sms_test_sent', 'ok' => $result['ok'], 'to' => SmsNumber::mask($number['digits'])]);

        $data = $result + ['to' => SmsNumber::mask($number['digits']), 'mode' => SmsGatewayProvider::httpConfigured() ? 'http' : 'log', 'text' => $text] + $size;

        // a failure keeps the same detail under `context`, which the front-end error type exposes
        return response()->json($result['ok'] ? ['data' => $data] : ['message' => (string) $result['error'], 'data' => $data, 'context' => $data], $result['ok'] ? 200 : 422);
    }

    public function addOptOut(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30']]);

        try {
            $n = SmsNumber::parse($data['phone']);
        } catch (SmsRejected $e) {
            throw ValidationException::withMessages(['phone' => $e->getMessage()]);
        }

        $this->optOuts->optOut($this->company(), $n['digits'], 'staff');
        app(AuditLogger::class)->custom($this->company(), app(CurrentTenant::class)->branchId(), 'custom', 'sms_settings', $this->company(), null, ['action' => 'sms_opt_out_added', 'number' => SmsNumber::mask($n['digits'])]);

        return response()->json(['data' => $this->payload()], 201);
    }

    public function removeOptOut(string $id): JsonResponse
    {
        abort_unless($this->optOuts->resume($this->company(), $id), 404);
        app(AuditLogger::class)->custom($this->company(), app(CurrentTenant::class)->branchId(), 'custom', 'sms_settings', $this->company(), null, ['action' => 'sms_opt_out_removed']);

        return response()->json(['data' => $this->payload()]);
    }

    private function company(): string
    {
        return (string) app(CurrentTenant::class)->companyId();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $company = $this->company();
        $http = (array) config('sms.http');
        $url = trim((string) ($http['url'] ?? ''));
        $parts = $url !== '' ? parse_url(preg_replace('/\{\w+\}/', 'x', $url) ?? $url) : false;
        $set = fn (string $name, mixed $v) => ['name' => $name, 'set' => $v !== null && $v !== ''];

        return [
            'mode' => SmsGatewayProvider::httpConfigured() ? 'http' : 'log',
            'driver' => (string) config('sms.driver'),
            'gateway' => [
                'host' => is_array($parts) ? (($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '')) : null,
                'method' => (string) ($http['method'] ?? 'POST'), 'body_format' => (string) ($http['body_format'] ?? 'json'), 'number_format' => (string) ($http['number_format'] ?? 'digits'),
                'success_status' => (string) ($http['success_status'] ?? '200-299'), 'private_hosts_allowed' => (bool) ($http['allow_private_hosts'] ?? false),
                'timeout' => (int) ($http['timeout'] ?? 10), 'tries' => (int) ($http['tries'] ?? 3),
            ],
            'env' => [$set('SMS_DRIVER', config('sms.driver') === 'http' ? 'http' : null), $set('SMS_HTTP_URL', $url), $set('SMS_HTTP_HEADERS', $http['headers'] ?? null), $set('SMS_SENDER', config('sms.sender'))],
            'settings' => ['enabled' => $this->settings->enabled($company), 'sender_id' => $this->settings->ownSender($company), 'env_sender' => config('sms.sender') ?: null, 'effective_sender' => $this->settings->sender($company)],
            'templates' => ['defaults' => config('sms.templates'), 'effective' => $this->templates->effective($company), 'overrides' => $this->settings->templateOverrides($company), 'allowed' => SmsTemplates::ALLOWED, 'max' => (int) config('sms.max_template_chars', 480)],
            'opt_outs' => array_map(fn ($o) => ['id' => $o->id, 'phone' => $o->phone_masked, 'source' => $o->source, 'at' => $o->opted_out_at], $this->optOuts->active($company)),
            'recent' => NotificationLog::query()->where('channel', 'sms')->latest('created_at')->limit(12)
                ->get(['id', 'recipient', 'template', 'status', 'error', 'provider_status', 'attempts', 'created_at', 'sent_at'])->map(fn ($l) => ['id' => $l->id, 'to' => $l->recipient, 'template' => $l->template, 'status' => $l->status, 'error' => $l->error, 'provider_status' => $l->provider_status, 'attempts' => (int) $l->attempts, 'at' => $l->created_at?->toIso8601String()])->all(),
        ];
    }
}
