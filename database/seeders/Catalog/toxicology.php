<?php

require_once __DIR__.'/helpers.php';

$pn = ['Negative', '!Positive'];
$M = 'Immunochromatography (cut-off based) - screening only';
$dr = fn (string $c, string $n) => O($c, $n, $pn, 'Negative');

return [
    T('UDS5', 'Urine Drug Screen - 5 Panel (Opiates, Cannabis, Cocaine, Amphetamine, Benzodiazepines)', 'TOX-DRG', 'URN', 'URC', 4, [
        $dr('UD-OPI', 'Opiates (Morphine)'), $dr('UD-THC', 'Cannabinoids (THC)'), $dr('UD-COC', 'Cocaine'), $dr('UD-AMP', 'Amphetamine'), $dr('UD-BZO', 'Benzodiazepines'),
    ], ['alias' => ['Drug screen', 'UDS', 'Urine drug test', 'Drug test urine', 'Addiction test', 'Nasha test'], 'method' => $M, 'prep' => 'Fresh urine under observation; presumptive positives require GC-MS / LC-MS confirmation.']),
    T('UDS10', 'Urine Drug Screen - 10 Panel (adds Methamphetamine, Barbiturates, Methadone, TCA, PCP)', 'TOX-DRG', 'URN', 'URC', 4, [
        $dr('UD-OPI', 'Opiates (Morphine)'), $dr('UD-THC', 'Cannabinoids (THC)'), $dr('UD-COC', 'Cocaine'), $dr('UD-AMP', 'Amphetamine'), $dr('UD-BZO', 'Benzodiazepines'),
        $dr('UD-MET', 'Methamphetamine'), $dr('UD-BAR', 'Barbiturates'), $dr('UD-MTD', 'Methadone'), $dr('UD-TCA', 'Tricyclic Antidepressants'), $dr('UD-PCP', 'Phencyclidine'),
    ], ['alias' => ['10 panel drug test', 'Urine drug 10', 'Extended drug screen'], 'method' => $M]),
    Q('UD-CAN', 'Cannabis (THC) - Urine', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Marijuana', 'Charas', 'Bhang']]),
    Q('UD-OPIATE', 'Opiates (Heroin / Morphine) - Urine', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Heroin', 'Afeem', 'Opium']]),
    Q('UD-BENZO', 'Benzodiazepines - Urine', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative'),
    Q('UD-METH', 'Methamphetamine - Urine Screen', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Ice', 'Crystal meth']]),
    Q('COTININ', 'Cotinine (Nicotine / Smoking) - Urine', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Nicotine test', 'Smoking test']]),
    S('ETOH', 'Blood Alcohol (Ethanol) - Quantitative', 'TOX-DRG', 'PLS', 'FLU', 6, 'mg/dL', 0, ['A 18y- 0 10 - 400'], ['alias' => ['Alcohol level', 'Ethanol', 'BAC'], 'prep' => 'Non-alcoholic skin disinfectant; fluoride tube; medico-legal chain-of-custody if required.']),
    S('PARACET', 'Paracetamol (Acetaminophen) Level', 'TOX-DRG', 'SER', 'SST', 6, 'ug/mL', 1, ['A 0d- 0 20 - 150'], ['alias' => ['Paracetamol level', 'Panadol overdose'], 'prep' => 'Sample at least 4 hours post-ingestion; plot on Rumack-Matthew nomogram.']),
    S('SALIC', 'Salicylate Level', 'TOX-DRG', 'SER', 'SST', 6, 'mg/dL', 1, ['A 0d- 0 30 - 50'], ['alias' => ['Aspirin level']]),
    S('COHB', 'Carbon Monoxide (Carboxyhaemoglobin, COHb)', 'TOX-DRG', 'WB', 'HEP', 2, '%', 1, ['A 0d- 0 3 - 20'], ['alias' => ['COHb', 'CO poisoning', 'Carbon monoxide level'], 'prep' => 'Co-oximetry; smokers up to 10%.']),
    S('CHE', 'Serum Cholinesterase (Organophosphate Poisoning)', 'TOX-DRG', 'SER', 'SST', 6, 'U/L', 0, ['M 18y- 4620 11500 3000 -', 'F 18y- 3930 10800 3000 -'], ['alias' => ['Cholinesterase', 'Pseudocholinesterase', 'OP poisoning', 'Organophosphate test']]),
    S('LEAD', 'Lead (Blood)', 'TOX-DRG', 'WB', 'EDTA', 120, 'ug/dL', 1, ['A 0d-18y 0 3.5 - 45', 'A 18y- 0 5.0 - 80'], ['out' => true, 'alias' => ['Blood lead level', 'BLL'], 'prep' => 'Trace-element free EDTA (royal blue) tube preferred. Call limits: children 45 ug/dL, adults 80 ug/dL (chelation thresholds are clinical).']),
    S('ARSENIC', 'Arsenic (Urine)', 'TOX-DRG', 'URN', 'URC', 120, 'ug/L', 1, ['A 0d- 0 50'], ['out' => true, 'prep' => 'Spot or 24-hour urine; avoid seafood for 48 hours before collection (organic arsenic).']),
    S('MERCURY', 'Mercury (Whole Blood)', 'TOX-DRG', 'WB', 'EDTA', 120, 'ug/L', 1, ['A 0d- 0 10'], ['out' => true, 'alias' => ['Blood mercury']]),
    S('MERCURYU', 'Mercury (Urine)', 'TOX-DRG', 'URN', 'URC', 120, 'ug/L', 1, ['A 0d- 0 10'], ['out' => true, 'alias' => ['Urine mercury']]),
    S('THEO', 'Theophylline Level', 'TOX-DRG', 'SER', 'SST', 8, 'ug/mL', 1, ['A 18y- 10 20 - 25']),
];
