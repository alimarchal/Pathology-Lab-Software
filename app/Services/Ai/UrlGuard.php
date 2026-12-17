<?php

namespace App\Services\Ai;

use InvalidArgumentException;

/** SSRF guard for company-supplied endpoints: https only, no credentials in the URL, no loopback/private/link-local hosts (literal or resolved). */
final class UrlGuard
{
    public static function assertAllowed(string $url, ?bool $allowPrivate = null): void
    {
        $allowPrivate ??= (bool) config('ai.allow_private_hosts', false);
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host']) || ! isset($parts['scheme'])) {
            throw new InvalidArgumentException('The base URL is not valid.');
        }

        if ($parts['scheme'] !== 'https' && ! ($allowPrivate && $parts['scheme'] === 'http')) {
            throw new InvalidArgumentException('The base URL must use https.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('The base URL must not contain credentials.');
        }

        if ($allowPrivate) {
            return;
        }

        $host = strtolower(trim($parts['host'], '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || ! str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('The base URL must point to a public host.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (array) @gethostbynamel($host);

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException('The base URL must point to a public host.');
            }
        }
    }
}
