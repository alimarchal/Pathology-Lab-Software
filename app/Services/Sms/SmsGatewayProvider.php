<?php

namespace App\Services\Sms;

use App\Services\Reports\Delivery\LogSmsProvider;
use App\Services\Reports\Delivery\SmsProvider;
use App\Support\Tenancy\CurrentTenant;

/**
 * The SmsProvider the application uses by default. Picks the driver (log stub until SMS_DRIVER=http is configured), then applies the company's
 * rules: SMS switched off, number opted out, company sender id. Every SMS (report links, appointment reminders, test sends) passes through here.
 */
class SmsGatewayProvider implements SmsProvider
{
    public function __construct(
        private readonly HttpSmsProvider $http,
        private readonly LogSmsProvider $log,
        private readonly SmsSettings $settings,
        private readonly SmsOptOuts $optOuts,
        private readonly CurrentTenant $tenant,
    ) {}

    public static function httpConfigured(): bool
    {
        return config('sms.driver') === 'http' && trim((string) config('sms.http.url')) !== '';
    }

    public function send(string $to, string $message): ?string
    {
        $number = SmsNumber::parse($to);
        $company = $this->tenant->companyId();

        if ($company !== null) {
            if (! $this->settings->enabled($company)) {
                throw new SmsRejected('SMS sending is switched off for this laboratory (Settings > SMS gateway).');
            }

            if ($this->optOuts->isOptedOut($company, $number['digits'])) {
                throw new SmsOptedOut;
            }
        }

        if (! self::httpConfigured()) {
            return $this->log->send($number['digits'], $message);
        }

        return $this->http->send($number['digits'], $message, $this->settings->sender($company));
    }
}
