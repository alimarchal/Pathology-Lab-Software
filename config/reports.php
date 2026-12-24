<?php

use App\Services\Sms\SmsGatewayProvider;

/*
| Printed reports, verification links and delivery. Everything here can be changed from .env; nothing needs code.
*/
return [
    /* Private disk for logos / signatures read while rendering. Falls back to lab.disks.private, then "local". */
    'assets_disk' => env('REPORTS_ASSETS_DISK'),

    /* mPDF scratch directory (compiled font metrics, image cache). Must be writable by the PHP user. */
    'temp_dir' => env('REPORTS_PDF_TEMP', storage_path('framework/mpdf')),

    /* HarfBuzz `hb-view`, which joins the letters of Noto Nastaliq Urdu and Gulzar for PDFs (package libharfbuzz-bin). Empty = look for it; `off` = never use it. */
    'hb_view' => env('REPORTS_HB_VIEW', ''),

    'verify' => [
        /* A QR code on a printed report must stay scannable for years. */
        'ttl_years' => (int) env('REPORTS_VERIFY_TTL_YEARS', 10),
        /* Public /verify routes: attempts per minute per IP (the token itself also locks after 5 wrong answers). */
        'per_minute' => (int) env('REPORTS_VERIFY_PER_MINUTE', 20),
        /* Wrong date-of-birth / PIN proofs a single link tolerates over its whole life (never reset); past it the link stays locked until it expires. */
        'lifetime_attempts' => (int) env('REPORTS_VERIFY_LIFETIME_ATTEMPTS', 30),
    ],

    /* Printed QR code (bacon/bacon-qr-code, vector SVG). ecc: L|M|Q|H. A module is module_dots printer dots of 1/600 inch
       (12 = 0.508 mm, a whole pixel count at 150/300/600 dpi); long URLs shrink it down to min_dots and/or switch to M to stay within max_mm. */
    'qr' => [
        'ecc' => env('REPORTS_QR_ECC', 'Q'),
        'module_dots' => (int) env('REPORTS_QR_MODULE_DOTS', 12),
        'min_dots' => (int) env('REPORTS_QR_MIN_DOTS', 10),
        'max_mm' => (float) env('REPORTS_QR_MAX_MM', 25),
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

    /* SMS: SmsGatewayProvider picks the driver from config/sms.php (SMS_DRIVER=log stub by default, or http). Details: docs/guides/sms.md */
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'sender' => env('SMS_SENDER'),
        /* class implementing App\Services\Reports\Delivery\SmsProvider (bound through the container) */
        'provider_class' => env('SMS_PROVIDER_CLASS', SmsGatewayProvider::class),
    ],

    /* Printable tables (generic list/report PDF). */
    'print' => [
        'max_rows' => (int) env('REPORTS_PRINT_MAX_ROWS', 5000),
    ],
];
