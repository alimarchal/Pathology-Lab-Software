# Reports, printing, verification, delivery: UI / integration contracts

Backend: `app/Services/Reports/**`, `app/Http/Controllers/Reports/**`, `routes/reports.php` (included once from `routes/web.php`).
Config: `config/reports.php`. Everything below is JSON unless it says PDF. Session + CSRF (`X-XSRF-TOKEN`, the Inertia/axios default) apply to every non-GET route. All ids are UUID v7. A foreign / unknown id is always a plain **404** (tenant + branch scoped queries), never 403.

Error shape: Laravel validation `422 {message, errors{field:[..]}}`; domain errors `{message, code}`:

| status | code | meaning |
|---|---|---|
| 409 | `report_held_unpaid` (+ `balance`) | order has an unpaid invoice; report is held. Release needs `reports.release_unpaid` + a reason |
| 422 | `not_releasable`, `not_renderable`, `cannot_generate`, `invalid_delivery`, `not_retryable`, `profile_exists`, `signature_exists`, `portal_account_exists` (409) | rule violations |
| 400 | (Spatie) | unknown `filter[..]` or `sort` on the list |
| 403 | | missing permission, or a patient login on a staff route |
| 429 | | throttled |

## 1. Staff: reports

| Method + path | Permission | Notes |
|---|---|---|
| `GET /reports/list` | `reports.view` | `filter[status|version|is_partial|order_id]` exact, `filter[report_no|order_no|patient]` partial (patient = name or MRN prefix), `filter[released]=0/1`, `filter[held]=1`, `filter[from|to]` (generated date), `sort=generated_at|report_no|status|version|released_at` (prefix `-` = desc, default `-generated_at`), `page`, `per_page` (1..100). Response `{data:[Row], meta:{current_page,last_page,per_page,total}}`. (`GET /reports` stays the Inertia page.) |
| `GET /reports/{labReport}` | `reports.view` | `{data: Row + {amendment_reason, release_note, verification_url, versions:[{id,version,status,report_no,generated_at}]}}`. Audited as `viewed`. |
| `GET /reports/{labReport}/pdf` | `reports.print` | inline PDF (`application/pdf`, `Cache-Control: private, no-store`). A held report needs `reports.sign`, else 409 `report_held_unpaid`. Audited. Use as `<iframe>`/`window.open` source. |
| `GET /reports/{labReport}/download` | `reports.print` | same, `Content-Disposition: attachment` |
| `POST /reports/{labReport}/regenerate` | `reports.sign` | re-render the CURRENT final version with today's letterhead / signatures (same version, same QR). 422 for superseded versions (frozen). |
| `POST /reports/{labReport}/release` | `reports.deliver` | body `{reason?}`. Paid / unbilled: releases. Unpaid: needs `reports.release_unpaid` and `reason` (>= 5 chars) else 409. |
| `POST /reports/{labReport}/verification-link` | `reports.sign` | new QR/link; old one shows "Revoked". `{data:{verification_url}}` |
| `GET /orders/{order}/report-preview` | `reports.print` | PDF of what is entered so far, marked PRELIMINARY, never stored |
| `POST /orders/{order}/reports` | `reports.sign` | body `{amendment_reason?, is_partial?}`; renders + stores a new version (201). Version 2+ needs `amendment_reason` (>= 5). Normally the results/orders flow calls `ReportLifecycleService::finalize()` itself on approval. |

`Row` = `{id, report_no, order_id, order_no, version, status(final|superseded|cancelled), is_partial, pages, generated_at, released_at, released_unpaid, held, patient:{id,name,mrn}|null}`.

`report_no` = `{branch code}-{order no}` (+ `-R{n}` for amendment n). Amending creates version n+1, the previous final becomes `superseded` and its stored PDF stays byte-identical (never re-rendered, so it still shows what was issued).

## 2. Delivery

| Method + path | Permission | Notes |
|---|---|---|
| `GET /reports/{labReport}/deliveries` | `reports.view` | `{data:[Delivery]}` |
| `POST /reports/{labReport}/deliveries` | `reports.deliver` (throttle 30/min) | body below; 201 `{data: Delivery, wa_url, pin}` |
| `POST /report-deliveries/{reportDelivery}/retry` | `reports.deliver` | only `failed` e-mail/sms/whatsapp rows |
| `DELETE /report-tokens/{reportToken}` | `reports.deliver` | revoke a shared link (use the `token.id` of a Delivery) |

`POST` body: `{channel: print|email|sms|whatsapp|portal, recipient?, mode?: attachment|link, via?: api|link, pin?: bool, require_dob?: bool (default true), expires_days?: 1..365}`.
* `recipient` omitted = the patient's e-mail / phone on file. Phones accept `0300-1234567`, `+92 300 1234567`, ... (normalised; default country code `reports.whatsapp.default_country_code`).
* `mode=attachment` is e-mail only; everything else sends a secure link.
* WhatsApp `via=link` = click-to-send: the response has `wa_url` (`https://wa.me/<digits>?text=<prefilled>`); open it in a new tab; the delivery is recorded as `sent`, mode `wa_link`. `via=api` = WhatsApp Cloud API template message (queued).
* `pin=true` generates a 6-digit PIN **returned once in `pin`** (never in the message, never retrievable later; tell the patient separately).
* `print` / `portal` only record the action (`status=delivered`); `portal` needs an existing portal login (422 otherwise).

`Delivery` = `{id, report_id, channel, mode(attachment|link|wa_link), recipient (MASKED, e.g. a***@example.test / ****4567), status(queued|sent|delivered|failed), attempts, last_error, next_retry_at, delivered_at, created_at, token:{id, expires_at, revoked, locked, access_count}|null}`.
Retries: queued job, `reports.delivery.tries` (5) with back-off `reports.delivery.backoff` ([60,300,900,3600] s); a temporary provider error keeps `status=queued` with `next_retry_at`; permanent errors / exhausted retries = `failed` (+ `notification_logs` row mirrors it). The real recipient is stored encrypted and never returned. Messages carry no patient name or test names.

## 3. Public verification (QR on every page)

The printed QR / the delivered link is `GET {APP_URL}/verify/{tokenId}.{secret}`. No patient id anywhere in it.

| Route | Behaviour |
|---|---|
| `GET /verify/{key}` | HTML. Before proof: report number, lab, report date, status badge **Valid / Valid but a newer version exists / Revoked / Expired**. After proof: also a "View PDF" link. Unknown / tampered / malformed keys: the same neutral 404 page. |
| `POST /verify/{key}` | form `dob` (accepts `YYYY-MM-DD`, `DD-MM-YYYY`, `DD/MM/YYYY`, `DD.MM.YYYY`) and `pin` (required only when the link has a PIN). Redirects back to the page. 5 wrong tries lock the link 15 minutes (`failed_attempts`, `locked_until` on `report_access_tokens`); the proof is kept in the session for `reports.share.grant_minutes` (15). Throttles: 20/min per IP on the group, 10/min on POST. |
| `GET /verify/{key}/pdf` | the PDF (inline, `no-store`), only after proof, only if the report is released. Audited as `report_viewed_via_link`. |

Links are derived: `secret = HMAC(APP_KEY, "report-link|"+tokenId)` (40 chars) so the QR is identical on every re-render and queue payloads never carry a secret; only `sha256(secret)` is stored. **Rotating APP_KEY invalidates every issued link** (re-issue with `POST /reports/{id}/verification-link`).

## 4. Letterhead / branding (`branding.view`, `branding.manage`, `signatures.manage`)

| Method + path | Permission |
|---|---|
| `GET /branding/profiles` | `branding.view` (company default + the user's branches' overrides) |
| `POST /branding/profiles` | `branding.manage`; `branch_id` null = company default (one per scope, 422 `profile_exists`; onboarding already creates the default) |
| `GET /branding/profiles/{brandingProfile}` | `branding.view` (adds `header_blocks`, `footer_blocks`) |
| `PATCH /branding/profiles/{brandingProfile}` | `branding.manage` (scope never changes) |
| `DELETE /branding/profiles/{brandingProfile}` | `branding.manage` (soft delete) |
| `POST /branding/profiles/{brandingProfile}/assets` | `branding.manage`, multipart `kind=logo|header_image|footer_image|watermark_logo`, `file` png/jpg/webp <= 4 MB; re-encoded server side |
| `DELETE /branding/profiles/{brandingProfile}/assets/{kind}` | `branding.manage` |
| `GET /branding/profiles/{brandingProfile}/preview?kind=cbc|lft|urine|culture|ultrasound|histopathology|semen|long&watermark=PRELIMINARY` | `branding.view`; PDF of synthetic data with THIS profile |
| `GET /branding/signatures` / `POST` / `PATCH /{userSignature}` / `DELETE` | `branding.view` / `signatures.manage` |
| `POST /branding/signatures/{userSignature}/image` | `signatures.manage`, multipart `file` <= 2 MB; stored encrypted |

Profile fields: `name`, `branch_id`, `header_mode(image|text|none)`, `footer_mode`, `letterhead_mode(full|compact|blank_preprinted)`, `margin_top_mm` / `margin_bottom_mm` (10..120; for `blank_preprinted` these are the blank areas kept free for pre-printed paper), `accent_color` (#RRGGBB), `font_family(sans|serif|mono|urdu_nastaliq|urdu_naskh)`, `base_font_size` 7..14, `signature_layout`, `watermark_text`, `watermark_opacity` 0..1, `footer_cta_text`, `disclaimer`, `show_qr`, `show_barcode`, `show_page_numbers`, `is_active`. Responses add `has_logo|has_header_image|has_footer_image|has_watermark_logo`. `header_mode=image` is refused (422) until a header image is uploaded.

`header_blocks`: `{style: classic|band|centered|plain, name?, tagline?, left?: [lines], center?: [lines], right?: [lines]}`. `footer_blocks`: `{style: classic|band|plain, accreditation?, branch_line?, left?, center?, right?}`. Unknown keys are dropped, strings cut to 200 chars. Lab name / address / phone default from company + branch.

Signature profile: `{id, user_id, display_name, qualification, designation, registration_body, registration_no, is_active, has_image}`. The report prints up to 3-4 columns (image, name, qualification, designation, registration); the signers are frozen into `report_signers` at finalize.

Fonts: Noto Sans (bundled, `resources/fonts`) + Lateef (SIL OFL, shipped inside mPDF) for Urdu / Arabic script, selected automatically for those runs. `urdu_nastaliq` / `urdu_naskh` in `font_family` both map to Lateef (see `resources/fonts/README.md`).

## 5. Other printable documents

| Route | Permission | Output |
|---|---|---|
| `GET /print/invoices/{invoice}` | `invoices.print` | A4 PDF |
| `GET /print/receipt?payment_id=` or `?invoice_id=` | `invoices.print` | 80 mm thermal PDF, height fitted to content |
| `GET /print/labels?order_id=` or `?sample_ids[]=` (<= 50) | `samples.print_label` | 50 x 25 mm labels, Code 128 of the sample barcode, one page per sample |
| `POST /print/table` | `reports.print` (20/min) | generic list print |

`POST /print/table` body: `{title, filters: {"Label": "value"} (printed as "Filters: ..."; empty values skipped), columns:[{key,label,align?:left|right|center,width?:0.3..10}], rows:[{key: scalar}] (<= 5000), orientation?: auto|P|L}`. `auto` = landscape when > 7 columns or the weights are wide. Header row repeats on every page, "Page X of Y", margins 10 mm, all values escaped. The UI sends the rows currently on screen (it already has the filters).

## 6. Patient portal

Staff (permission `portal.manage_accounts`; `{patient}` is a patient id):

| Route | Notes |
|---|---|
| `GET /patients/{patient}/portal` | `{data:{patient_id, has_account, is_active, must_change_password, temp_password_expires_at, temp_password_expired}}` |
| `POST /patients/{patient}/portal` | issue; 201 `{data, username, temp_password}`. **The one-time password is in this response only.** 409 `portal_account_exists`. |
| `POST /patients/{patient}/portal/reset` | `{data, temp_password}` (one time) |
| `PATCH /patients/{patient}/portal` | `{active: bool}` enable / disable the login |

Patient (patient logins only, permission `portal.view_own`; a patient with a pending temporary password gets 403 `password_change_required` from the global middleware until they change it at `/portal/password`):

| Route | Notes |
|---|---|
| `GET /portal/reports` | `{data:[{id,report_no,order_no,version,status(final|superseded),pages,released_at,is_current}]}` own released reports only |
| `GET /portal/reports/{labReport}/pdf` | PDF attachment (30/min); 404 for anyone else's or a held report |

## 7. Report content shapes (for the results/orders side)

The renderer reads released data only (`results.status = approved`, `narrative_results` approved). Per ordered test it prints:
* **Lab test** (`test_parameters` / `results`): heading rows from `kind=heading` parents, 4 columns (Investigation + method sub-line, Result + bold flag word, Reference, Unit), `Primary Sample Type` row, flags High / Low / Critical / Borderline (+ arrow), previous value column when the template layout has `show_trend`. Remarks become a "Comments" block.
* **Narrative** (`narrative_results.sections`, a JSON array of `{key,title,field_type: text|measurement|table|..., value, unit}`):
  * `sensitivity` or `organisms` key present => **culture** layout. `organisms: [{name, colony_count, sensitivity: [["Ciprofloxacin","S","MIC"], ...] or [{antibiotic,result,mic}]}]`, or single `organism` + `colony_count` + `sensitivity` keys; other scalar sections become the facts list.
  * modality `histopathology` / `cytology` => narrative with `Diagnosis`, starts on a new page.
  * everything else (ultrasound, X-ray, ECG, echo) => imaging narrative: titled sections, `measurement` rows, bordered tables for `field_type=table` (`{head:[..], rows:[[..]]}` or `{rows:[..]}`), then Impression and Recommendation, then up to 4 images from the `images` attachment collection of the narrative result.
  * a test whose name matches `semen|seminal` uses the semen layout.
* **print_notes** (`placement: header|after_results|footer`, per test or template): plain text. Lines starting `Note:`, `Interpretation:`, `Comments:`, `Advice:` become bold labelled blocks; consecutive lines containing `|` form a bordered table (header recognised when the next line is `---|---`). Never HTML.
* Status banner + watermark: `PRELIMINARY` (draft preview or partial report), `AMENDED` (version > 1, with the reason), none for a normal final.
* Report template `layout` JSON: `show_trend`, `show_method_line`, `show_method_column`, `page_break_per_department` (see `BrandingResolver::resolve`).

## 8. Hooks for the other modules

* `App\Services\Reports\ReportLifecycleService::finalize(Order $order, User $signer, array $opts)` : call on approval of the last (or, for a partial report, any) approved result; renders, stores encrypted, snapshots signers, supersedes the previous final, releases unless unpaid. Dispatches `App\Events\ReportFinalized($report, $released)`.
* `ReportLifecycleService::releaseIfPaid(Order $order): int` : call after a payment is posted; releases that order's held reports.
* `ReportLifecycleService::pdf(Report)`: decrypted bytes (self-heals a missing / altered file of the current version).
* Hold rule: an invoice in `issued|partially_paid` with `balance > 0` on the order AND at least one of its departments with `release_requires_payment = true` (default). Orders without an invoice are never held.

## 9. Configuration (.env)

`WHATSAPP_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_TEMPLATE` (approved template with 3 body variables: lab, report no, link), `WHATSAPP_TEMPLATE_LANGUAGE`, `WHATSAPP_API_VERSION`, `WHATSAPP_DEFAULT_COUNTRY_CODE`, `SMS_DRIVER`, `SMS_PROVIDER_CLASS` (class implementing `Delivery\SmsProvider`), `REPORTS_ASSETS_DISK` (default `config('lab.disks.private','local')`). PDFs are stored through `EncryptedStorage` (AES-256 via the app key) on the private/phi disk, logos on the private disk, signatures encrypted.

Sample output: `php artisan lab:reports:samples` writes PDFs + PNG previews of synthetic data to `docs/screenshots/reports/`.

## 10. Report split and result history (addendum 21; contracts for the UI pass)

### 10.1 Split of one visit into several printed reports

One order = one invoice (unchanged). The printed report is split per **report group**: `all` (combined), `dept:<department uuid>`, `item:<order item uuid>` (per test).
Setting `reports.split` = `per_test` (built-in default, when no row exists) | `by_department` | `combined`: company default, per-branch override, per-department override
(`reports.split.dept.<department uuid>`, branch row beats company row). Imaging, histopathology, cytology, ECG/echo tests are separate reports per department by
default (a department override can switch that off). Each report has its own `report_no` (`BR-ORD-123`, split: `BR-ORD-123-RAD`, amendment `-R2`), QR / verification link,
release gate (a department that does not require payment before release releases its own report), signer(s), versions (per group) and deliveries. DB: one `final` per
`(order, group_key)` (`reports_one_final_per_group_uq`), versions unique per `(order, group_key, version)`, `report_items` freezes which order lines a report prints.

| Route | Notes |
|---|---|
| `GET /reports-split` (`branding.view`, optional `?branch_id=`) | `{data:{modes, company_default, effective_default, separate_by_default, departments:[{id,code,name,company_override,effective_override}]}}` |
| `PUT /reports-split` (`branding.manage`) | body `{mode: combined\|by_department\|per_test\|null, branch_id?: uuid, department_id?: uuid}`; `mode:null` removes that override; returns the same shape as GET |
| `GET /orders/{order}/report-groups` (`reports.view`) | `{data:[{key,mode,label,department_id,suffix,item_ids,has_approved,pending,report_id,report_no,released,stale}]}` what the visit will print and what is still missing |
| `POST /orders/{order}/reports` (`reports.sign`) | body `{amendment_reason?, is_partial?, groups?: [key], only_changed?: bool}`; 201 `{data: first report, reports: [all created reports]}`. Groups with nothing approved are skipped; `only_changed` also skips groups whose final report is up to date; `groups:[key]` amends one report only (needs `amendment_reason` when its final is complete) |
| `GET /orders/{order}/report-preview?group=<key>` | preview of one group (404 for an unknown key); without `group`, everything unsplit |
| `GET /reports/list?filter[group_key]=&filter[department_id]=` | list filters added; rows carry `group_key`, `group_label`, `department_id` |
| `GET /reports/{id}` | adds `bundle:[{id,report_no,group_key,group_label,released,is_partial,pages}]` (current reports of the visit) and `versions` of THIS group only |
| `POST /reports/{id}/deliveries` | adds `bundle: true` (email / sms / whatsapp): ONE message with ONE secure link to all released reports of the visit; every released report records a delivery row; held reports are neither listed nor sent. The message says "your N reports are ready" |

Public bundle page: `/v/{key}` (after the DOB / PIN proof) lists every released current report of the visit with "Open PDF" (`/v/{key}/pdf` for the report of the link, `/v/{key}/pdf/{reportUuid}` for a sibling). Held, other-visit and other-company reports answer 404.
Portal: `GET /portal/reports` now also returns `bundles:[{order_id,order_no,date,reports:[{id,report_no,group_key,group_label,...}]}]` (current reports, one bundle per visit) and each row has `group_key`, `group_label`.

### 10.2 Result history (last 5 approved values, any branch of the same company, never another company)

* Result sheet payload: every parameter row has `history: {points:[{result_id,value,numeric,flag,unit,date,order_no,branch}] (newest first, max 5), direction: up|down|flat|null}`. `previous` and `result.delta_percent / delta_flag / previous_result_id` are unchanged; `history.points[0]` is the `previous`.
* Printed report: template layout `show_trend: true` adds a "Previous / Trend" column: a greyscale sparkline (earlier values + this value, reference band in light grey), up to 5 earlier values oldest to newest, first and last date. Only values whose report was RELEASED and from earlier orders are printed, so a reprint never changes and a held (unpaid) result never leaks.
* `GET /patients/{patient}/result-history` (`results.view`): `{data:[{id,name,test,unit,values,last_at}]}` parameters with at least 2 numeric values.
* `GET /patients/{patient}/result-history/{parameter}?limit=5` (`results.view`, max 20): `{data:{parameter:{id,name,test,unit,decimals,result_type}, points:[... oldest -> newest, ready to chart ...], reference:{low,high}, direction}}`. 404 for another company's patient or parameter.
* Portal (patient login, released values only): `GET /portal/trends` (same list as above) and `GET /portal/trends/{parameter}?limit=5` (same series shape).

### 10.3 Notes

* `ReportLifecycleService::finalize()` now returns the first report; use `finalizeAll()` for the whole visit (`groups`, `only_changed` options). Changing the split mode and finalising again supersedes the finals of groups that no longer exist.
* Combined mode keeps every existing number and behaviour (`report_no` unchanged); existing reports were backfilled to group `all` with their `report_items`.

## 11. Analyzer pictures on the report (addendum 27)

`App\Services\Analyzer\Images\ReportImageProvider` returns the pictures a person marked "print on report" (default per test template) for the order lines printed on one report: `forOrderItems(array $orderItemIds, bool $greyscale = false, int $maxPx = 900)` -> `list<{id,kind,caption,label,order_item_id,mime,width,height,data_uri}>`, ordered WBC histogram, RBC histogram, PLT histogram, scattergram, then others. Unmatched pictures and pictures not selected are never returned; the data is a re-encoded PNG data URI (mPDF-safe, no remote fetch).

The partial `resources/views/reports/pdf/partials/analyzer-images.blade.php` renders them (table layout, inline styles, greyscale-safe grey frames: a row of up to three histograms, the scattergram, then a grid for the rest; renders nothing when the list is empty). The report template includes it with ONE line, right after the CBC section (use the item ids of the lines on THIS report, so a split report only prints its own pictures):

```blade
@include('reports.pdf.partials.analyzer-images', ['images' => app(\App\Services\Analyzer\Images\ReportImageProvider::class)->forOrderItems($itemIdsPrintedOnThisReport)])
```

For a black-and-white printer pass `true` as the second argument (`forOrderItems($ids, true)`). Not wired by the analyzer work: the report files are owned by the reports work.

## 11. Header QR, range-source footnote, SI units, AI block

- QR: printed top-right of the page header on EVERY page (caption "Scan to verify / view online"); the footer is text only (lab/branch/accreditation, page X of Y, report number). The sample barcode labels and 80 mm receipt are unchanged. Size follows the QrRenderer policy and `REPORTS_QR_MAX_MM`.
- Range-source footnote: printed (7pt grey, end of document, per report group) when setting `reports.show_range_source` is on (branch beats company; default from `config('lab.defaults')`). Source text comes from `ReferenceRangeFootnote::forRanges`.
- SI/conventional units: printed report converts value, reference range, unit and history through `UnitConverter` when `companies.unit_system = 'si'`. The result-sheet JSON payload is NOT converted (UI pass later).
- AI block: printed at the very end (after comments, signatures and "End of Report"), bilingual EN/UR, only when the doctor accepted the analysis AND setting `reports.print_ai_interpretation` is on (default off; per-finalize override via opts `print_ai`). The payload is frozen into `reports.ai_print` (jsonb) at finalize so reprints are stable. Analyses with `order_item_id` print on the report containing that item; order-level analyses print on the first group.
- Sample images: `docs/screenshots/reports/sample-cbc-ai*.png`.
