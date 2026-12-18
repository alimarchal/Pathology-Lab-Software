<?php

/*
 * Broadcasting is OFF by default (LAB_REALTIME=false, BROADCAST_CONNECTION=null). The stored (database) notifications are always written and
 * the bell polls /lab/notifications/unread-count, so nothing depends on a websocket server.
 * To enable Reverb: composer require laravel/reverb, set LAB_REALTIME=true, BROADCAST_CONNECTION=reverb and the REVERB_* values (see docs/deploy.md).
 */
return [
    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_HOST'),
                'port' => env('REVERB_PORT', 443),
                'scheme' => env('REVERB_SCHEME', 'https'),
                'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
            ],
            'client_options' => [],
        ],
        'log' => ['driver' => 'log'],
        'null' => ['driver' => 'null'],
    ],
];
