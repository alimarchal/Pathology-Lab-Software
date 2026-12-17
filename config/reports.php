<?php

use App\Services\Reports\Delivery\LogSmsProvider;

/*
| Printed reports, verification links and delivery. Everything here can be changed from .env; nothing needs code.
*/
return [
    /* Private disk for logos / signatures read while rendering. Falls back to lab.disks.private, then "local". */
    'assets_disk' => env('REPORTS_ASSETS_DISK'),

    /* mPDF scratch directory (compiled font metrics, image cache). Must be writable by the PHP user. */
    'temp_dir' => env('REPORTS_PDF_TEMP', storage_path('framework/mpdf')),

    'verify' => [
        /* A QR code on a printed report must stay scannable for years. */
        'ttl_years' => (int) env('REPORTS_VERIFY_TTL_YEARS', 10),
        /* Public /verify routes: attempts per minute per IP (the token itself also locks after 5 wrong answers). */
        'per_minute' => (int) env('REPORTS_VERIFY_PER_MINUTE', 20),
    ],

    'share' => [
        /* Secure link sent to the patient (e-mail / SMS / WhatsApp) expires after this many days. */
        'ttl_days' => (int) env('REPORTS_SHARE_TTL_DAYS', 30),
        /* How long after a correct PIN/DOB the browser may keep downloading without asking again. */
        'grant_minutes' => (int) env('REPORTS_SHARE_GRANT_MINUTES', 15),
    ],

    'delivery' => [
        'tries' => (int) env('REPORTS_DELIVERY_TRIES', 5),
        /* seconds between attempts */
        'backoff' => [60, 300, 900, 3600],
    ],

    /* Official WhatsApp Business Cloud API (Meta). Leave the token empty to keep only the click-to-send wa.me button. */
    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'template' => env('WHATSAPP_TEMPLATE', 'report_ready'),
        'language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v22.0'),
        'base_url' => env('WHATSAPP_BASE_URL', 'https://graph.facebook.com'),
        'timeout' => 15,
        /* country calling code added to national numbers that start with 0 (Pakistan by default) */
        'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '92'),
    ],

    /* SMS provider: "log" (stub, writes to the log without the message body) until a gateway driver is plugged in. */
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'sender' => env('SMS_SENDER'),
        /* class implementing App\Services\Reports\Delivery\SmsProvider (bound through the container) */
        'provider_class' => env('SMS_PROVIDER_CLASS', LogSmsProvider::class),
    ],

    /* Printable tables (generic list/report PDF). */
    'print' => [
        'max_rows' => (int) env('REPORTS_PRINT_MAX_ROWS', 5000),
    ],
];
