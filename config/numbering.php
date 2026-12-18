<?php

/*
 * Document numbering. Tokens in `prefix`: {yy} two-digit year, {branch} branch code.
 * yearly=true  -> one sequence row per year (counter restarts every 1 January).
 * scope=company -> branch_id NULL on the sequence (one counter for the whole company).
 * Unique indexes in the schema: orders/invoices/payments per branch, patients.mrn and samples.barcode per company
 * (so the sample prefix carries the branch code).
 */
return [
    'types' => [
        'patient_mrn' => ['prefix' => 'MRN-', 'padding' => 7, 'yearly' => false, 'scope' => 'company'],
        'order' => ['prefix' => 'ORD-{yy}-', 'padding' => 6, 'yearly' => true, 'scope' => 'branch'],
        'sample' => ['prefix' => 'S{branch}{yy}', 'padding' => 7, 'yearly' => true, 'scope' => 'branch'],
        'invoice' => ['prefix' => 'INV-{yy}-', 'padding' => 6, 'yearly' => true, 'scope' => 'branch'],
        'receipt' => ['prefix' => 'RCT-{yy}-', 'padding' => 6, 'yearly' => true, 'scope' => 'branch'],
        'refund' => ['prefix' => 'RFD-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'branch'],
        'commission_payout' => ['prefix' => 'CPO-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'branch'],
        'purchase_order' => ['prefix' => 'PO-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'branch'],
        'appointment' => ['prefix' => 'APT-{yy}-', 'padding' => 6, 'yearly' => true, 'scope' => 'branch'],
        'sample_transfer' => ['prefix' => 'TRF-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'branch'],
        'finance_entry' => ['prefix' => 'MIO-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'branch'],
        // insurance & claims: one counter per company (a claim number is quoted to the insurer, branches must not collide)
        'claim' => ['prefix' => 'CLM-{yy}-', 'padding' => 6, 'yearly' => true, 'scope' => 'company'],
        'preauth' => ['prefix' => 'PRE-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'company'],
        'claim_submission' => ['prefix' => 'SUB-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'company'],
        'insurer_remittance' => ['prefix' => 'REM-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'company'],
        'goods_receipt' => ['prefix' => 'GRN-{yy}-', 'padding' => 5, 'yearly' => true, 'scope' => 'branch'],
    ],
];
