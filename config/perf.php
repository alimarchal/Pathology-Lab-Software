<?php

/*
 * Database operations settings (partition maintenance, retention, health thresholds). Nothing here changes request handling.
 * See docs/database.md.
 */
return [
    // lab:partitions:maintain keeps this many FUTURE years of partitions ready for audit_logs and stock_movements (default 2: a missed run is harmless)
    'partition_years_ahead' => (int) env('LAB_PARTITION_YEARS_AHEAD', 2),

    // lab:partitions:archive only touches whole yearly partitions whose newest possible row is older than this many years.
    // Clinical audit trails are usually kept for the legal retention period of the report itself; adjust to your jurisdiction.
    'retention_years' => [
        'audit_logs' => (int) env('LAB_RETENTION_AUDIT_YEARS', 8),
        'stock_movements' => (int) env('LAB_RETENTION_STOCK_YEARS', 10),
    ],

    // where lab:partitions:archive --export writes gzip'd COPY files
    'archive_path' => env('LAB_ARCHIVE_PATH', storage_path('app/archive')),

    // lab:db:health warns above these
    'health' => [
        'long_transaction_seconds' => 30,
        'idle_in_transaction_seconds' => 60,
        'dead_tuple_ratio' => 0.20,
        'cache_hit_ratio_min' => 0.95,
    ],
];
