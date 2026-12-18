# Access, storage, API v1 and security: contracts for the UI wave

Backend is complete; React pages are not built. Every Access endpoint answers Inertia (browser) or JSON (`Accept: application/json`, same props). Mutations redirect back with `flash.success` / `flash.error` (browser) or return JSON `{ data, message }` (JSON). Validation errors: standard Laravel (`errors` bag in Inertia, 422 JSON). All writes are CSRF-protected (Inertia/axios send the XSRF header automatically).

## 1. Shared props (every Inertia page)

- `auth`: `{ user, company, roles[], permissions[], must_change_password, limits:{discount_limit_percent, cash_shift_rule}, branch:{current, available[]} }` or null. `permissions` are the EFFECTIVE permissions (role + extra grants - denies - modules the plan does not include).
- `flash`: `{ success, error, temp_password, two_factor, recovery_codes }`. `temp_password`, `two_factor` (`{secret, uri}`), `recovery_codes` are one-time secrets: show once, never persisted.
- `nav`: `{ landing:{key,label,route,href}, items:[{key,label,href,route,group,badge?}], hub:[{key,items:[{key,href}]}], modules:[...], cards:[card keys] }`. Render the sidebar from `nav.items` only; do not re-derive from roles. After login the user is sent to `nav.landing.href`. Groups (display order): `front_desk, lab, finance, accounting, store, insights, settings` (+ `portal` for patient logins only); at most 7 entries per group; `settings` is ONE entry that opens the hub page, whose cards are `nav.hub` (same list as `GET /settings`, see `App\Support\Access\SettingsHub`). `badge` is a count shown on the entry (Transfers: tubes waiting for this branch). `cards` lists the dashboard cards the user may see (`appointments_today`, `pending_transfers`, `repeat_tests` joined the original nine).
- Landing keys: `new_order` (Receptionist), `collection` (Phlebotomist), `worklist` (Technician), `approval_queue` (Pathologist/Radiologist), `day_close` (Accountant), `stock` (Store Keeper), `portal` (Patient), `dashboard` (Owner/fallback). Each key resolves to the first existing route name in `NavBuilder::LANDINGS`, so pages may be added later without touching the backend. Custom roles pick a landing in `roles.landing`.
- CSP: scripts need the nonce. `resources/views/app.blade.php` already uses `Vite::cspNonce()`; any new inline script/style tag must do the same. Extra origins (S3/CDN) go in `LAB_CSP_CONNECT_SRC` / `LAB_CSP_IMG_SRC`.

## 2. Inertia pages

| Component | Route (name) | Props |
|---|---|---|
| `Access/Users/Index` | GET `/access/users` (access.users.index) | `users` (paginator of rows: id, name, email, is_active, roles[], branches[], discount_limit_percent, cash_shift_rule, must_change_password, last_login_at), `filters`, `roles[{id,name}]`, `branches[]`, `plan` |
| `Access/Users/Show` | GET `/access/users/{user}` | `user` (row + `role_ids`), `overrides` ({grants[], denies[{permission,reason}]}), `effective` (matrix: per permission group, `granted`, `source` role/grant/deny/module), `catalogue`, `branches`, `plan` |
| `Access/Roles/Index` / `Show` | GET `/access/roles`, `/access/roles/{role}` | `roles[]` (id, name, description, landing, locked, is_default, users_count, permissions[]), `catalogue` (grouped: group, label, permissions[{name,label}]), `landings` |
| `Access/Branches/Index` / `Show` | GET `/access/branches`, `/access/branches/{branch}` | Index: `branches[]` (+staff_count, branding_profile_id), `price_lists`, `plan`. Show: `branch`, `staff[]`, `users[]`, `branding_override`, `price_lists` |
| `Account/ChangePassword`, `Portal/ChangePassword` | GET `/account/password`, `/portal/password` | `forced` (bool), `rules` ({min_length, mixed_case, numbers}). PUT body: `current_password`, `password`, `password_confirmation` |
| `Account/TwoFactor` | GET `/account/two-factor` | `enabled`, `pending`; flash `two_factor` after `begin`, `recovery_codes` after `confirm` |
| `Auth/TwoFactorChallenge` | GET `/two-factor-challenge` | none; POST `code` (6-digit TOTP or a recovery code) |
| `Portal/Login`, `Portal/Home` | GET `/portal/login`, `/portal` | Home: `patient{name,mrn}`, `orders[]`, `reports[]` (released only) |

While `must_change_password` is true the web middleware redirects every page (except the password page and logout) to the password page (`password.change`; portal users: `portal.password`).

## 3. Access JSON/form endpoints (permission in brackets)

- POST `/access/users` [users.create]: `name, email, phone?, role_ids[], branch_ids[], default_branch_id?, discount_limit_percent?, cash_shift_rule? (none|optional|required)`. Returns a one-time `temp_password` (flash / JSON). Blocked by plan `max_users`.
- PATCH `/access/users/{user}` [users.update]; POST `/deactivate` and `/activate` [users.delete]; POST `/reset-password` [users.update] (new temp password, forces change, revokes API tokens).
- PUT `/access/users/{user}/roles` `{role_ids[]}`, PUT `/branches` `{branch_ids[], default_branch_id?}`, PUT `/overrides` `{grants[], denies:[{permission,reason?}]}` [users.assign_roles]. Overrides replace the whole set.
- GET `/access/users/{user}/effective` and `/effective/{permission}` [users.view]: the second returns `{permission, allowed, granted, via_roles[], direct_grant, denied, deny_reason, module, module_enabled, summary}` (`summary` is a human sentence).
- GET `/access/permissions` [roles.view]: grouped catalogue. `/access/roles` POST/PATCH/DELETE [roles.manage]: `name, description?, landing?, permissions[], clone_from?` (clone a default role). Owner and Patient roles are locked.
- `/access/branches` POST/PATCH [branches.manage]: `code, name, phone?, email?, address?, city?, numbering_prefix?, price_list_id?`; POST `/close`, `/reopen`; PUT `/staff` `{user_ids[]}`; POST `/branding` creates a branch branding override. Blocked by plan `max_branches`.
- GET `/access/plan` [users.view]: `{max_users, used_users, max_branches, used_branches, enabled_modules[]}`. PUT `/platform/companies/{company}/plan` (platform admin only): `max_users, max_branches, enabled_modules[]`.
- Guard rules: no privilege escalation (cannot grant what you lack), only an Owner changes Owner accounts/role, nobody edits their own roles/overrides, the last Owner cannot be removed. Violations return 403/422 with a message. Every change writes an audit row (`event=custom`, `new_values.action`).

## 4. Files

- POST `/attachments` (multipart: `file`, `kind`, `attachable_type`, `attachable_id`, `collection?`, `caption?`): server-side upload (local disk, encrypted kinds, or S3 without presign). 201 `{data: resource}`; resource = `id, kind, collection, original_name, mime_type, size_bytes, checksum_sha256, caption, has_thumbnail, encrypted, status (pending|ready), uploaded_by, created_at`.
- Direct to S3 (non-encrypted kinds, e.g. imaging): POST `/attachments/uploads` `{kind, filename, mime, size, checksum_sha256?, attachable_type, attachable_id, collection?, caption?}`. Response `data` is either `{mode:'direct', attachment_id, upload:{method:'PUT', url, headers}, complete_url, expires_at}` (PUT the bytes with exactly those headers, then POST `complete_url`) or `{mode:'server', upload_url, method:'POST', reason: 'local_storage'|'encrypted_kind'}` (fall back to the multipart endpoint). Complete verifies size, sniffed content type and checksum, marks the row ready and queues the thumbnail. Stale pending rows are pruned nightly.
- GET `/attachments?attachable_type=&attachable_id=&collection=`: list `{data:[resource]}`. DELETE `/attachments/{id}`. POST `/attachments/{id}/link`: fresh signed URL.
- Download: GET `/files/{id}?signature=...` (signed, short-lived, bound to the requesting user; tenant, branch and view permission are rechecked). Never link raw storage paths.
- Kinds and limits live in `config/access.php` (`attachment_kinds`). Rate limiter `upload` / `download`.

## 5. API v1 (`/api/v1`, bearer tokens, Sanctum)

Error shape for every failure: `{"error":{"code","message","status","errors"?,"request_id"}}`. Success: `{"data":...}`.

| Method | Path | Notes |
|---|---|---|
| GET | `/ping` | public health |
| POST | `/auth/login` | `login, password, device_name, otp?, abilities?` returns `{data:{token, abilities, must_change_password, expires_at}}`. Throttled per IP+login (`api-login`) |
| POST | `/auth/password` | needs a token; works for a temp-password token (the ONLY ability it has is `password:change`); returns a new full token |
| DELETE | `/auth/logout` | revokes the current token |
| GET | `/me`, `/access` | profile/effective permissions, nav (patients get `landing.key=portal`) |
| GET/POST/DELETE | `/auth/tokens[/{token}]` | list, create (narrowing only: requested abilities are intersected with the user's permissions), revoke own tokens. Max tokens per user `LAB_API_MAX_TOKENS` |
| * | `/attachments...` | same controller as section 4 |
| POST | `/analyzer/messages` | instrument gateway, HMAC-signed, owned by the lab module (not bearer) |

Token abilities = the user's effective permissions + marker `staff` or `patient`. Route guard `token.permission:<perm>` needs the ability AND the live permission (a later deny or role change takes effect immediately). Per-token limit: default `LAB_API_RATE_LIMIT` per minute, per-token override `rate_limit_per_minute` (max `LAB_API_MAX_RATE_LIMIT`); 429 has `Retry-After`. Staff tokens work only inside their company and branch access; patient tokens only see their own records (PortalPatientScope).

## 6. Rate limiters (names for other modules)

`login`, `portal-login`, `two-factor`, `password-reset`, `password-change`, `upload`, `download`, `report-verify` (reports module: use `throttle:report-verify` on the public QR verification route), `csp-report`, `api-ip`, `api-login`, `api`.

## 7. Security behaviour

- CSRF: all web POST/PUT/PATCH/DELETE are protected; only `csp-report` is exempt (asserted by `CsrfCoverageTest`). The framework `PUT storage/{path}` route is disabled (`local` disk `serve=false`). API routes use bearer tokens, no cookies.
- Headers on web and api: `X-Frame-Options: DENY`, `X-Content-Type-Options`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, HSTS in production (`LAB_HSTS`), nonce CSP (`LAB_CSP_MODE=off|report-only|enforce`; default report-only, enforce in production), violations POSTed to `/csp-report`.
- Password policy: min 10 (`LAB_PASSWORD_MIN`), mixed case, number, breached-password check in production. Temporary passwords expire (`LAB_TEMP_PASSWORD_HOURS`).
- 2FA (TOTP + 8 recovery codes) is implemented for web staff, portal and API login.

## 8. Env keys

See `.env.example` sections "File storage", "Security headers", "Passwords and API". Switch storage with `FILESYSTEM_DISK=s3` plus `AWS_*`, then `php artisan lab:storage:migrate local s3 --dry-run`.
