# Lab operations contracts (patients, orders, billing, samples, results, analyzer, notifications)

For the UI wave. All routes live in `routes/lab.php` (prefix `/lab`, names `lab.*`, middleware `web` + `auth`, tenant resolved per request).
Every page answers **Inertia** for browsers and **JSON** for `Accept: application/json` (`X-Inertia` requests get the page props). Mutations return
`{ "message": "...", "data": {...} }` (JSON) or redirect back with a flash `success` (browser). Reports/print/delivery are in `report-contracts.md`, access/auth in `access-contracts.md`.

## Conventions

- Money: request amounts are decimals in the currency unit (`500` or `"500.00"`); responses give 2-decimal strings. Stored as integer cents.
- IDs are UUID v7. Dates ISO 8601. `per_page` (default 25, max 100), `page`.
- Every index uses Spatie QueryBuilder: `?filter[x]=..&sort=-col&page=2`. Unknown filters/sorts return HTTP **400**. Filters are listed per endpoint; they are the "hidden by default" filter panel contract.
- Errors: validation `422 {message, errors:{field:[..]}}`. Business-rule violations `{message, reason, context}` with a stable `reason` code (below). Permission `403`, other-tenant/unknown `404`.
- Actions are gated by existing permissions through policies (permission in brackets). A UI should hide the control when `can` flags (in page props) are false but must still handle 403.

### Reason codes (selection)

`shift_required`, `shift_already_open`, `shift_closed`, `shift_not_yours`, `branch_required`, coupon: `coupon_invalid`, `coupon_expired`, `coupon_exhausted`, `coupon_patient_limit`, `coupon_minimum`, `coupon_not_applicable`, `coupon_corporate_mismatch`, `coupon_referrer_mismatch`; discount: `discount_forbidden`, `discount_zero`; billing: `invoice_not_open`, `invoice_not_payable`, `nothing_to_pay`, `payment_amount`, `payment_method`, `payment_not_refundable`, `refund_amount`, `request_decided`, `already_approved`, `already_resolved`; orders: `order_locked`, `order_cancelled`, `item_in_progress`, `duplicate_item`, `package_child`, `commission_locked`; samples: `sample_state`, `sample_not_collected`, `sample_rejected`; results: `critical_call_required`, `read_back_required`, `not_critical`, `not_verified`, `verification_not_required`, `self_approval`, `not_released`, `use_amend`, `reason_required`, `value_required`, `invalid_number`, `invalid_option`; narrative: `invalid_section`, `unknown_section`, `impression_required`, `image_type`, `image_size`, `image_limit`, `not_narrative`; patients: `merge_same`, `already_merged`, `survivor_merged`; analyzer: `parameter_required`, `order_item_required`, `parameter_mismatch`, `not_stored`; generic `forbidden`, `not_found`.


## Settings keys (per company, overridable per branch, table `settings`)

| key | default | meaning |
|---|---|---|
| `orders.edit_hours` | 24 | order lines editable this long after creation, and only while no result exists on the line |
| `invoice.due_days` | 7 | invoice due date offset (credit invoices) |
| `shift.max_open_hours` | 14 | shift reminder threshold |
| `commission.basis` | `net` | `net` (after discount/waiver) or `gross` |
| `results.allow_self_approval` | false | true lets the person who ENTERED a value also approve it. The verifier may always approve |
| `results.require_sample_collected` | false | worklist "to enter" stage only shows lines whose tube was collected |

Per-department workflow (`department_workflow_settings`): `enter/verify/approve_permission`, `requires_verification`, `allow_self_verification`, `critical_call_required`, `auto_verify_enabled`, `auto_verify_rules` (`{"max_delta_percent":30,...}`).

## Patients  (`patients.*`)

| method uri | purpose |
|---|---|
| GET `/lab/patients` | list. Filters: name, mrn, sex, city (partial/exact), is_vip, is_infectious_risk, is_pregnant, registered_branch_id, blood_group, dob, phone, cnic, email (exact via blind index), registered_from/to, born_after/before, with_orders. Sort: name, mrn, dob, created_at, city |
| GET `/lab/patients/search?q=` | typeahead (name trigram or exact phone/CNIC/MRN) |
| POST `/lab/patients/check-duplicates` | `{phone?, cnic?, name?, dob?}` returns candidate matches (blind index) before saving |
| POST `/lab/patients` | register. Body: name, sex, dob or age_years/age_months/age_days, phone, cnic, email, address, city, guardian_name, blood_group, flags, alert_note, `confirm_duplicate`. MRN auto-issued. If a phone/CNIC duplicate exists and `confirm_duplicate` is not true: 409/422 `duplicate_patient` with `context.candidates` |
| GET/PATCH `/lab/patients/{id}` | show / edit |
| POST `/lab/patients/{id}/merge` | `{into_id, reason}` merge duplicate into survivor (moves orders/invoices/appointments; source gets `merged_into_id`) |
| GET `/lab/patients/{id}/timeline` | chronological orders, invoices, results released, reports, amendments |

## Orders  (`orders.*`)  [orders.view / orders.create / orders.edit / orders.cancel]

- GET `/lab/orders` filters: status, priority, source, patient_id, referrer_id, corporate_client_id, collection_centre_id, branch_id, created_by, order_no, patient_name, mrn (partial), from, to, department_id, test_id, unpaid, open. Sort `ordered_at` (default -).
- POST `/lab/orders/quote` same body as create, writes nothing, returns the priced lines, discount, coupon effect, totals.
- POST `/lab/orders` (one DB transaction; all-or-nothing). Body: `patient_id`, `items[{type:test|package,id}]`, priority, referrer_id, corporate_client_id, collection_centre_id, price_list_id, clinical_notes, `collect_now`, `coupon_code`, `discount{mode:percent|amount,value,reason}`, `payments[{method,amount,reference}]`, `home_collection{address,scheduled_date,slot_start,slot_end,phlebotomist_id,contact_phone,visit_charge,latitude,longitude,notes}`.
  Response 201 `data`: `order`, `items` (packages expanded: children carry `parent_item_id`), `invoice` (`invoice_no,total,amount_paid,balance,status`), `payments`, `samples[{id,barcode,status,sample_type,container}]` (one tube per sample type/container grouping), `receipt` (print payload: header, patient, lines, totals, payments, barcodes), `approvals_pending` (when a discount/waiver exceeded the user's threshold the order is created at list price and an approval request opened).
  Price is snapshotted per line (`unit_price`, `price_list_id`); later list changes never alter it. Cash payments require the caller's open shift.
- GET `/lab/orders/{id}` ; GET `/lab/orders/{id}/receipt` ; PATCH `/lab/orders/{id}` (priority/notes/referrer/centre, and `items` add/remove inside the edit window) ; POST `/lab/orders/{id}/cancel` `{reason}` ; POST `/lab/orders/{id}/items/{item}/cancel` `{reason}`. Cancelling voids/credits the invoice lines and accrued commission.

## Billing  (`invoices`, `approvals`)  [invoices.view, payments.create, discounts.apply, waivers.request/approve, refunds.*]

- GET `/lab/invoices` filters: status, patient_id, corporate_client_id, order_id, created_by, invoice_no, patient_name, from, to, due_before, outstanding, overdue. GET `/lab/invoices/{id}`.
- POST `/lab/invoices/{id}/payments` `{method,amount,reference}` (cash needs open shift; overpayment refused).
- POST `/lab/invoices/{id}/waive` `{category:charity|staff|owner|other,amount,reason}` (within threshold immediate, above it opens an approval).
- Approvals: GET/POST `/lab/approvals` (`kind: discount|waiver|refund`, `subject_id`, `reason`, `payload`), POST `/lab/approvals/{id}/approve|reject|cancel`. **The approver can never be the requester** (403 `self_approval`). Filters: kind, status, requested_by, subject_id, decided_by, mine, to_decide, from, to.

## Cashier  (`shifts`, `day-close`, `commissions`)

- POST `/lab/shifts/open` `{opening_cash}` (one open shift per user; `shift_already_open`), POST `/lab/shifts/{id}/close` `{counted_cash,notes}` -> expected vs counted, `variance`. GET `/lab/shifts/current`, `/lab/shifts/{id}/summary`, `/lab/shifts` (filters status,user_id,branch_id,from,to,has_variance).
- GET `/lab/day-close?date=` collections by method, refunds, shifts, variance for the current branch.
- Commission accrues per invoice line on the `commission.basis`. GET `/lab/commissions` (filters referrer_id,status,payout_id,invoice_item_id,from,to,unpaid), GET `/lab/commissions/payout-preview?referrer_id&from&to`, POST `/lab/commissions/payouts` `{referrer_id,from,to,method,reference,notes}`, GET `/lab/commissions/payouts`.

## Samples & worklists  (`samples.*`, `worklist`)  [samples.view/collect/receive/reject]

- GET `/lab/samples` filters: status, sample_type_id, container_id, branch_id, order_id, priority, barcode, order_no, patient_name, mrn, department_id, from, to, waiting_receive, waiting_collect.
- GET `/lab/samples/barcode/{barcode}` -> `{sample, order{order_no,priority,patient_name,mrn,sex}, tests[]}` (scanner).
- POST `/lab/samples/{id}/collect|receive` (409 on wrong state), POST `/lab/samples/receive-bulk` `{barcodes[]}` -> `{received[], failed[{barcode,reason}]}`.
- POST `/lab/samples/{id}/reject` `{rejection_reason_id, note?}` -> `{sample, replacement|null}` (replacement tube + same lines when the reason requires re-collection; collectors are notified).
- GET `/lab/worklist` order lines per department. Filters: department_id, status, priority, test_id, kind, order_id, order_no, patient_name, mrn, overdue, stage (`to_collect|to_receive|to_enter|to_verify|to_approve`), from, to. Sort `tat_due_at`.

## Result entry  (`/lab/orders/{order}/results`)  [results.enter / verify / approve / amend / notify_critical]

- GET `/lab/orders/{id}/results` the result sheet (<= 8 queries): `departments[{id,name,items[{order_item_id,test,status,parameters[{parameter_id,name,unit,type,value,flag,ref_low,ref_high,ref_text,critical_low,critical_high,previous{value,date},delta_percent,delta_flag,is_default,formula,options[]}]}]}]`, `can{enter,verify,approve}` per department, `pending_critical_calls`. Reference range is chosen per patient (age in days + sex, effective dates, most specific wins).
- POST `/lab/orders/{id}/results` `{mode:enter|draft, entries[{order_item_id,parameter_id,value,remarks}]}` -> saved results with live flags (`normal|low|high|critical_low|critical_high|abnormal`, borderline marker), delta, formula parameters recomputed (`[CODE]` formulas; blank input = no result), `critical:true` rows. Default values are stored as `draft` until the section is confirmed.
- POST `.../results/evaluate` live preview without saving (flags/formulas as you type). POST `.../results/prefill` fill defaults. POST `.../results/items/{item}/confirm` confirm a defaults section. POST `.../results/items/{item}/all-normal` bulk "all normal" for qualitative sections.
- POST `.../results/verify` and `.../results/approve` `{result_ids?|order_item_ids?|department_id?}`. Gates: department workflow permissions; `results.allow_self_approval`; **critical values need a logged call before approval** (`critical_call_required`, enforced in the database too).
- POST `/lab/results/{id}/critical-call` `{called_to,role:physician|nurse|patient|relative|other,read_back:true,contact?,notes?}`.
- POST `/lab/results/{id}/amend` `{value,reason(>=5),critical_call?}` (released results: creates an amendment awaiting approval; `POST /lab/amendments/{id}/approve`). GET `/lab/results/{id}/amendments` full old/new trail. Result rows are append-only audited.
- GET `/lab/results` filters: status, flag, source (`manual|analyzer|imported`), is_critical, delta_flag, auto_verified, order_id, patient_id, parameter_id, instrument_id, entered_by, approved_by, order_no, pending_critical_call, from, to.

## Narrative / imaging  (`/lab/narrative/{orderItem}`)

GET (template sections, current text, images, status) ; PUT `{sections{key:text}, impression, recommendation, is_critical}` (author may edit until verified) ; POST `submit`, `verify`, `approve`, `critical-call` ; POST `amend` (`reason` required, trail kept) ; POST `images` multipart `image` (jpeg/png/webp sniffed by content, 15 MB, max 40 per report, stored encrypted on the PHI disk) `caption?`.

## Analyzer integration

**Machine endpoint** `POST /api/v1/analyzer/messages` (no session, no CSRF, no cookies). Body = raw HL7 v2 ORU^R01 or ASTM E1394 text (or CSV, see below).
Headers: `X-Analyzer-Key: <instrument api_key_id>`, `X-Analyzer-Timestamp: <unix seconds>`, `X-Analyzer-Signature: hex(HMAC-SHA256(secret, "<timestamp>\n<raw body>"))`. Window 300 s. Every auth failure returns the same `401` (no key oracle); failures are throttled per IP (30/min) and per instrument (600/min).
Responses: `202 {data:{message_id,status,created,queued,duplicate:false}}`; identical redelivery `200` with `duplicate:true` (sha256 idempotency); unparsable `422 {error:{code:"unprocessable_message"}}` and nothing stored.
Processing: raw message stored encrypted; each result mapped through `analyzer_test_maps` (code -> parameter, with `multiplier`); sample found by barcode inside the instrument's own lab; created as `source=analyzer`, `status=entered`, by the system user; flags recomputed by LIS rules; critical values notify `results.notify_critical`. Anything unmapped/unmatched/flagged/duplicate becomes a **review item**. A person's entered or a released value is never overwritten. Auto-verify (per department rules) only releases clean, non-delta-failed values and still needs a human approval.
Management endpoints (session): GET `/lab/analyzer/messages` (filters instrument_id,status,protocol,sample_barcode,run_id,branch_id,external_message_id,from,to,has_queued), GET `/lab/analyzer/queue` (filters status,reason,instrument_id,sample_id,parameter_id,analyzer_message_id,analyzer_code,branch_id,from,to), POST `/lab/analyzer/queue/{id}/accept` `{parameter_id?,order_item_id?,value?,remember_mapping?}` (`remember_mapping` stores the code map; one code per parameter per instrument), POST `.../reject` `{reason}`, POST `/lab/analyzer/import-csv` multipart `instrument_id`, `file` with header `barcode,code,value[,unit,flag,run_id]`. Permission `analyzer.review`.
Parsers live in `app/Services/Analyzer` behind the `AnalyzerParser` interface (HL7, ASTM, CSV); the TCP listener will call `AnalyzerIngestionService::ingest()`.

## Notifications (bell)

GET `/lab/notifications` (filters unread, event, from, to), GET `/lab/notifications/unread-count` -> `{data:{unread,latest_at,realtime}}` (poll every 20-30 s), POST `/lab/notifications/read` `{ids?}` (omit = all), GET/PUT `/lab/notifications/preferences` `{preferences:{event:{in_app:bool,email:bool}}}`.
Events: `critical_result`, `result_ready_to_verify`, `result_ready_to_approve`, `sample_rejected`, `stock_alert`, `invoice_due`, `shift_reminder`, `approval_requested`, `approval_decided`. Payloads carry ids and short labels only (no PHI). Preferences are honoured at send time; email is a generic PHI-free message.
Schedule: `lab:notify-reminders` daily 07:00 (overdue invoices, long-open shifts, low stock, expiring batches; once per subject per day).
Realtime (optional): set `LAB_REALTIME=true` (`config('lab.realtime')`) to also broadcast `lab.notification` on private channel `company.{companyId}.user.{userId}` (Reverb). The UI must work with polling alone.
