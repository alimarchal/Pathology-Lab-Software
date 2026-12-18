<?php

return [

    /*
    | Key for the patient blind indexes (HMAC of cnic/phone/email). Defaults to a key derived from APP_KEY, so a plain install needs
    | nothing. Set LAB_BLIND_INDEX_KEY (base64:...) to keep exact-match search working across an APP_KEY rotation; changing it later
    | requires `php artisan lab:encrypt-patients --reindex`.
    */
    'blind_index_key' => env('LAB_BLIND_INDEX_KEY'),

    /*
    | Private disk for PHI files (report PDFs, imaging attachments, signatures). Never web-served; contents are additionally
    | encrypted by App\Support\Storage\EncryptedStorage (AES-256 via the app key) before they touch the disk.
    */
    'phi_disk' => env('LAB_PHI_DISK', 'phi'),

    /* A temporary patient-portal password (printed on the report) is valid this many hours: 30 days (addendum 19). */
    'portal_temp_password_hours' => (int) env('LAB_PORTAL_TEMP_PASSWORD_HOURS', 720),

    /* A portal account holds ONE session; a session idle this long no longer blocks a new sign-in. */
    'portal_idle_minutes' => (int) env('LAB_PORTAL_IDLE_MINUTES', 15),

    /* Wrong date of birth / phone digits at first sign-in: lock the account for this long after this many misses. */
    'portal_second_check_max' => (int) env('LAB_PORTAL_SECOND_CHECK_MAX', 5),
    'portal_lock_minutes' => (int) env('LAB_PORTAL_LOCK_MINUTES', 15),

    /* Stored notifications that were read are deleted after this many days (model:prune). */
    'notification_retention_days' => (int) env('LAB_NOTIFICATION_RETENTION_DAYS', 90),

    /* Delta check: a result moving more than this percent from the previous approved value is flagged for the technician. */
    'delta_check_percent' => (float) env('LAB_DELTA_CHECK_PERCENT', 50),
    /*
    | Real-time push (Laravel Reverb). Off by default: stored notifications + polling (GET /lab/notifications/unread-count) always work.
    | Turn on only when a Reverb/Pusher-compatible server is running; the broadcast events then fire next to the stored ones.
    */
    'realtime' => (bool) env('LAB_REALTIME', false),

    /* Result sheet: a value inside the normal range but within this percent of the range width from a limit is shown as "borderline". 0 = off. */
    'borderline_percent' => (float) env('LAB_BORDERLINE_PERCENT', 5),

    /* Turn-around cap (hours) by priority; the longer of this and the test TAT never applies, the shorter wins. null = test TAT only. */
    'priority_tat_hours' => ['routine' => null, 'urgent' => 6, 'stat' => 2],

    /* Orders/billing/results defaults; every key can be overridden per company/branch in the settings table. */
    'defaults' => [
        'reports.print_portal_credentials' => true, // boxed "Online access" block on every printed report (addendum 19)
        'portal.auto_issue_on_report' => true, // create the patient's portal login when their first report is issued
        'reports.show_range_source' => false, // print "Reference ranges: <source>" footnote (addendum 18)
        'results.allow_self_approval' => false,
        'results.require_sample_collected' => false,
        'orders.edit_hours' => 24,
        'invoice.due_days' => 7,
        'shift.max_open_hours' => 14,
    ],
];
