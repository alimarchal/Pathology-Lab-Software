<?php

/* The installed code's version comes from the VERSION file at the project root (written by bin/make-release.sh, shown in Settings > Backups and installed.json). */
$version = is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : '0.0.0-dev';

return [

    'version' => $version,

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

    /* Tube numbering (Settings > Sample numbering): longest number accepted, and the sample-ID length most analyzers take over HL7 / ASTM (longer is allowed with a warning). */
    'sample_numbering' => ['max_length' => 30, 'analyzer_limit' => 20],

    /* Orders/billing/results defaults; every key can be overridden per company/branch in the settings table. */
    'defaults' => [
        'print.colour_mode' => 'colour', // colour|mono: what the Print buttons (reports, invoices) render; Download / WhatsApp / e-mail stay colour unless mono is picked explicitly
        'print.orientation' => 'portrait', // portrait|landscape: A4 / A5 invoices and receipts
        'print.thermal_width' => 80, // 80|58 mm receipt roll
        'invoices.print_sample_ids' => false, // optional "Samples" list (tube type + barcode) on the printed invoice
        'invoices.print_portal_credentials' => true, // "Online access" block (portal address, login, password) on invoices and receipts
        'reports.print_portal_credentials' => false, // the same block on the lab report too
        'portal.force_password_change' => false, // on = the printed password expires and the patient must choose an own one at first sign-in
        'portal.auto_issue_on_report' => true, // create the patient's portal login when their first report is issued
        'reports.show_unreviewed_note' => true, // print "Some reference ranges in this report have not been clinically reviewed" (English and Urdu) while that is so
        'reports.show_range_source' => false, // print "Reference ranges: <source>" footnote (addendum 18)
        'results.allow_self_verification' => false, // on = the person who typed a result may also verify it (labs with one or two people)
        'results.allow_self_approval' => false, // on = the person who typed a result may also approve it
        'results.one_step_approval' => false, // on = no separate verify step anywhere: Approve verifies and approves in one act (WorkflowResolver)
        'results.verifier_can_approve' => false, // on = whoever holds results.verify (imaging.verify) may also approve; see EffectivePermissions::delegatedFrom()
        'results.block_unreviewed_ranges' => false, // refuse approval / report issue while a range used by a result is not clinically reviewed (the installer turns it on in production)
        'results.require_sample_collected' => false,
        'orders.edit_hours' => 24,
        'invoice.due_days' => 7, // an invoice without an agreed date counts as overdue this many days after it was issued (one value for every lab: lists and dashboard read it inside their SQL)
        // kinds of discount offered at the counter (Settings > Discounts): usual size and the most that type may ever give; who may give it without approval = discount_policies / the user's own limit
        'billing.discount_types' => [
            ['key' => 'senior', 'name' => 'Senior citizen', 'name_ur' => 'بزرگ شہری', 'mode' => 'percent', 'value' => 10, 'max_percent' => 20, 'active' => true],
            ['key' => 'staff', 'name' => 'Staff and family', 'name_ur' => 'عملہ اور خاندان', 'mode' => 'percent', 'value' => 20, 'max_percent' => 50, 'active' => true],
            ['key' => 'doctor', 'name' => 'Doctor\'s request', 'name_ur' => 'ڈاکٹر کی سفارش', 'mode' => 'percent', 'value' => 10, 'max_percent' => 30, 'active' => true],
            ['key' => 'needy', 'name' => 'Needy patient', 'name_ur' => 'مستحق مریض', 'mode' => 'percent', 'value' => 50, 'max_percent' => 100, 'active' => true],
            ['key' => 'free', 'name' => 'Free of charge', 'name_ur' => 'مفت', 'mode' => 'percent', 'value' => 100, 'max_percent' => 100, 'active' => true],
        ],
        'shift.max_open_hours' => 14,
        'home_collection.charge' => '0.00',
    ],
];
