<?php

/*
| Double-entry accounting (addendum section 22). Voucher numbers are drawn from the locked number_sequences table:
| one gapless counter per company + branch + voucher type + year, e.g. SV-MAIN-26-000001.
*/
return [
    /* Pakistani financial year starts 1 July (set 1 for a calendar-year company). Override per company with the setting accounting.fiscal_year_start_month. */
    'fiscal_year_start_month' => (int) env('ACCOUNTING_FY_START_MONTH', 7),

    'currency' => 'PKR',

    /*
    | Optional secret for the ledger hash chain. When set, every entry posted from then on is sealed with HMAC-SHA256 instead of plain SHA-256,
    | so someone who can write to the database but does not hold this key cannot recompute the chain after editing a row. Entries already in
    | the chain keep verifying as before (each company records the first HMAC-sealed sequence number). Keep the key out of the database, and
    | do not rotate or lose it: `accounting:verify-ledger` reports HMAC-sealed entries as unverifiable without it.
    */
    'ledger_hmac_key' => env('ACCOUNTING_LEDGER_HMAC_KEY'),

    /* Voucher type code => number prefix ({branch} = branch code, {yy} = year of the entry date). */
    'voucher_prefixes' => [
        'JV' => 'JV-{branch}-{yy}-', 'SV' => 'SV-{branch}-{yy}-', 'RV' => 'RV-{branch}-{yy}-', 'PV' => 'PV-{branch}-{yy}-',
        'PU' => 'PU-{branch}-{yy}-', 'SJ' => 'SJ-{branch}-{yy}-', 'CM' => 'CM-{branch}-{yy}-', 'CV' => 'CV-{branch}-{yy}-', 'OB' => 'OB-{branch}-{yy}-',
    ],

    /* Ageing buckets in days past due (the first bucket is "not yet due"). */
    'ageing_buckets' => [30, 60, 90],
];
