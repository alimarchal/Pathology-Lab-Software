<?php

/*
| Analyzer interface settings (addendum 27). Everything is overridable in .env; defaults are safe for a small single server.
*/
return [
    /* Largest raw message accepted from an instrument (HL7 with embedded base64 pictures can be several MB). */
    'max_message_bytes' => (int) env('ANALYZER_MAX_MESSAGE_BYTES', 12 * 1024 * 1024),

    'image' => [
        'max_bytes' => (int) env('ANALYZER_IMAGE_MAX_BYTES', 5 * 1024 * 1024),   // decoded size of ONE picture
        'max_px' => (int) env('ANALYZER_IMAGE_MAX_PX', 4096),                    // longest side; also caps decoder memory (decompression bombs)
        'min_px' => 16,
        'max_per_message' => 12,
    ],

    'listen' => [
        /* Interface the TCP listener binds to. Instruments live on the lab LAN, so the default is every interface; protect the ports with the
           per-instrument allowed-IP list below and the host firewall. Use 127.0.0.1 when a serial/LAN gateway runs on the same machine. */
        'host' => env('ANALYZER_LISTEN_HOST', '0.0.0.0'),
        /* An instrument with no allowed-IP list is refused unless this is true (not recommended). */
        'allow_any_ip' => (bool) env('ANALYZER_LISTEN_ALLOW_ANY_IP', false),
        'max_connections' => (int) env('ANALYZER_LISTEN_MAX_CONNECTIONS', 20),
        'idle_timeout' => (int) env('ANALYZER_LISTEN_IDLE_TIMEOUT', 120),         // seconds without a byte before the connection is closed
        'reload_every' => (int) env('ANALYZER_LISTEN_RELOAD_SECONDS', 30),        // how often new/changed instruments are picked up
    ],

    /* File-drop root: <root>/<company-prefix>/<instrument-code>/{inbox,processed,failed}. */
    'drop_root' => env('ANALYZER_DROP_ROOT', storage_path('app/analyzer-drop')),
    'drop_max_file_bytes' => (int) env('ANALYZER_DROP_MAX_FILE_BYTES', 12 * 1024 * 1024),
    'drop_stable_seconds' => 3,   // a file must not have changed for this long (the analyzer software may still be writing it)
];
