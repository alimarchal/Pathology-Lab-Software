<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

/*
| API authentication is bearer-token only: no SPA cookie mode (`stateful` and `guard` are empty), so a stolen browser session can never
| be used against /api and API calls are not CSRF-exposed. Token lifetime and abilities are decided when a token is issued
| (App\Services\Access\ApiTokenService); `expiration` here is only the safety net.
*/
return [
    'stateful' => [],
    'guard' => [],
    'expiration' => env('SANCTUM_EXPIRATION_MINUTES') !== null ? (int) env('SANCTUM_EXPIRATION_MINUTES') : null,
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'labp_'),
    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => PreventRequestForgery::class,
    ],
];
