<?php

/*
| WhatsApp Business Cloud API (Meta). Everything is set from .env; see docs/whatsapp-setup.md.
| Without keys the app keeps working with the wa.me click-to-chat link (WHATSAPP_PROVIDER=link, or any key missing).
| Secrets (token, app secret, verify token) live ONLY here / in .env: they are never stored in the database and never shown in the UI.
*/
return [
    /* null (not set in .env) = on as soon as the keys are present; false = off even with keys */
    'enabled' => env('WHATSAPP_ENABLED') === null ? null : filter_var(env('WHATSAPP_ENABLED'), FILTER_VALIDATE_BOOLEAN),

    /* cloud = send through the Cloud API (needs the keys below); link = only the wa.me click-to-chat button */
    'provider' => env('WHATSAPP_PROVIDER'),

    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    /* permanent System User token. WHATSAPP_TOKEN is the older name and still works. */
    'access_token' => env('WHATSAPP_ACCESS_TOKEN', env('WHATSAPP_TOKEN')),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    'api_version' => env('WHATSAPP_API_VERSION', 'v22.0'),
    'base_url' => env('WHATSAPP_BASE_URL', 'https://graph.facebook.com'),
    'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),

    /* country calling code added to national numbers (0300... -> 92300...) */
    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '92'),

    /* queued sends: attempts, seconds between attempts, global send rate (Meta allows ~80 messages/s; stay far below) */
    'tries' => (int) env('WHATSAPP_TRIES', 5),
    'backoff' => [30, 120, 600, 3600],
    'rate_per_minute' => (int) env('WHATSAPP_RATE_PER_MINUTE', 300),

    /* messages a company may send per calendar day (company settings can lower or raise it). 0 = unlimited. */
    'daily_cap' => (int) env('WHATSAPP_DAILY_CAP', 1000),

    /* a free-form (non-template) reply is allowed this many hours after the patient's last message */
    'session_window_hours' => 24,

    /* inbound texts that switch WhatsApp off / on for that number (compared after trimming, upper-casing, removing punctuation) */
    'opt_out_keywords' => ['STOP', 'STOPALL', 'STOP ALL', 'UNSUBSCRIBE', 'OPTOUT', 'OPT OUT', 'CANCEL', 'بند', 'بند کریں'],
    'opt_in_keywords' => ['START', 'UNSTOP', 'SUBSCRIBE', 'OPTIN', 'OPT IN', 'شروع'],

    /* Webhook: attempts per minute per IP (Meta retries; a forged signature is rejected before any work is done) */
    'webhook_per_minute' => (int) env('WHATSAPP_WEBHOOK_PER_MINUTE', 600),

    /* Default template names (each company can rename them in Settings > Integrations to match what Meta approved). */
    'templates' => [
        'report_ready' => env('WHATSAPP_TEMPLATE', 'report_ready'),
        'report_document' => 'report_document',
        'report_amended' => 'report_amended',
        'appointment_confirmation' => 'appointment_confirmation',
        'appointment_reminder' => 'appointment_reminder',
        'payment_receipt' => 'payment_receipt',
        'due_balance' => 'due_balance',
        'portal_login' => 'portal_login',
    ],
    /* language codes as Meta spells them for the English / Urdu version of every template */
    'languages' => ['en' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en'), 'ur' => 'ur'],
];
