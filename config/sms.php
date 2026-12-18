<?php

/*
| SMS gateway. Default driver "log" writes nothing but a count to the log (no number, no text). Set SMS_DRIVER=http and the SMS_HTTP_* keys to send
| through any provider that has an HTTP API (see docs/guides/sms.md). Keys and URLs live in .env only; the Settings screen never shows a secret.
|
| Placeholders usable in the URL, headers and body template:
|   {to}  number in SMS_HTTP_NUMBER_FORMAT      {to_digits} 923001234567      {to_e164} +923001234567      {to_national} 03001234567
|   {message}  the text      {sender}  the sender id (company setting, else SMS_SENDER)
| The value is escaped for where it is used (JSON string, form field or URL), so a message with quotes or Urdu text cannot break the request.
*/
return [
    'driver' => env('SMS_DRIVER', 'log'),

    /* Default sender id / mask; each company can set its own in Settings > SMS gateway. */
    'sender' => env('SMS_SENDER'),

    /* Country calling code added to numbers typed with a leading 0 (Pakistan). */
    'default_country_code' => env('SMS_DEFAULT_COUNTRY_CODE', '92'),

    'http' => [
        'url' => env('SMS_HTTP_URL'),
        'method' => strtoupper((string) env('SMS_HTTP_METHOD', 'POST')),
        /* json | form (urlencoded body) | none (GET: everything is in the URL) */
        'body_format' => env('SMS_HTTP_BODY_FORMAT', 'json'),
        'body' => env('SMS_HTTP_BODY', '{"to":"{to}","message":"{message}","sender":"{sender}"}'),
        /* JSON object {"Authorization":"Bearer ..."} or lines "Name: value" separated by | */
        'headers' => env('SMS_HTTP_HEADERS'),
        'number_format' => env('SMS_HTTP_NUMBER_FORMAT', 'digits'),

        /* success = status code in this list/range AND (optional) a JSON path equal to one of the listed values (empty value = path must be truthy) */
        'success_status' => env('SMS_HTTP_SUCCESS_STATUS', '200-299'),
        'success_json_path' => env('SMS_HTTP_SUCCESS_JSON_PATH'),
        'success_json_value' => env('SMS_HTTP_SUCCESS_JSON_VALUE'),
        'message_id_path' => env('SMS_HTTP_MESSAGE_ID_PATH'),
        'error_path' => env('SMS_HTTP_ERROR_PATH'),

        'timeout' => (int) env('SMS_HTTP_TIMEOUT', 10),
        'connect_timeout' => (int) env('SMS_HTTP_CONNECT_TIMEOUT', 5),
        /* attempts inside one send (connection errors, 408, 425, 429, 5xx); the queue then retries with reports.delivery.backoff */
        'tries' => (int) env('SMS_HTTP_TRIES', 3),
        'backoff_ms' => [500, 1500],
        /* true only for a gateway on your own network / this machine (http allowed, private addresses allowed). Public gateways need https. */
        'allow_private_hosts' => (bool) env('SMS_ALLOW_PRIVATE_HOSTS', false),
    ],

    /* Message texts. {hint} is the "enter the date of birth / PIN" line. Companies may override these in Settings. */
    'templates' => [
        'en' => [
            'report_ready' => "{lab}: your report {report} is ready. Open it here: {link}\n{hint}",
            'report_bundle' => "{lab}: your {count} reports are ready. Open them all here: {link}\n{hint}",
            'test' => '{lab}: this is a test message from your laboratory system.',
        ],
        'ur' => [
            'report_ready' => "{lab}: آپ کی رپورٹ {report} تیار ہے۔ یہاں کھولیں: {link}\n{hint}",
            'report_bundle' => "{lab}: آپ کی {count} رپورٹیں تیار ہیں۔ سب یہاں کھولیں: {link}\n{hint}",
            'test' => '{lab}: یہ آپ کے لیب سسٹم کی جانب سے آزمائشی پیغام ہے۔',
        ],
    ],

    'max_template_chars' => 480,
];
