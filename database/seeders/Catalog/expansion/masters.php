<?php

// Additional categories / sample types / containers for the catalog expansion (merged into Catalog/masters.php by TestCatalogSeeder).
// Radiology categories (RAD-MRI, RAD-CT, RAD-FLU, RAD-FUNC, RAD-MAM, RAD-DXA, RAD-NUC) are intentionally NOT added here: radiology is a separate step.
return [
    'departments' => [],
    'categories' => [
        'IMM-NEURO' => ['IMM', 'Neuro-immunology'],
        'IMM-FUN' => ['IMM', 'Fungal Serology & Antigen'],
        'ENDO-DYN' => ['ENDO', 'Dynamic & Stimulation Tests'],
        'CHEM-TDM' => ['CHEM', 'Therapeutic Drug Monitoring'],
        'TOX-CONF' => ['TOX', 'Toxicology Confirmation (GC-MS / LC-MS) & Poison Screens'],
        'TOX-HM' => ['TOX', 'Heavy Metals & Trace Elements'],
        'MOL-GEN' => ['MOL', 'Genetic Testing'],
        'MOL-NIPT' => ['MOL', 'Prenatal, Carrier & Cell-free DNA Testing'],
        'MICRO-ENV' => ['MICRO', 'Environmental & Water Testing'],
    ],
    'sample_types' => [
        'HAIR' => 'Hair', 'GLV' => 'Gastric Lavage', 'STONE' => 'Calculus / Stone', 'WATER' => 'Water', 'BAL' => 'Bronchoalveolar Lavage (BAL) Fluid',
        'ISO' => 'Bacterial / Fungal Isolate (culture plate or slant)', 'NBM' => 'Non-biological Material (food, drink, tablet, residue)', 'AMN' => 'Amniotic Fluid / Chorionic Villi', 'INV' => 'Not applicable (in-vivo test, no specimen)',
    ],
    // code => [name, cap colour, additive, volume ml]
    'containers' => [
        'TRE' => ['Trace-element Tube', 'Royal blue', 'Trace-metal-free (K2 EDTA or none)', 6],
        'CFD' => ['Cell-free DNA Stabiliser Tube', 'Tan / Streck', 'Cell stabiliser', 10],
        'HRP' => ['Hair Collection Pouch / Foil', null, null, null],
        'DRY' => ['Dry Clean Container (no fixative)', null, null, null],
        'WTB' => ['Sterile Water Bottle (500 mL)', null, 'Sodium thiosulphate for chlorinated water', 500],
        'CAP' => ['Finger-prick / Capillary Sample (point-of-care strip)', null, null, null],
        // B8: tissue that cannot be re-collected needs the right fixative / transport medium (docs/catalog-domain-review-2.md)
        'WTC' => ['Clean Plastic Water Bottle (1-2 L, acid-washed, no preservative)', null, 'None (no thiosulphate)', 2000],
        'GLU' => ['Glutaraldehyde Fixative Vial (Electron Microscopy)', null, '2.5-3% glutaraldehyde in buffer (no formalin)', null],
        'MIC' => ['Michel / Saline Vial (Immunofluorescence)', null, 'Michel transport medium or normal saline (no formalin)', null],
        'ISP' => ['Culture Plate / Slant (referred isolate)', null, 'Agar', null],
    ],
];
