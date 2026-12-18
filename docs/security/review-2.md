# Security review 2: findings and resolutions

Scope: tenant isolation, public (no-login) surfaces, integrations, accounting. Each fix has a Pest regression test (PostgreSQL 16 and 19).

## Findings fixed

| # | Finding | Resolution | Tests |
|---|---|---|---|
| 1 | Analyzer drop folder used the first 8 hex chars of the company UUIDv7 (a timestamp), so companies created within about a minute shared an inbox. | Folder is `<drop_root>/<sha256(company id)[0..24]>/<instrument code>`. Each folder holds a `.company-owner` marker; a marker for another company makes `usable()`/`ensure()`/`read()` fail closed (the watcher skips and reports it). Old-style folders are moved to the new path on first use only when provably ours (marker names this company, or unmarked and no other company shares the prefix); otherwise they are left alone. | `tests/Feature/Analyzer/DropFolderIsolationTest.php` |
| 2 | A tenant could save another sender's `phone_number_id` (including the platform's `WHATSAPP_PHONE_NUMBER_ID`) and receive that sender's inbound messages and STOPs. | Form request rejects the platform id and any id used by another company; partial unique index `whatsapp_settings_phone_uniq` (migration dedupes older duplicates, oldest keeps it). Webhook routing ignores a legacy tenant claim on the platform id. A STOP also reaches the company that sent the replied-to wamid or holds an outbound message to that number. | `tests/Feature/Integrations/WhatsAppSenderClaimTest.php` |
| 3 | Platform `AI_CUSTOM_KEY` was sent to a company-chosen `base_url`; `UrlGuard` ignored IPv6 and failed open on unresolvable hosts, with no pinning. | The env key is used only with the env base URL (a company URL gets the company's own key or none). `UrlGuard` resolves A and AAAA, judges IPv4-mapped IPv6 by the embedded address, rejects unresolvable hosts, and `pinOptions()` pins the validated addresses with `CURLOPT_RESOLVE` for the real request. | `tests/Feature/Ai/AiCustomEndpointSecurityTest.php` |
| 4 | Journal entry lines accepted any branch of the company, so a branch-A accountant could post to branch B. | Controller checks every line's `branch_id` with `ReportScope::resolve` (403) on create and draft update. System postings are unaffected. | `tests/Feature/Accounting/SecurityReview2Test.php` |
| 5 | Public booking: an existence oracle (`patient_double_booked` with appointment number), reuse of an existing patient by name+phone, no per-phone limit, reschedule ignored the window and minimum notice. | Public bookings always create their own minimal patient record and the appointment note says it is unmatched (front desk matches or merges). Double-booking style errors give one generic 409 with no number. Per-phone hourly limit (`APPOINTMENTS_PUBLIC_BOOKINGS_PER_PHONE_PER_HOUR`, default 3). Optional challenge hook (`PublicBookingChallenge`, `appointments.public.challenge`), off by default. Public reschedule applies `assertWindow` and `min_notice_minutes`. | `tests/Feature/Appointments/PublicBookingSecurityTest.php`, `PublicLinkTest` |
| 6 | A phlebotomist could progress any appointment they could view. | Without `appointments.create`, dispatch/collect is allowed only on a home-collection booking whose route (`resource.user_id`) or visit (`phlebotomist_id`) is that user. | `tests/Feature/Appointments/PhlebotomistProgressTest.php` |
| 7 | Analyzer failures stored `$e->getMessage()` (SQL, paths) shown in the UI. | Only a stable code is stored (`processing_failed`, or a `LabRuleViolation` reason); the detail goes to the server log (`analyzer.message_failed`). | `tests/Feature/Analyzer/AnalyzerErrorLeakTest.php` |
| 8 | CSP report fields were logged untrimmed (log forging, volume). | Control characters stripped, every value truncated, request body capped. | `tests/Feature/Security/SecurityReview2Test.php` |
| 9a | Voiding a supplier/customer payment used `accounting.payments_create`. | New `accounting.payments_void` (catalog, `PartyPaymentPolicy`, UI flag). Accountant and Owner get it by `DefaultRoles::upgradeExisting` in migration `2027_01_01_000002`; customised roles are not overwritten. | `Accounting/SecurityReview2Test` |
| 9b | Bank `account_no` / `iban` stored in clear text. | Model `encrypted` casts; columns widened to `text`; the migration encrypts existing rows (and reverses on rollback). The API still returns only the masked number. | `Accounting/SecurityReview2Test` |
| 9c | Ledger hash chain was plain SHA-256, so someone with write access could recompute it. | Optional `ACCOUNTING_LEDGER_HMAC_KEY`. The first posting after it is set records `accounting_ledger_heads.hmac_from_seq`; entries from there on are sealed with HMAC-SHA256, earlier ones keep verifying as SHA-256. Without the key, HMAC-sealed entries are reported by `accounting:verify-ledger` (never silently accepted). Limit: someone who can also edit `hmac_from_seq` can still downgrade; keep the head hash and the key outside the database. | `Accounting/SecurityReview2Test` |
| 10a | `.env.example` defaults. | `APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true` shown as commented guidance, `ANALYZER_LISTEN_HOST=127.0.0.1`. (`config/analyzer.php` still defaults to `0.0.0.0` when the variable is absent.) | `Security/SecurityReview2Test` |
| 10b | Patient search could be used to harvest records. | 120 searches per minute per login (`lab.patient_search_per_minute`), every search audited (term length and result count only, never the term). | `Security/SecurityReview2Test` |
| 10c | QR link lock could be waited out (5 wrong tries, 15 minutes, repeat). | Cumulative `lifetime_failures` per link (`REPORTS_VERIFY_LIFETIME_ATTEMPTS`, default 30, never reset); past it the link stays locked until it expires and the lab issues a new one. | `Reports/ReportVerificationLifetimeTest.php` |

## Deploy notes

- Run migrations (three new ones, `2027_01_01_000001` to `000003`). The accounting one encrypts bank numbers: back up first, and do not change `APP_KEY` afterwards without re-encrypting.
- Existing analyzer drop folders move automatically on first scan; point external agents at the path shown on the instrument screen.
- Companies that relied on the platform `AI_CUSTOM_KEY` with their own custom URL must enter their own key.

## Verified safe (no change needed)

- Tenant scope: global scope + trait on tenant models, `runAs`/`withoutTenancy` used only in system paths; cross-company tests exist per module.
- Webhook (WhatsApp) signature check: HMAC `X-Hub-Signature-256`, constant time, missing secret refuses every POST; replays are idempotent.
- Analyzer ingestion: HMAC signature with timestamp window, per-instrument keys, payload size caps, duplicate suppression by SHA-256.
- Signed public appointment links: signature verified before any database work; unknown ids look like tampering.
- Report QR page: neutral 404 for unknown/tampered links, validity-only until the proof, `no-store` headers.
- Document numbers: all come from the locked `number_sequences` table; multi-table writes run in `DB::transaction`.
- Index endpoints use Spatie QueryBuilder with explicit allowed filters, sorts and includes.
