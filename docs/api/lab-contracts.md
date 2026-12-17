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
| GET `/lab/patients/search?q=` | typeahead (name trigram or exact phone/CNIC/MRN). Returns `{data: [card], households: [{id,size}]}`: every direct hit PLUS the rest of its household (same phone = family), direct hits first (`matched:true`). Card: `id,mrn,name,sex,dob,dob_is_estimated,household_id,relation,is_guardian,last_visit_at,visit_count,balance_due,phone_hint ("•••• 4567"),is_vip,is_infectious_risk,is_pregnant,alert_note,matched`. `?household=0` returns only the direct hits. Constant query budget (matches, households, members, last visits, balances). Used by the counter finder and the appointment drawer |
| POST `/lab/patients/check-duplicates` | `{phone?, cnic?, name?, dob? | age_years?, sex?}` returns candidates scored on name (word by word) + birth date (+-1 year for estimated ages) + phone. `strength`: `likely` (same name and birth date, `blocking:true`), `possible`, `family` (same phone or CNIC, another person: never a blocker). Rows carry `household_id`, `relation`, `score` |
| POST `/lab/patients` | register. Body: name, sex, dob or age_years/age_months/age_days, phone, cnic, email, address, city, guardian_name, blood_group, flags, alert_note, `confirm_duplicate`. MRN auto-issued. `household_id` + `household_relation` + `is_guardian` register the person into that household (blank phone/address/city are taken from its primary contact; a minor gets the guardian's name). Without `household_id`, a phone joins the oldest household with that phone (or opens one, patient = primary `self`). Only a `likely` duplicate answers 409 `duplicate_patient` with `context.candidates` unless `confirm_duplicate` is true; the same phone or CNIC with another name/birth date is a family member |
| GET/PATCH `/lab/patients/{id}` | show / edit |
| POST `/lab/patients/{id}/merge` | `{into_id, reason}` merge duplicate into survivor (moves orders/invoices/appointments; source gets `merged_into_id`) |
| GET `/lab/patients/{id}/family` | `{data: {household: {id,name,primary_patient_id,phone_hint}|null, members: [card]}}` (the patient first) |
| POST `/lab/patients/{id}/family` | add a family member to this patient's household (opens one when missing). Body: `name, sex, dob | age_years.., household_relation (self/spouse/child/parent/sibling/other), is_guardian?, confirm_duplicate?` + optional overrides (`phone,address,city,cnic,email,guardian_name,blood_group,alert_note`). 201 `data` = patient detail. Same duplicate rule as registration [patients.create] |
| PATCH `/lab/patients/{id}/household` | `{household_relation?, is_guardian?}` edit the member's relation / guardian flag (audited `household_membership_changed`) [patients.update] |
| GET `/lab/patients/{id}/timeline` | chronological orders, invoices, results released, reports, amendments |

### Households and repeat-test awareness (addendum 26)

A phone number is never unique. `households` (company level) group the patients that share a phone (only the keyed blind index is stored there; the phone stays encrypted on each patient). Changing a patient's phone moves them to the household of the new number (alone in the household: the household follows). Merging a patient hands the household over (the oldest remaining member becomes primary) or closes it when empty. Backfill of existing patients: migration `2026_12_27_020001` groups them by phone index, oldest registration = primary.

Repeat awareness (also used by the appointment booking drawer). Counter permissions apply (any of `orders.create`, `orders.view`, `results.view`, `patients.view`, `appointments.create`, `appointments.view`); other company = 404. It only warns, nothing ever blocks.

| method uri | purpose |
|---|---|
| GET `/lab/patients/{patient}/repeat-check?items=test:UUID,package:UUID` (`exclude_order_id?`) | one answer per requested item, in request order: `{type,id,status,tests:[{test_id,code,name,status,window_days,last_done_at,days_ago,order_id,order_no,open_order_id,open_order_no,result:{parameter,value,unit,flag,abnormal_count,parameter_count,order_id,order_no,at}|null}],tests_total?}`. `status`: `open_today` (red: an identical order is open today) > `within_window` (amber: done less than `repeat_warning_days` ago) > `info` (done before, outside the window or no window) > `null` (never done). A package is checked per contained test (`tests` lists only those done before, `tests_total` the package size, its `status` is the worst). Max 100 items; constant query budget (<= 5 queries) |
| GET `/lab/patients/{patient}/recent-tests` | the patient's distinct tests, newest first, with the same per-test shape (patient page history) |
| GET `/lab/patients/{patient}/previous-result/{test}` | the latest released result set of one test: `{data: null | {order_id,order_no,at,parameters:[{name,value,unit,flag,range}]}}`. The read is audited (`viewed`, `via: previous-result`) |

`tests.repeat_warning_days` (smallint, NULL or 0 = never warn) is editable in the admin test editor (`PATCH /admin/api/catalog/tests/{id}`, 0..3650, shown in `GET .../{id}`). Catalog seeding fills only EMPTY windows with conservative defaults (`App\Support\Lab\RepeatWindows`: HbA1c 60, lipid 30, CBC 3, vitamin D 90, TSH/thyroid 60, B12/ferritin/iron 60, LFT 14, RFT/electrolytes 7, glucose 1, hepatitis/HIV/PSA 30, cultures/urine/stool/dengue/malaria 3, PT/INR 3, cortisol/hCG 7); a lab's own value, including 0, is never overwritten.

`POST /lab/orders` accepts an optional `repeat_note` (<= 255). When any ordered test is `open_today` or `within_window` the order is still created and an audit entry `repeat_test_override` (tests, status, last_done_at, days_ago, window, previous order, note) is written on the order. No permission is needed to override.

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
Parsers live in `app/Services/Analyzer` behind the `AnalyzerParser` interface (HL7, ASTM, CSV); the TCP listener (`php artisan analyzer:listen`) and the file-drop watcher (`analyzer:watch`) call `AnalyzerIngestionService::ingest()`. Operations guide: `docs/analyzers.md`.

### Analyzer wave 2 (addendum 27)

* **Mode** per instrument `manual_only|auto_import_review|auto_import_direct|off` (`instruments.analyzer_mode`, null = department default `departments.analyzer_mode`, default `manual_only`). Ingest response (`data`): `message_id,status,created,queued,conflicts,images,images_rejected,mode,duplicate`; `off` -> `status: discarded`. Review mode queues with reason `awaiting_review`.
* GET `/lab/analyzer/messages/{id}` -> `{data:{...message, payload (picture data replaced by a placeholder), mode_applied, can_reprocess, images:[{id,kind,label,match_status,barcode,print_on_report,thumb_url,url}]}}`. POST `/lab/analyzer/messages/{id}/reprocess` (only a `manual_only` message with nothing applied; else 409 `not_reprocessable`) sends its values to the review queue.
* GET `/lab/analyzer/images?filter[match_status|instrument_id|kind|order_id|order_item_id]` (signed `thumb_url`/`url`); PATCH `/lab/analyzer/images/{id}` `{print_on_report?, kind?, label?, order_id?+order_item_id? (link an unmatched picture)}` (409 `image_unmatched` when toggling print on an unlinked picture); DELETE `/lab/analyzer/images/{id}` (soft delete + file removal).
* GET `/lab/analyzer/order-lookup?q=<order no or barcode, 3+ chars>[&parameter_id=]` -> orders with their test lines (the picker behind "accept without a sample"); POST `/lab/analyzer/queue/{id}/accept` now returns `data.conflict` (true when a typed value existed: both are kept).
* POST `/lab/results/conflicts/{id}/resolve` `{choice: manual|machine, note?}` (department enter permission; 422 `invalid_choice`, 409 `already_resolved`, 409 `use_amend`). Verify and approve skip results with an open conflict (`conflict_pending`).
* Result sheet payload additions: `rows[].conflict:{id,manual_value,machine_value,machine_unit,machine_flag,instrument,created_at}|null`, `sections[].images:[{id,kind,label,print_on_report,thumb_url,url,...}]`, `order_images` (pictures of the order not tied to a line), `result.instrument`.
* Admin (`/admin/api/instruments`): PATCH `{id}` accepts `analyzer_mode,tcp_port,tcp_allowed_ips,image_kind`; GET/PUT `department-modes[/{department}]`; GET/PUT `print-defaults[/{test}]`; GET/POST `profiles`, GET/PATCH/DELETE `profiles/{id}`, POST `profiles/{id}/maps`, PATCH/DELETE `profile-maps/{id}`, POST `{instrument}/apply-profile {profile_id}`. Codes: `conflict_pending`, `image_unmatched`, `not_reprocessable`, `invalid_choice`, `already_resolved`.
* Attachment kind `analyzer_image` (private, encrypted, png/jpeg, 5 MB, thumbnail).

## Notifications (bell)

GET `/lab/notifications` (filters unread, event, from, to), GET `/lab/notifications/unread-count` -> `{data:{unread,latest_at,realtime}}` (poll every 20-30 s), POST `/lab/notifications/read` `{ids?}` (omit = all), GET/PUT `/lab/notifications/preferences` `{preferences:{event:{in_app:bool,email:bool}}}`.
Events: `critical_result`, `result_ready_to_verify`, `result_ready_to_approve`, `sample_rejected`, `stock_alert`, `invoice_due`, `shift_reminder`, `approval_requested`, `approval_decided`. Payloads carry ids and short labels only (no PHI). Preferences are honoured at send time; email is a generic PHI-free message.
Schedule: `lab:notify-reminders` daily 07:00 (overdue invoices, long-open shifts, low stock, expiring batches; once per subject per day).
Realtime (optional): set `LAB_REALTIME=true` (`config('lab.realtime')`) to also broadcast `lab.notification` on private channel `company.{companyId}.user.{userId}` (Reverb). The UI must work with polling alone.
