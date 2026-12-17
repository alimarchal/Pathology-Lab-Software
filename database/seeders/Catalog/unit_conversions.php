<?php

// Textbook SI <-> conventional conversion factors (pure arithmetic, no citation needed):
//   si_value = conventional_value * factor + offset
// [analyte parameter code, conventional unit, SI unit, factor, offset, SI decimals]
// A row is seeded for a company only where a live parameter with that code uses the conventional unit.
$glu = [0.0555, 0, 1];
$chol = [0.02586, 0, 2];
$cr = [88.4, 0, 0];

return [
    ['FBS', 'mg/dL', 'mmol/L', ...$glu], ['RBS', 'mg/dL', 'mmol/L', ...$glu], ['PPBS', 'mg/dL', 'mmol/L', ...$glu],
    ['TC', 'mg/dL', 'mmol/L', ...$chol], ['CHOL', 'mg/dL', 'mmol/L', ...$chol], ['HDL', 'mg/dL', 'mmol/L', ...$chol], ['LDL', 'mg/dL', 'mmol/L', ...$chol],
    ['TG', 'mg/dL', 'mmol/L', 0.01129, 0, 2],
    ['CREAT', 'mg/dL', 'umol/L', ...$cr],
    ['UREA', 'mg/dL', 'mmol/L', 0.1665, 0, 1],
    ['BUN', 'mg/dL', 'mmol/L', 0.357, 0, 1],
    ['URIC', 'mg/dL', 'umol/L', 59.48, 0, 0],
    ['TBIL', 'mg/dL', 'umol/L', 17.104, 0, 0], ['DBIL', 'mg/dL', 'umol/L', 17.104, 0, 0], ['IBIL', 'mg/dL', 'umol/L', 17.104, 0, 0],
    ['CA', 'mg/dL', 'mmol/L', 0.2495, 0, 2],
    ['PHOS', 'mg/dL', 'mmol/L', 0.3229, 0, 2],
    ['MG', 'mg/dL', 'mmol/L', 0.4114, 0, 2],
    ['HB', 'g/dL', 'g/L', 10, 0, 0], ['ALB', 'g/dL', 'g/L', 10, 0, 0], ['TP', 'g/dL', 'g/L', 10, 0, 0],
    ['FE', 'ug/dL', 'umol/L', 0.1791, 0, 1], ['TIBC', 'ug/dL', 'umol/L', 0.1791, 0, 1], ['UIBC', 'ug/dL', 'umol/L', 0.1791, 0, 1],
    ['B12', 'pg/mL', 'pmol/L', 0.7378, 0, 0],
    ['VITD', 'ng/mL', 'nmol/L', 2.496, 0, 0],
    ['FOLATE', 'ng/mL', 'nmol/L', 2.266, 0, 1],
    ['CORTAM', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['CORTPM', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['CORT-AM', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['DSTC', 'ug/dL', 'nmol/L', 27.59, 0, 0],
    ['TESTO', 'ng/dL', 'nmol/L', 0.03467, 0, 2],
    ['T4', 'ug/dL', 'nmol/L', 12.87, 0, 0],
    ['T3', 'ng/dL', 'nmol/L', 0.01536, 0, 2],
    ['INS', 'uIU/mL', 'pmol/L', 6.945, 0, 0],
    ['CPEP', 'ng/mL', 'nmol/L', 0.331, 0, 2],
    // IFCC HbA1c (mmol/mol) = (NGSP % - 2.15) * 10.929 = 10.929 * % - 23.4974
    ['HBA1C', '%', 'mmol/mol', 10.929, -23.4974, 0],
];
