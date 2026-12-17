<?php

require_once __DIR__.'/_dsl.php';

return [
    T('GAAD', 'GAAD Score (Gender, Age, AFP, AFP-L3, DCP) - HCC Risk', 'TM-ONC', 'SER', 'SST', 168, [
        X('GAAD-AFP', 'AFP'), X('GAAD-L3', 'AFP-L3 (%)'), X('GAAD-DCP', 'DCP / PIVKA-II'), X('GAAD-R', 'GAAD Score / Risk Category'),
    ], ['alias' => ['Serum GAAD', 'HCC risk score'], 'out' => true, 'gap' => ['GAAD'], 'prep' => 'Algorithm-based surveillance score for cirrhosis / chronic hepatitis B; inputs and cut-off come from the performing laboratory.']),
];
