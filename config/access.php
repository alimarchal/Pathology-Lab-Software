<?php

use App\Models\Branch;
use App\Models\Insurance\Claim;
use App\Models\Insurance\InsurerRemittance;
use App\Models\Insurance\PatientCoverage;
use App\Models\Insurance\Preauthorization;
use App\Models\Order\Order;
use App\Models\Party\Patient;

/*
| Access control, API, storage and security settings (kept apart from config/lab.php so each area owns its file).
| Every value here can be overridden in .env; see .env.example for the full list.
*/

return [

    'password' => [
        'min_length' => (int) env('LAB_PASSWORD_MIN', 10),
        // Check new passwords against the Have I Been Pwned range API (k-anonymity, only a hash prefix leaves the server).
        'check_breached' => (bool) env('LAB_PASSWORD_CHECK_BREACHED', false),
        // A staff temporary password (create user / reset) is valid for this long; after it the account must be reset again.
        'temp_password_hours' => (int) env('LAB_TEMP_PASSWORD_HOURS', 72),
    ],

    'security' => [
        // off | report-only | enforce. Production defaults to enforce, everything else to report-only (violations are logged, nothing breaks).
        // An empty LAB_CSP_MODE= line (as in .env.example) or an unknown word falls back to that default: it must never silently downgrade production.
        'csp_mode' => in_array($cspMode = strtolower(trim((string) env('LAB_CSP_MODE', ''))), ['off', 'report-only', 'enforce'], true)
            ? $cspMode
            : (env('APP_ENV') === 'production' ? 'enforce' : 'report-only'),
        'csp_report_uri' => env('LAB_CSP_REPORT_URI', '/csp-report'),
        'hsts' => (bool) env('LAB_HSTS', env('APP_ENV') === 'production'),
        // Extra origins (space separated) appended to connect-src / img-src, e.g. a Reverb host or a CDN for logos.
        'extra_connect_src' => env('LAB_CSP_CONNECT_SRC', ''),
        'extra_img_src' => env('LAB_CSP_IMG_SRC', ''),
    ],

    'api' => [
        'token_ttl_minutes' => (int) (env('LAB_API_TOKEN_TTL_MINUTES') ?: 60 * 24 * 30), // an empty line in .env means the default, not "expired at once"
        'default_rate_limit' => (int) env('LAB_API_RATE_LIMIT', 120),   // requests / minute / token
        'max_rate_limit' => (int) env('LAB_API_MAX_RATE_LIMIT', 1200),
        'login_rate_limit' => (int) env('LAB_API_LOGIN_RATE_LIMIT', 10), // attempts / minute / IP+login
        'max_tokens_per_user' => (int) env('LAB_API_MAX_TOKENS', 20),
    ],

    /*
    | File storage (section 15 of the addendum). Disks `private`, `phi` and `public_assets` are defined in config/filesystems.php and
    | follow FILESYSTEM_DISK (local|s3). `presign_ttl` = how long a direct-to-S3 upload URL lives, `download_ttl` = signed download link.
    */
    'storage' => [
        'presign_ttl_minutes' => (int) env('LAB_UPLOAD_PRESIGN_MINUTES', 15),
        'download_ttl_minutes' => (int) env('LAB_DOWNLOAD_URL_MINUTES', 5),
        'checksum_verify_max_bytes' => (int) env('LAB_CHECKSUM_VERIFY_MAX_MB', 25) * 1024 * 1024,
        'thumbnail_px' => (int) env('LAB_THUMBNAIL_PX', 320),
        'pending_upload_grace_hours' => 24,
    ],

    /*
    | Attachment kinds: which disk, whether the bytes are additionally encrypted by the app (EncryptedStorage), the allowed MIME types
    | (checked against the REAL content, never the client header), the size cap and the permissions needed. Kinds that are encrypted
    | by the app cannot be uploaded straight to S3 from the browser (the server must see the bytes); rely on bucket SSE for big imaging.
    */
    'attachment_kinds' => [
        'imaging' => ['disk' => 'phi', 'encrypt' => false, 'max_kb' => 51200, 'view' => 'results.view', 'upload' => 'results.enter',
            'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/dicom'], 'thumbnail' => true],
        /* Pictures sent by instruments (histograms, scattergrams, ECG/ultrasound/microscope snapshots). Re-encoded PNG/JPEG only (see AnalyzerImageService). */
        'analyzer_image' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 5120, 'view' => 'results.view', 'upload' => 'results.enter',
            'mimes' => ['image/png', 'image/jpeg'], 'thumbnail' => true],
        'result_file' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 10240, 'view' => 'results.view', 'upload' => 'results.enter',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'], 'thumbnail' => true],
        'patient_document' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 10240, 'view' => 'patients.view', 'upload' => 'patients.update',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'], 'thumbnail' => true],
        'report_pdf' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 20480, 'view' => 'reports.view', 'upload' => 'reports.sign',
            'mimes' => ['application/pdf'], 'thumbnail' => false],
        'signature' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 1024, 'view' => 'signatures.manage', 'upload' => 'signatures.manage',
            'mimes' => ['image/png', 'image/jpeg'], 'thumbnail' => false],
        'branding' => ['disk' => 'public_assets', 'encrypt' => false, 'max_kb' => 2048, 'view' => 'branding.view', 'upload' => 'branding.manage',
            'mimes' => ['image/png', 'image/jpeg', 'image/webp'], 'thumbnail' => false],
        'qc_file' => ['disk' => 'private', 'encrypt' => false, 'max_kb' => 10240, 'view' => 'qc.view', 'upload' => 'qc.run',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png', 'text/csv', 'text/plain'], 'thumbnail' => false],
        'finance_receipt' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 10240, 'view' => 'finance.view', 'upload' => 'finance.expense_create',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'], 'thumbnail' => false],
        // prescription, ID-card copy, authorisation letter, remittance advice (Insurance & claims)
        'insurance_file' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 10240, 'view' => 'insurance.view', 'upload' => 'insurance.view',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'], 'thumbnail' => true],
        // Reports brought over from an old system (lab:import legacy-reports): read-only documents on a patient, never structured results.
        'legacy_report' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 10240, 'view' => 'patients.view', 'upload' => 'patients.import',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'], 'thumbnail' => false],
        'order_file' => ['disk' => 'phi', 'encrypt' => true, 'max_kb' => 10240, 'view' => 'orders.view', 'upload' => 'orders.update',
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'], 'thumbnail' => true],
    ],

    /* What an attachment may hang on (alias => model). The target is looked up through its tenant scope, so another lab's id is a 404. */
    'attachable_types' => [
        'patient' => Patient::class,
        'order' => Order::class,
        'branch' => Branch::class,
        'insurance_coverage' => PatientCoverage::class,
        'insurance_preauth' => Preauthorization::class,
        'insurance_claim' => Claim::class,
        'insurance_remittance' => InsurerRemittance::class,
    ],
];
