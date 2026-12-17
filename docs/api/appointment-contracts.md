# Appointments and booking: JSON contract

Spec: `docs/superpowers/specs/2026-12-17-addendum-decisions.md` section 24. Routes: `routes/appointments.php` (one include in `routes/web.php`).
Staff routes need a session and `Accept: application/json` (pages answer Inertia in a browser, JSON otherwise). Errors use the standard envelope
`{message, reason?, errors?, context?}`; `reason` is the stable business code.

## Permissions

| Permission | Allows | Default roles |
|---|---|---|
| `appointments.view` | list, calendar, availability, detail, route sheet, message preview | Receptionist, Phlebotomist, Branch Manager, Owner |
| `appointments.create` | book, edit, reschedule, cancel, confirm/arrive/dispatch/collect/complete/no-show, convert, remind | Receptionist, Branch Manager, Owner |
| `appointments.manage` | Settings > Appointments (hours, scanners/routes, closed days, online booking) | Branch Manager, Owner |
| `appointments.override` | book or move into a full slot with a reason | Branch Manager, Owner |

A Phlebotomist with `home_collections.complete` may also dispatch and collect their own visits. Converting needs `orders.create` as well.
Every query is scoped to company and branch (fail-closed); a foreign id is a 404. Pick a single branch first: calendar, availability and settings answer 409 `branch_required` otherwise.

## Model

- Types: `lab_visit`, `home_collection`, `centre_visit`, `corporate`, `imaging`. Sources: `phone`, `walk_in`, `whatsapp`, `web_link`, `corporate`, `portal`.
- Statuses: `requested`, `confirmed`, `reminded`, `rescheduled`, `arrived`, `dispatched`, `collected`, `completed`, `cancelled`, `no_show`.
  Flow: requested/confirmed/reminded/rescheduled -> arrived (walk-in types) or dispatched (home) -> collected -> completed; cancel and no-show from any open state.
  Anything else is 409 `invalid_transition`. Live statuses hold capacity; cancelled and no_show release it.
- Capacity: slot capacity comes from the resource (`capacity_per_slot`) or the schedule window; a route may also have `daily_capacity`.
  Booking takes a row lock on `appointment_day_locks` (resource|centre|branch + date) in one transaction, then counts live bookings.
  Full slot: 409 `slot_full`; full day: 409 `day_full`. With `appointments.override` send `override_reason` (3+ characters); it is stored on the booking, in history and in the audit log.
- Patient: `patient_id` or `new_patient`. A phone is not unique (households). `new_patient` with a phone that already belongs to patients answers 409 `household_exists` with the cards in `context`; resend with `confirm_household: true` to create a new family member anyway.
  The same patient twice in one slot: 409 `patient_double_booked`.
- Numbers: `APT-{yy}-{000001}` per branch and year from the locked `number_sequences` table.

## Staff endpoints

| Method and path | Purpose |
|---|---|
| `GET /appointments` | List. Filters: `status,type,source,patient_id,resource_id,collection_centre_id,referrer_id,corporate_client_id,branch_id,created_by` (exact); `appointment_no,patient_name,mrn,city` (partial); `from,to,today,open,has_order,has_advance,test_id,min_total,max_total`. Sorts: `appointment_date,slot_start,appointment_no,status,type,patient_name,created_at,estimated_total`. Includes: `items,resource`. `per_page`. Row: id, appointment_no, status, type, appointment_date, slot_start, slot_end, resource_name, order_id, estimated_total, advance_amount, item_count, patient_name, patient_mrn. |
| `GET /appointments/calendar?date&channel=lab\|home\|imaging&collection_centre_id` | `{date, channel, timezone, columns:[{resource, closed, daily, slots:[{start,end,capacity,booked,open,past}], appointments:[...]}]}` |
| `GET /appointments/resources` | Active scanners, rooms and routes of the branch |
| `GET /appointments/availability?type&date&resource_id&collection_centre_id` | `{data:{date, closed, slots[], daily}}` |
| `GET /appointments/next-free?type&from&resource_id` | Next three days with a free slot: `[{date,start,open}]` |
| `POST /appointments` | Book (see fields below). 201 `{message, data:{id, appointment_no, status, type, patient_id, date, slot_start, slot_end, resource_id, order_id}}`. Sends the confirmation (queued). |
| `GET /appointments/{id}` | Detail: patient, resource, items with prep lines, advance, history, messages, `actions`, `can` |
| `PATCH /appointments/{id}` | Notes, address, items, contact. 409 `not_editable` once closed |
| `POST /appointments/{id}/reschedule` | `{date, slot_start, resource_id?, reason?, override_reason?}`; same capacity rules; status becomes `rescheduled`; notifies |
| `POST /appointments/{id}/cancel` | `{reason}` required; releases capacity; notifies |
| `POST /appointments/{id}/{confirm\|arrive\|dispatch\|collect\|complete\|no-show}` | Status step, optional `reason` |
| `POST /appointments/{id}/convert` | One click to an order through `OrderService`. Body optional: `priority, collect_now, coupon_code, clinical_notes, payments[]`. 201 `{data:{created:true, order, invoice}}`; again: 200 `created:false` with the same order (idempotent; at most one live order per appointment, enforced by a partial unique index). Items, referrer, centre, corporate, home-collection address and visit charge are carried over; the advance becomes a payment once. |
| `GET /appointments/{id}/message?kind=confirmation\|reminder` | `{data:{text, whatsapp_url, prep[]}}` click-to-send text |
| `POST /appointments/{id}/remind` | Send now on the configured channels (20 per minute) |
| `GET /appointments/summary` | Today's counts: `today, upcoming, attended, no_shows, home_pending, cancelled` |
| `GET /appointments/route-sheet?date&resource_id&mine` | Home visits in visiting order: seq, time, patient, age/sex, phone, address, maps_url, tests, fasting, to_collect |

Book fields: `patient_id | new_patient{name,sex,age_years|dob,phone,email}`, `confirm_household`, `type`, `source`, `date` (Y-m-d), `slot_start` (H:i), `resource_id`, `collection_centre_id`, `corporate_client_id`, `referrer_id`,
`items[{type:test|package,id}]`, `address, city, zone, latitude, longitude, visit_charge` (home), `contact_phone`, `notes`, `advance_amount, advance_method, advance_reference`, `override_reason`.

## Settings endpoints (`appointments.manage`)

`GET /settings/appointments` (page: settings, resources, schedules, blackouts, phlebotomists), `PUT /settings/appointments` (public_booking_enabled, public_types, min_notice_minutes, max_advance_days,
public_cancel_cutoff_minutes, send_confirmation, send_reminders, channels, `rotate_link`), `POST|PUT|DELETE /settings/appointments/resources[/{id}]`,
`PUT /settings/appointments/schedule` (`{channel, resource_id?, collection_centre_id?, windows[{weekday 0-6, opens_at, closes_at, slot_minutes, capacity, is_active}]}`; overlapping windows: 422 `schedule_overlap`),
`POST|DELETE /settings/appointments/blackouts[/{id}]`. A resource with upcoming live bookings cannot be removed (409 `resource_in_use`). A branch gets default Mon-Sat hours the first time its schedule is read.

## Public endpoints (no login)

All are signed URLs (`signed` middleware, tampering is 403) and rate limited (`public-appointments`: per IP and per link; `public-booking`: bookings per hour per IP; 429).

- `GET /a/{appointment}` manage page, `GET /a/{appointment}/slots?date=`, `POST /a/{appointment}/reschedule {date, slot_start}`, `POST /a/{appointment}/cancel`.
  The page shows the first name, time, type and booking number only; no phone, MRN, tests, address or prices. Changes are refused inside `public_cancel_cutoff_minutes` (409 `too_late`). The signed URLs for the actions are in `appointment.urls`.
- `GET /book/{branch}` (+ `/slots`, `POST /book/{branch}`): optional online booking, off by default (404 until switched on). The link carries the branch link version; "Make a new link" in Settings invalidates old links.
  POST: `{type, date, slot_start, name, phone, address?, website}`; `website` is a honeypot (filled = a silent fake success, nothing stored). Public bookings are created as `requested` with source `web_link`, never override capacity, honour minimum notice and booking horizon.

## Messaging

Confirmation on booking and confirm, `reminder_24h` and `reminder_2h` from the scheduler, `rescheduled`, `cancelled`, and `manual`. One `appointment_messages` row per appointment, kind and channel (unique), so an automatic
message is never sent twice; SMS and e-mail failures retry up to `appointments.max_attempts`. Channels per branch: WhatsApp, SMS (the configured `SmsProvider`), e-mail.

WhatsApp goes through `App\Services\Messaging\WhatsApp\WhatsAppService` (queue, retry, STOP opt-out, daily cap, approved templates): `appointment_confirmation` for booking, confirm, reschedule and manual sends,
`appointment_reminder` for both reminders, idempotency key `appt:{id}:{kind}`. While the Cloud API is off (no keys in `.env`), and for cancellations (no template), the row becomes status `link` and the reception screen offers the
click-to-send `wa.me` link (`GET /appointments/{id}/message`). Delivery is logged in `notification_logs` with a masked recipient and no body. Prep text (fasting, test preparation) is built from the tests' own fields in English or
Urdu and never names a test.

## Scheduler

`appointments:send-reminders` (every 5 minutes) and `appointments:mark-no-shows` (every 15 minutes: live, unattended, `no_show_after_minutes` after the slot ended; releases capacity). Both are idempotent and audited.

## Audit

Create, update, reschedule, cancel, each status step, override, convert, message sent, settings and schedule changes, route sheet views and appointment detail views write to the audit log; status changes also go to the append-only `appointment_status_history`.
