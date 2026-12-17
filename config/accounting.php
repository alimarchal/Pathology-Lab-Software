<?php

/*
| Double-entry accounting (addendum section 22). Voucher numbers are drawn from the locked number_sequences table:
| one gapless counter per company + branch + voucher type + year, e.g. SV-MAIN-26-000001.
*/
return [
    /* Pakistani financial year starts 1 July (set 1 for a calendar-year company). Override per company with the setting accounting.fiscal_year_start_month. */
    'fiscal_year_start_month' => (int) env('ACCOUNTING_FY_START_MONTH', 7),

    'currency' => 'PKR',

    /* Voucher type code => number prefix ({branch} = branch code, {yy} = year of the entry date). */
    'voucher_prefixes' => [
        'JV' => 'JV-{branch}-{yy}-', 'SV' => 'SV-{branch}-{yy}-', 'RV' => 'RV-{branch}-{yy}-', 'PV' => 'PV-{branch}-{yy}-',
        'PU' => 'PU-{branch}-{yy}-', 'SJ' => 'SJ-{branch}-{yy}-', 'CM' => 'CM-{branch}-{yy}-', 'CV' => 'CV-{branch}-{yy}-', 'OB' => 'OB-{branch}-{yy}-',
    ],

    /* Ageing buckets in days past due (the first bucket is "not yet due"). */
    'ageing_buckets' => [30, 60, 90],
];
