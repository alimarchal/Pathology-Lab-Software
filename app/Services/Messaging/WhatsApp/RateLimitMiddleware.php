<?php

namespace App\Services\Messaging\WhatsApp;

use Closure;
use Illuminate\Support\Facades\RateLimiter;

/** Queue middleware: at most whatsapp.rate_per_minute sends per minute for the whole app (one WhatsApp number); the rest wait without an error. */
class RateLimitMiddleware
{
    public function handle(object $job, Closure $next): mixed
    {
        $max = (int) config('whatsapp.rate_per_minute', 300);

        if ($max <= 0) {
            return $next($job);
        }

        $key = 'whatsapp-send:'.(config('whatsapp.phone_number_id') ?: 'default');

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $job->release(RateLimiter::availableIn($key) + random_int(1, 5));

            return null;
        }

        RateLimiter::hit($key, 60);

        return $next($job);
    }
}
