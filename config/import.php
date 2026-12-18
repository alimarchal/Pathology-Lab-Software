<?php

/* Data migration from an old system (docs/guides/data-migration.md). */
return [
    // Rows one file may hold (the web wizard is stricter: bigger files go through `php artisan lab:import`, which has no timeout).
    'max_rows' => (int) env('IMPORT_MAX_ROWS', 100000),
    'web_max_rows' => (int) env('IMPORT_WEB_MAX_ROWS', 5000),
    'web_max_kb' => (int) env('IMPORT_WEB_MAX_KB', 5120),
    'web_zip_max_kb' => (int) env('IMPORT_WEB_ZIP_MAX_KB', 102400),

    // Errors listed in a report (the count is always exact).
    'report_error_limit' => 200,
    'preview_rows' => 20,

    // A person with an estimated birth date (age given) counts as the same patient when the dates are within this many days.
    'duplicate_dob_tolerance_days' => 400,
];
