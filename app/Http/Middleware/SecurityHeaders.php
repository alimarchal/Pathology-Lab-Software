<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers for every response. The Content-Security-Policy uses a per-request nonce that Vite (@vite) adds to the script and
 * style tags it renders; any other inline <script> in a Blade view must carry nonce="{{ Vite::cspNonce() }}".
 *
 * Mode (config access.security.csp_mode / LAB_CSP_MODE): report-only (default outside production: violations are POSTed to
 * /csp-report and logged, nothing breaks), enforce (default in production) or off.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = $this->mode();
        $nonce = $mode === 'off' || $request->is('api/*') ? null : Vite::useCspNonce();

        $response = $next($request);
        $h = $response->headers;

        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('X-Frame-Options', 'SAMEORIGIN');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');
        $h->set('Cross-Origin-Resource-Policy', 'same-origin');
        $h->set('X-Permitted-Cross-Domain-Policies', 'none');

        if ($request->is('api/*')) {
            $h->set('Cache-Control', 'no-store, private');
        }

        if (config('access.security.hsts') && $request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if ($nonce !== null && ! $h->has('Content-Security-Policy') && ! $h->has('Content-Security-Policy-Report-Only')) {
            $h->set($mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only', $this->policy($nonce, $request));
        }

        return $response;
    }

    /**
     * off | report-only | enforce. Anything else (an empty or misspelled value) is the environment default: enforce in production, report-only
     * elsewhere, so a typo can never turn the production policy into report-only.
     */
    private function mode(): string
    {
        $mode = strtolower(trim((string) config('access.security.csp_mode', '')));

        if (in_array($mode, ['off', 'report-only', 'enforce'], true)) {
            return $mode;
        }

        return config('app.env') === 'production' ? 'enforce' : 'report-only';
    }

    private function policy(string $nonce, Request $request): string
    {
        $hot = Vite::isRunningHot() ? $this->hotOrigins() : [];
        $storage = $this->storageOrigins();

        $script = ["'self'", "'nonce-{$nonce}'", ...$hot];
        // The Vite dev server injects <style> without a nonce; production uses the nonce only.
        $style = $hot === [] ? ["'self'", "'nonce-{$nonce}'"] : ["'self'", "'unsafe-inline'", ...$hot];
        $connect = ["'self'", ...$hot, ...$storage, ...$this->extra('extra_connect_src')];
        $img = ["'self'", 'data:', 'blob:', ...$storage, ...$this->extra('extra_img_src')];

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => $script,
            'style-src' => $style,
            'style-src-attr' => ["'unsafe-inline'"],   // React inline style="" attributes
            'img-src' => $img,
            'font-src' => ["'self'", 'data:'],
            'connect-src' => $connect,
            'media-src' => ["'self'", 'blob:'],
            'frame-src' => ["'self'", 'blob:'],         // in-app PDF preview
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
        ];

        $parts = array_map(fn (string $name, array $values) => $name.' '.implode(' ', array_unique($values)), array_keys($directives), $directives);

        if ($request->isSecure() && config('app.env') === 'production') {
            $parts[] = 'upgrade-insecure-requests';
        }

        if (($uri = config('access.security.csp_report_uri')) !== null && $uri !== '') {
            $parts[] = 'report-uri '.$uri;
        }

        return implode('; ', $parts);
    }

    /** @return list<string> */
    private function hotOrigins(): array
    {
        $url = trim((string) @file_get_contents(Vite::hotFile()));
        $parts = parse_url($url) ?: [];

        if (! isset($parts['host'])) {
            return [];
        }

        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return [($parts['scheme'] ?? 'http').'://'.$host, 'ws://'.$host, 'wss://'.$host];
    }

    /** Origins of S3-compatible storage that the browser talks to directly (presigned uploads, image display). @return list<string> */
    private function storageOrigins(): array
    {
        $origins = [];

        foreach (['private', 'phi', 'public_assets', 's3'] as $disk) {
            $cfg = config("filesystems.disks.{$disk}");

            if (! is_array($cfg) || ($cfg['driver'] ?? null) !== 's3') {
                continue;
            }

            if (! empty($cfg['endpoint'])) {
                $p = parse_url($cfg['endpoint']);
                $base = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
                $origins[] = $base;

                if (! empty($cfg['bucket']) && empty($cfg['use_path_style_endpoint'])) {
                    $origins[] = ($p['scheme'] ?? 'https').'://'.$cfg['bucket'].'.'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
                }
            } elseif (! empty($cfg['bucket']) && ! empty($cfg['region'])) {
                $origins[] = "https://{$cfg['bucket']}.s3.{$cfg['region']}.amazonaws.com";
                $origins[] = "https://s3.{$cfg['region']}.amazonaws.com";
            }
        }

        return array_values(array_unique(array_filter($origins)));
    }

    /** @return list<string> */
    private function extra(string $key): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim((string) config("access.security.{$key}"))) ?: []));
    }
}
