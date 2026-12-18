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

        foreach (self::resolve($host) as $ip) {
            if (! self::isPublic($ip)) {
                throw new InvalidArgumentException('The base URL must point to a public host.');
            }
        }
    }

    /** True for a globally routable IPv4/IPv6 address (IPv4-mapped IPv6 is judged by the embedded IPv4). */
    public static function isPublic(string $ip): bool
    {
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }

        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /**
     * Every A and AAAA address of a host (a literal IP resolves to itself). Fails closed: a host that does not resolve at all is rejected.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $host = strtolower(trim($host, '[]'));

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $ips[] = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
        }
        $ips = array_values(array_filter($ips)) ?: array_values((array) @gethostbynamel($host));

        if ($ips === []) {
            throw new InvalidArgumentException('The base URL host could not be resolved.');
        }

        return $ips;
    }

    /**
     * cURL options that pin the request to the address that was just validated (closes the DNS-rebinding gap between check and use).
     * Empty when private hosts are allowed on purpose or the host is already a literal IP.
     *
     * @return array<int, mixed>
     */
    public static function pinOptions(string $url, ?bool $allowPrivate = null): array
    {
        $allowPrivate ??= (bool) config('ai.allow_private_hosts', false);
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($allowPrivate || $host === '' || filter_var($host, FILTER_VALIDATE_IP) || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }

        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'https') === 'http' ? 80 : 443));
        $ips = self::resolve($host);
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new InvalidArgumentException('The base URL must point to a public host.');
            }
        }

        return [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', array_map(fn ($ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips))]];
    }
}
