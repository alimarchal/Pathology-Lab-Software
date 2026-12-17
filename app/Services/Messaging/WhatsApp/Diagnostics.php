<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppSetting;

/**
 * Everything `php artisan whatsapp:check` and Settings > Integrations report: what is configured, what Meta says about the token, the number,
 * the business account, the webhook subscription and the approval status of every template. Pure data out; secrets never appear in it.
 *
 * @phpstan-type Check array{key: string, label: string, state: 'ok'|'warn'|'fail'|'skip', detail: string, fix: ?string}
 */
class Diagnostics
{
    private const BAD_TEMPLATE = ['REJECTED', 'PAUSED', 'DISABLED'];

    public function __construct(private readonly WhatsAppConfig $cfg, private readonly GraphClient $graph) {}

    /**
     * @return array{connected: bool, mode: string, checks: list<array<string, mixed>>, missing: list<string>, templates: list<array<string, mixed>>, phone: ?array<string, mixed>, webhook: array<string, mixed>}
     */
    public function run(?WhatsAppSetting $setting = null, bool $network = true): array
    {
        $setting ??= WhatsAppSetting::current();
        $persist = $setting->exists;
        $checks = [];
        $add = function (string $key, string $label, string $state, string $detail, ?string $fix = null) use (&$checks): void {
            $checks[] = ['key' => $key, 'label' => $label, 'state' => $state, 'detail' => $this->cfg->scrub($detail), 'fix' => $fix];
        };

        $missing = $this->cfg->missing();
        $phone = null;
        $templates = [];

        // ---- .env (no network)
        if (config('whatsapp.enabled') === false) {
            $add('enabled', 'Switched on', 'fail', 'WHATSAPP_ENABLED=false: sending is off, only the wa.me link works.', 'Set WHATSAPP_ENABLED=true in .env');
        } elseif (config('whatsapp.provider') === 'link') {
            $add('enabled', 'Switched on', 'fail', 'WHATSAPP_PROVIDER=link: only the wa.me click-to-chat link is used.', 'Set WHATSAPP_PROVIDER=cloud in .env');
        } else {
            $add('enabled', 'Switched on', 'ok', 'Cloud API sending is allowed.');
        }

        $labels = [
            'WHATSAPP_ACCESS_TOKEN' => 'Access token', 'WHATSAPP_PHONE_NUMBER_ID' => 'Phone number ID', 'WHATSAPP_BUSINESS_ACCOUNT_ID' => 'Business account ID',
            'WHATSAPP_APP_SECRET' => 'App secret (webhook signature)', 'WHATSAPP_VERIFY_TOKEN' => 'Webhook verify token',
        ];
        foreach ($labels as $env => $label) {
            in_array($env, $missing, true)
                ? $add('env.'.strtolower($env), $label, 'fail', "{$env} is empty.", "Add {$env}=... to .env")
                : $add('env.'.strtolower($env), $label, 'ok', 'Set (hidden).');
        }

        if (! preg_match('/^v\d{1,2}\.\d$/', $this->cfg->apiVersion())) {
            $add('api_version', 'API version', 'warn', 'WHATSAPP_API_VERSION should look like v22.0.', 'Set WHATSAPP_API_VERSION=v22.0');
        }

        $webhookUrl = route('webhooks.whatsapp');
        $https = str_starts_with($webhookUrl, 'https://');
        $add('webhook.url', 'Webhook URL', $https ? 'ok' : 'warn', $https ? $webhookUrl : $webhookUrl.' is not https. Meta only accepts a public https address.', $https ? null : 'Set APP_URL to your https address');

        // ---- Meta (network)
        $canAsk = $this->cfg->hasSendKeys();

        if (! $network || ! $canAsk) {
            $add('meta', 'Meta connection', 'skip', $canAsk ? 'Not asked (offline mode).' : 'Add the access token and phone number ID first.');
        } else {
            $phone = $this->checkNumber($add);
            $this->checkAccount($add);
            $templates = $this->checkTemplates($add, $setting);
        }

        $hasFail = collect($checks)->contains(fn ($c) => $c['state'] === 'fail');
        $connected = ! $hasFail && $this->cfg->cloudActive();

        $result = [
            'connected' => $connected, 'mode' => $this->cfg->cloudActive() ? 'cloud' : 'link', 'checks' => $checks, 'missing' => $missing, 'templates' => $templates, 'phone' => $phone,
            'webhook' => ['url' => $webhookUrl, 'https' => $https, 'verify_token_set' => $this->cfg->verifyToken() !== null, 'app_secret_set' => $this->cfg->appSecret() !== null],
        ];

        if ($network && $canAsk && $persist) {
            $setting->forceFill(['last_check_at' => now(), 'last_check' => ['connected' => $connected, 'checks' => $checks, 'templates' => $templates, 'phone' => $phone]])->save();
        }

        return $result;
    }

    /** @param  callable(string, string, string, string, ?string=): void  $add */
    private function checkNumber(callable $add): ?array
    {
        $r = $this->graph->get($this->cfg->phoneNumberId(), ['fields' => 'display_phone_number,verified_name,quality_rating,name_status,code_verification_status']);

        if ($r['offline']) {
            $add('meta.number', 'Phone number', 'warn', 'Could not reach Meta (no internet?). Messages stay queued and go out when the connection is back.');

            return null;
        }

        if (! $r['ok']) {
            $code = (int) ($r['json']['error']['code'] ?? 0);
            $add('meta.token', 'Access token', $code === 190 ? 'fail' : 'warn', $code === 190 ? 'Meta says the token is invalid or expired.' : 'Meta refused the request (code '.$code.'): '.mb_substr((string) ($r['json']['error']['message'] ?? 'HTTP '.$r['status']), 0, 160),
                $code === 190 ? 'Create a new permanent System User token and set WHATSAPP_ACCESS_TOKEN' : 'Check that WHATSAPP_PHONE_NUMBER_ID is the Phone number ID (not the phone number) and that the token has whatsapp_business_messaging');
            $add('meta.number', 'Phone number', 'fail', 'Could not read the phone number.', 'Check WHATSAPP_PHONE_NUMBER_ID in Meta > WhatsApp > API Setup');

            return null;
        }

        $j = $r['json'];
        $add('meta.token', 'Access token', 'ok', 'Accepted by Meta.');
        $add('meta.number', 'Phone number', 'ok', trim(($j['display_phone_number'] ?? '').' '.($j['verified_name'] ?? '').' (quality '.($j['quality_rating'] ?? 'unknown').')'));

        return ['display' => $j['display_phone_number'] ?? null, 'verified_name' => $j['verified_name'] ?? null, 'quality' => $j['quality_rating'] ?? null, 'name_status' => $j['name_status'] ?? null];
    }

    /** @param  callable(string, string, string, string, ?string=): void  $add */
    private function checkAccount(callable $add): void
    {
        $waba = $this->cfg->businessAccountId();

        if ($waba === null) {
            $add('meta.account', 'Business account', 'skip', 'WHATSAPP_BUSINESS_ACCOUNT_ID is missing, so templates cannot be checked.');

            return;
        }

        $r = $this->graph->get($waba, ['fields' => 'name']);

        if ($r['offline']) {
            return;
        }

        $r['ok']
            ? $add('meta.account', 'Business account', 'ok', (string) ($r['json']['name'] ?? 'Found.'))
            : $add('meta.account', 'Business account', 'fail', 'Meta could not open this business account (code '.(int) ($r['json']['error']['code'] ?? 0).').', 'Check WHATSAPP_BUSINESS_ACCOUNT_ID (WhatsApp Business Account ID) and that the System User has access to it');

        $s = $this->graph->get($waba.'/subscribed_apps');

        if ($s['ok']) {
            $s['json']['data'] ?? [] ? $add('meta.subscription', 'Webhook subscription', 'ok', 'Your app is subscribed to this business account.')
                : $add('meta.subscription', 'Webhook subscription', 'warn', 'No app is subscribed to this business account: delivery receipts and STOP replies will not arrive.', 'In Meta > WhatsApp > Configuration set the Callback URL and subscribe to "messages"');
        }
    }

    /**
     * @param  callable(string, string, string, string, ?string=): void  $add
     * @return list<array<string, mixed>>
     */
    private function checkTemplates(callable $add, WhatsAppSetting $setting): array
    {
        $waba = $this->cfg->businessAccountId();

        if ($waba === null) {
            return [];
        }

        $found = [];
        $path = $waba.'/message_templates';
        $query = ['fields' => 'name,status,language,category,rejected_reason', 'limit' => 200];

        for ($page = 0; $page < 5; $page++) {
            $r = $this->graph->get($path, $query);

            if (! $r['ok']) {
                if (! $r['offline']) {
                    $add('meta.templates', 'Templates', 'fail', 'Could not list templates (code '.(int) ($r['json']['error']['code'] ?? 0).').', 'The token needs the whatsapp_business_management permission');
                }

                return [];
            }

            foreach ($r['json']['data'] ?? [] as $t) {
                $found[strtolower((string) ($t['name'] ?? '')).'|'.strtolower((string) ($t['language'] ?? ''))] = ['status' => strtoupper((string) ($t['status'] ?? '')), 'reason' => $t['rejected_reason'] ?? null];
            }

            $after = $r['json']['paging']['cursors']['after'] ?? null;

            if (! ($r['json']['paging']['next'] ?? null) || $after === null) {
                break;
            }

            $query['after'] = $after;
        }

        $rows = [];
        $problems = 0;

        foreach (TemplateCatalog::purposes() as $purpose) {
            foreach (['en', 'ur'] as $locale) {
                $tpl = TemplateCatalog::resolve($purpose, $locale, $setting);
                $hit = $found[strtolower($tpl['name']).'|'.strtolower($tpl['language'])] ?? null;
                $status = $hit['status'] ?? 'MISSING';
                $rows[] = ['purpose' => $purpose, 'locale' => $locale, 'name' => $tpl['name'], 'language' => $tpl['language'], 'status' => $status, 'reason' => $hit['reason'] ?? null];

                if ($locale === 'en' && ($status === 'MISSING' || in_array($status, self::BAD_TEMPLATE, true))) {
                    $problems++;
                }
            }
        }

        $pending = collect($rows)->where('locale', 'en')->where('status', 'PENDING')->count();
        $approved = collect($rows)->where('locale', 'en')->where('status', 'APPROVED')->count();
        $total = count(TemplateCatalog::purposes());
        $detail = "{$approved} of {$total} English templates approved".($pending ? ", {$pending} waiting for Meta" : '').'.';
        $add('meta.templates', 'Templates', $problems > 0 ? 'fail' : ($approved < $total ? 'warn' : 'ok'), $detail,
            $problems > 0 ? 'Create the missing / rejected templates in Meta (exact texts are shown in Settings > Integrations and docs/whatsapp-setup.md)' : null);

        return $rows;
    }
}
