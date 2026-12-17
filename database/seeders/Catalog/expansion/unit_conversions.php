<?php

// SI <-> conventional conversion factors for the expansion (pure arithmetic): si = conventional * factor + offset.
// [analyte parameter code, conventional unit, SI unit, factor, offset, SI decimals]; seeded only where a live parameter with that code uses the conventional unit.
$glu = [0.0555, 0, 1];
$cr = [88.4, 0, 0];

return [
    ['GS', 'mg/dL', 'mmol/L', ...$glu], ['GLUT', 'mg/dL', 'mmol/L', ...$glu],
    ['GTT100-0', 'mg/dL', 'mmol/L', ...$glu], ['GTT100-1', 'mg/dL', 'mmol/L', ...$glu], ['GTT100-2', 'mg/dL', 'mmol/L', ...$glu], ['GTT100-3', 'mg/dL', 'mmol/L', ...$glu],
    ['OGI-G0', 'mg/dL', 'mmol/L', ...$glu], ['OGI-G60', 'mg/dL', 'mmol/L', ...$glu], ['OGI-G120', 'mg/dL', 'mmol/L', ...$glu],
    ['FL-GLU', 'mg/dL', 'mmol/L', ...$glu], ['CSF-GLU', 'mg/dL', 'mmol/L', ...$glu], ['NSG-V', 'mg/dL', 'mmol/L', ...$glu], ['GLR-C', 'mg/dL', 'mmol/L', ...$glu], ['GLR-P', 'mg/dL', 'mmol/L', ...$glu],
    ['CCA-CA', 'mg/dL', 'mmol/L', 0.2495, 0, 2], ['CCA-R', 'mg/dL', 'mmol/L', 0.2495, 0, 2],
    ['CCA-ALB', 'g/dL', 'g/L', 10, 0, 0], ['FL-ALB', 'g/dL', 'g/L', 10, 0, 0], ['FL-PRO', 'g/dL', 'g/L', 10, 0, 0], ['CSF-PRO', 'mg/dL', 'g/L', 0.01, 0, 2],
    ['FL-CHOL', 'mg/dL', 'mmol/L', 0.02586, 0, 2], ['FL-TG', 'mg/dL', 'mmol/L', 0.01129, 0, 2],
    ['FL-CRE', 'mg/dL', 'umol/L', ...$cr], ['FSE-SCR', 'mg/dL', 'umol/L', ...$cr], ['FSE-UCR', 'mg/dL', 'umol/L', ...$cr], ['BCR-CRE', 'mg/dL', 'umol/L', ...$cr],
    ['FL-URE', 'mg/dL', 'mmol/L', 0.1665, 0, 1], ['BCR-UREA', 'mg/dL', 'mmol/L', 0.1665, 0, 1],
    ['FL-UA', 'mg/dL', 'umol/L', 59.48, 0, 0], ['FL-BILI', 'mg/dL', 'umol/L', 17.104, 0, 0],
    ['CORTMN', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['ACTHST-0', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['ACTHST-30', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['ACTHST-60', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['ACTHST-PK', 'ug/dL', 'nmol/L', 27.59, 0, 0],
    ['CAHST-C0', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['CAHST-C60', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['DSTL-0', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['DSTL-48', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['DSTH-0', 'ug/dL', 'nmol/L', 27.59, 0, 0], ['DSTH-1', 'ug/dL', 'nmol/L', 27.59, 0, 0],
    ['INSTM-0', 'uIU/mL', 'pmol/L', 6.945, 0, 0], ['INSTM-60', 'uIU/mL', 'pmol/L', 6.945, 0, 0], ['INSTM-120', 'uIU/mL', 'pmol/L', 6.945, 0, 0], ['INSTM-180', 'uIU/mL', 'pmol/L', 6.945, 0, 0],
    ['INSRAND-V', 'uIU/mL', 'pmol/L', 6.945, 0, 0], ['OGI-I0', 'uIU/mL', 'pmol/L', 6.945, 0, 0], ['OGI-I60', 'uIU/mL', 'pmol/L', 6.945, 0, 0], ['OGI-I120', 'uIU/mL', 'pmol/L', 6.945, 0, 0],
    ['RCF', 'ng/mL', 'nmol/L', 2.266, 0, 1],
    ['BIOTIN', 'ng/L', 'pmol/L', 4.094, 0, 0],
    ['GAL3', 'ng/mL', 'nmol/L', 0.0345, 0, 2],
];
