<?php

// Seeder-owned rows that the corrected catalog no longer contains. `lab:seed-catalog --refresh` deletes ONLY the rows listed here
// (matched on natural keys) so that old/wrong seed data goes away without ever touching rows a lab added itself.
return [
    // test code => aliases removed (alias collisions / mis-labelled aliases, review section C)
    'aliases' => [
        'CBC-BASIC' => ['Hb', 'Hemoglobin', 'Haemoglobin'],
        'RFT' => ['UCE'],
        'CS-URINE' => ['Urine DR'],
        'THYROGLOB' => ['Tg'],
        'CRPQ' => ['CRP'],
        'THYAB' => ['Anti TPO'],
        'TPHA' => ['FTA-ABS'],
        'UREA' => ['BUN'],
        'FE' => ['Iron'],
        'PROG' => ['Day 21 progesterone'],
        'ADA' => ['Pleural ADA'],
    ],
    // "TESTCODE.PARAMCODE" => option labels removed (replaced by re-worded / re-flagged options, review A8, A9)
    'options' => [
        'TORCH.TOXG' => ['Positive'], 'TOXO.TOXG' => ['Positive'],
        'TORCH.RUBG' => ['Negative', 'Positive'], 'RUBELLA.RUBG' => ['Negative', 'Positive'],
        'TORCH.CMVG' => ['Positive'], 'CMVAB.CMVG' => ['Positive'],
        'TORCH.HSVPG' => ['Positive'],
        'VZV.VZVG' => ['Negative', 'Positive'], 'MEASLES.MEASG' => ['Negative', 'Positive'], 'MUMPS.MUMPG' => ['Negative', 'Positive'],
        'HBVPROF.P-ANTIHBS' => ['Non-reactive', 'Reactive'],
    ],
    // package code => test codes removed (double counting / inappropriate content, review section C)
    'package_items' => [
        'PKG-EXEC' => ['ELEC'], 'PKG-CARD' => ['ELEC'], 'PKG-LIVER' => ['GGT'], 'PKG-ANTE' => ['RUBELLA'],
        'PKG-FEVER' => ['TYPHIDOT'], 'PKG-WOMEN' => ['CA153'], 'PKG-BONE' => ['ALP', 'B12'], 'PKG-COUPLE' => ['TSH'],
    ],
];
