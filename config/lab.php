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

    /* A temporary patient-portal password is valid this many hours. */
    'portal_temp_password_hours' => (int) env('LAB_PORTAL_TEMP_PASSWORD_HOURS', 72),

    /* Stored notifications that were read are deleted after this many days (model:prune). */
    'notification_retention_days' => (int) env('LAB_NOTIFICATION_RETENTION_DAYS', 90),

    /* Delta check: a result moving more than this percent from the previous approved value is flagged for the technician. */
    'delta_check_percent' => (float) env('LAB_DELTA_CHECK_PERCENT', 50),
];
