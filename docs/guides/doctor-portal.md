# Referring-doctor portal

Referrers (doctors and clinics in `referrers`) can have their own login to follow the patients they referred.

## Staff: issuing access
Open the referrer screen and use the "Doctor portal access" card (permission `referrers.portal_manage`).
- Issue: creates a doctor account and shows a temporary password once. It is valid for 168 hours and must be changed at first login.
- Reset: issues a new temporary password and ends the active session.
- Disable / enable: blocks or restores sign-in immediately.
Every action is written to the audit log.

## What the doctor sees
- Orders for their own referred patients only (company-scoped), with a stage: booked, collected, processing, ready.
- Report-ready notifications (in-app, plus email carrying only the order number and lab name).
- Download of approved, current reports. Draft, unapproved and superseded reports are never listed or served.
- Read-only referral and commission summary from `referrer_commissions`, and a profile.

## Report access rules
1. Patient setting `referrer_report_access`: inherit, allow or deny. Deny always wins.
2. Inherit follows the company setting `referrer_portal.reports_default` (default: allow).
3. Tests flagged `is_confidential` are never downloadable by the doctor; the stage stays visible.
Anything not yours or not allowed returns 404 (no existence leak).

## Security
Separate account type with a route wall (doctor users reach only `doctor.*` routes), single active session, lockout after 5 failures for 15 minutes, login throttling, session regeneration on login, CSRF on every write, forced password change. A second factor is not required.
