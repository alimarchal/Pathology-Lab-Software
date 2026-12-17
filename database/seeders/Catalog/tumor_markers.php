<?php

require_once __DIR__.'/helpers.php';

$M = 'CLIA / ECLIA';

return [
    S('PSA', 'PSA Total (Prostate Specific Antigen)', 'TM-ONC', 'SER', 'SST', 8, 'ng/mL', 2, ['M 18y-50y 0 2.5', 'M 50y-60y 0 3.5', 'M 60y-70y 0 4.5', 'M 70y- 0 6.5'], ['sex' => 'male', 'alias' => ['PSA', 'Prostate marker', 'Prostate specific antigen'], 'method' => $M, 'prep' => 'Avoid ejaculation, cycling, catheterisation or DRE 48 hours before sampling.']),
    S('FPSA', 'PSA Free & Free/Total Ratio', 'TM-ONC', 'SER', 'SST', 24, 'ng/mL', 2, ['M 18y- 0 0.9'], ['sex' => 'male', 'alias' => ['Free PSA', 'fPSA']]),
    T('PSAPROF', 'PSA Total / Free Profile', 'TM-ONC', 'SER', 'SST', 24, [
        N('TPSA', 'PSA Total', 'ng/mL', 2, ['M 18y-50y 0 2.5', 'M 50y-60y 0 3.5', 'M 60y-70y 0 4.5', 'M 70y- 0 6.5']), N('FPSAX', 'PSA Free', 'ng/mL', 2, ['M 18y- 0 0.9']),
        F('PSAR', 'Free / Total PSA Ratio', '%', 1, '[FPSAX]/[TPSA]*100', ['M 18y- 25 100']),
    ], ['sex' => 'male', 'alias' => ['Free total PSA']]),
    S('CEA', 'CEA (Carcinoembryonic Antigen)', 'TM-ONC', 'SER', 'SST', 8, 'ng/mL', 2, ['A 18y- 0 3.8'], ['alias' => ['CEA', 'Carcinoembryonic antigen', 'Colon cancer marker'], 'method' => $M, 'prep' => 'Smokers up to 5.5 ng/mL.']),
    S('CA125', 'CA-125 (Ovarian Cancer Marker)', 'TM-ONC', 'SER', 'SST', 8, 'U/mL', 1, ['F 12y- 0 35'], ['alias' => ['CA 125', 'CA125', 'Ovarian cancer marker'], 'method' => $M]),
    S('CA199', 'CA 19-9 (Pancreatic / GI Marker)', 'TM-ONC', 'SER', 'SST', 8, 'U/mL', 1, ['A 18y- 0 37'], ['alias' => ['CA 19-9', 'CA19.9', 'Pancreatic cancer marker'], 'method' => $M]),
    S('CA153', 'CA 15-3 (Breast Cancer Marker)', 'TM-ONC', 'SER', 'SST', 8, 'U/mL', 1, ['A 18y- 0 30'], ['alias' => ['CA 15-3', 'CA15.3', 'Breast cancer marker'], 'method' => $M]),
    S('CA724', 'CA 72-4', 'TM-ONC', 'SER', 'SST', 72, 'U/mL', 1, ['A 18y- 0 6.9'], ['out' => true]),
    S('AFP', 'AFP (Alpha Feto-Protein)', 'TM-ONC', 'SER', 'SST', 8, 'ng/mL', 2, ['A 0d-28d 0 120000', 'A 28d-1y 0 400', 'A 1y- 0 8.1'], ['alias' => ['AFP', 'Alpha fetoprotein', 'Liver cancer marker', 'Hepatoma marker'], 'method' => $M]),
    S('BHCGTM', 'Beta-hCG (Tumor Marker)', 'TM-ONC', 'SER', 'SST', 8, 'mIU/mL', 1, ['A 18y- 0 5.0'], ['alias' => ['hCG tumor marker', 'Germ cell tumor marker'], 'method' => $M]),
    S('NSE', 'Neuron Specific Enolase (NSE)', 'TM-ONC', 'SER', 'SST', 96, 'ng/mL', 1, ['A 18y- 0 16.3'], ['out' => true]),
    S('CYFRA', 'CYFRA 21-1', 'TM-ONC', 'SER', 'SST', 96, 'ng/mL', 1, ['A 18y- 0 3.3'], ['out' => true]),
    S('SCC', 'SCC Antigen', 'TM-ONC', 'SER', 'SST', 96, 'ng/mL', 1, ['A 18y- 0 1.5'], ['out' => true]),
    S('HE4', 'HE4', 'TM-ONC', 'SER', 'SST', 96, 'pmol/L', 1, ['F 12y-50y 0 70', 'F 50y- 0 140'], ['sex' => 'female', 'out' => true]),
    T('ROMA', 'ROMA Index (CA-125 + HE4)', 'TM-ONC', 'SER', 'SST', 96, [N('CA125R', 'CA-125', 'U/mL', 1, ['F 12y- 0 35']), N('HE4R', 'HE4', 'pmol/L', 1, ['F 12y-50y 0 70', 'F 50y- 0 140']), X('ROMAV', 'ROMA Risk Score / Category')], ['sex' => 'female', 'out' => true]),
    S('CHROMA', 'Chromogranin A', 'TM-ONC', 'SER', 'SST', 120, 'ng/mL', 0, ['A 18y- 0 100'], ['out' => true]),
    T('TM-MALE', 'Tumor Markers Panel - Male (PSA, CEA, AFP)', 'TM-ONC', 'SER', 'SST', 24, [N('PSA', 'PSA Total', 'ng/mL', 2, ['M 18y-50y 0 2.5', 'M 50y-60y 0 3.5', 'M 60y-70y 0 4.5', 'M 70y- 0 6.5']), N('CEA', 'CEA', 'ng/mL', 2, ['A 18y- 0 3.8']), N('AFP', 'AFP', 'ng/mL', 2, ['A 18y- 0 8.1'])], ['sex' => 'male', 'alias' => ['Cancer screen male']]),
    T('TM-FEM', 'Tumor Markers Panel - Female (CA-125, CA 15-3, CEA, AFP)', 'TM-ONC', 'SER', 'SST', 24, [N('CA125', 'CA-125', 'U/mL', 1, ['F 12y- 0 35']), N('CA153', 'CA 15-3', 'U/mL', 1, ['A 18y- 0 30']), N('CEA', 'CEA', 'ng/mL', 2, ['A 18y- 0 3.8']), N('AFP', 'AFP', 'ng/mL', 2, ['A 18y- 0 8.1'])], ['sex' => 'female', 'alias' => ['Cancer screen female']]),

    // ---- Added after domain review (section E) ----
    S('PROGRP', 'Pro-GRP (Pro-Gastrin-Releasing Peptide)', 'TM-ONC', 'SER', 'SST', 120, 'pg/mL', 0, ['A 18y- 0 69'], ['out' => true, 'alias' => ['ProGRP', 'Small cell lung cancer marker']]),
    S('S100B', 'S-100B Protein', 'TM-ONC', 'SER', 'SST', 96, 'ug/L', 3, ['A 18y- 0 0.105'], ['out' => true, 'alias' => ['S100', 'S-100', 'Melanoma marker']]),
    S('PIVKA2', 'PIVKA-II (DCP, Des-gamma-carboxy Prothrombin)', 'TM-ONC', 'SER', 'SST', 120, 'mAU/mL', 0, ['A 18y- 0 40'], ['out' => true, 'alias' => ['PIVKA', 'DCP', 'Liver cancer marker PIVKA']]),
];
