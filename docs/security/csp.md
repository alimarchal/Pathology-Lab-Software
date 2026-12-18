# Content Security Policy

Implemented in `app/Http/Middleware/SecurityHeaders.php`; mode in `config/access.php` (`access.security.csp_mode`, env `LAB_CSP_MODE`).

## Mode

| Environment | `LAB_CSP_MODE` empty / unset / unknown | Header sent |
|---|---|---|
| `APP_ENV=production` | **enforce** | `Content-Security-Policy` |
| anything else | report-only | `Content-Security-Policy-Report-Only` |

`LAB_CSP_MODE` may be `off`, `report-only` or `enforce` (case and spaces are ignored). Report-only in production happens only when someone
sets it. An empty value (the line shipped in `.env.example`) or a typo falls back to the environment default, never to a weaker mode. The
middleware repeats the same check, so a stale cached config cannot downgrade production either. Tested in
`tests/Feature/Security/CspDefaultsTest.php` and `SecurityHeadersTest.php`.

API routes (`api/*`) do not get a CSP (JSON only; they get `Cache-Control: no-store`).

## Policy

`default-src 'self'`; `script-src 'self' 'nonce-<per request>'` (no `unsafe-inline`, no `unsafe-eval`); `style-src 'self' 'nonce-...'`
(`style-src-attr 'unsafe-inline'` for React `style=""` attributes); `img-src 'self' data: blob:` plus configured storage origins;
`font-src 'self' data:`; `connect-src 'self'` plus storage origins and `LAB_CSP_CONNECT_SRC`; `frame-src 'self' blob:` (in-app PDF preview);
`object-src 'none'`; `base-uri 'self'`; `form-action 'self'`; `frame-ancestors 'self'`; `upgrade-insecure-requests` for HTTPS in production;
`report-uri /csp-report` (rate-limited, accepted without CSRF, logged without URLs or query strings).

## Nonces

The nonce comes from `Vite::useCspNonce()`; `@vite` adds it to its script/style tags. Inertia pages (`app.blade.php`) and the installer
(`install.blade.php`) put the same nonce in their inline theme script and in `<meta name="csp-nonce">`. Any new inline `<script>` in a Blade
view must carry `nonce="{{ Vite::cspNonce() }}"`. The patient portal and doctor portal use the same layouts and so the same nonce.

## Development

Outside production the policy is report-only so the Vite dev server (hot reload adds `ws://` and inline styles) keeps working; the e2e
scripts run in that mode and tolerate a rejected `/csp-report` POST.

## Extra origins

`LAB_CSP_CONNECT_SRC` and `LAB_CSP_IMG_SRC` (space separated) extend `connect-src`/`img-src`, for example a Reverb host or a logo CDN.
S3-compatible storage origins are added automatically from the filesystem config.
