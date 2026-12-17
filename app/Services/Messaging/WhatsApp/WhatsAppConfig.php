<?php

namespace App\Services\Messaging\WhatsApp;

/** Reads config/whatsapp.php (falling back to the older reports.whatsapp.* keys). Secrets are only ever returned to code, never to the UI. */
class WhatsAppConfig
{
    public function token(): ?string
    {
        return $this->val('whatsapp.access_token', 'reports.whatsapp.token');
    }

    public function phoneNumberId(): ?string
    {
        return $this->val('whatsapp.phone_number_id', 'reports.whatsapp.phone_number_id');
    }

    public function businessAccountId(): ?string
    {
        return $this->val('whatsapp.business_account_id');
    }

    public function appSecret(): ?string
    {
        return $this->val('whatsapp.app_secret');
    }

    public function verifyToken(): ?string
    {
        return $this->val('whatsapp.verify_token');
    }

    public function apiVersion(): string
    {
        return (string) ($this->val('whatsapp.api_version', 'reports.whatsapp.api_version') ?? 'v22.0');
    }

    public function baseUrl(): string
    {
        return rtrim((string) ($this->val('whatsapp.base_url', 'reports.whatsapp.base_url') ?? 'https://graph.facebook.com'), '/');
    }

    public function timeout(): int
    {
        return max(3, (int) config('whatsapp.timeout', 15));
    }

    public function defaultCountryCode(): string
    {
        return (string) ($this->val('whatsapp.default_country_code', 'reports.whatsapp.default_country_code') ?? '92');
    }

    /** Both credentials needed to send exist. */
    public function hasSendKeys(): bool
    {
        return $this->token() !== null && $this->phoneNumberId() !== null;
    }

    /** The owner did not switch it off (WHATSAPP_ENABLED=false or WHATSAPP_PROVIDER=link). */
    public function allowed(): bool
    {
        return config('whatsapp.enabled') !== false && config('whatsapp.provider') !== 'link';
    }

    /** True when messages go through the Cloud API; false = only the wa.me click-to-chat link. */
    public function cloudActive(): bool
    {
        return $this->allowed() && $this->hasSendKeys();
    }

    /**
     * .env names still missing for a working integration.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $m = [];
        foreach ([
            'WHATSAPP_ACCESS_TOKEN' => $this->token(), 'WHATSAPP_PHONE_NUMBER_ID' => $this->phoneNumberId(), 'WHATSAPP_BUSINESS_ACCOUNT_ID' => $this->businessAccountId(),
            'WHATSAPP_APP_SECRET' => $this->appSecret(), 'WHATSAPP_VERIFY_TOKEN' => $this->verifyToken(),
        ] as $name => $value) {
            if ($value === null) {
                $m[] = $name;
            }
        }

        return $m;
    }

    public function dailyCap(): int
    {
        return max(0, (int) config('whatsapp.daily_cap', 1000));
    }

    /** Remove any secret from text that may be shown or logged (provider error messages, exception texts). */
    public function scrub(string $text): string
    {
        foreach ([$this->token(), $this->appSecret(), $this->verifyToken()] as $secret) {
            if ($secret !== null && strlen($secret) >= 6) {
                $text = str_replace($secret, '***', $text);
            }
        }

        return $text;
    }

    private function val(string $key, ?string $legacy = null): ?string
    {
        $v = config($key);

        if (($v === null || $v === '') && $legacy !== null) {
            $v = config($legacy);
        }

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
