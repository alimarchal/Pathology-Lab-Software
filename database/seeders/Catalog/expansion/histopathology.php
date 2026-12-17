<?php

require_once __DIR__.'/_dsl.php';

$bx = fn (string $p) => [X("$p-GROSS", 'Gross Description'), X("$p-MICRO", 'Microscopic Description'), X("$p-DX", 'Diagnosis'), X("$p-C", 'Comment')];
$ihc = fn (string $p, array $markers) => array_merge(array_map(fn ($m) => X("$p-".strtoupper(preg_replace('/\W/', '', $m)), $m), $markers), [X("$p-C", 'Interpretation / Comment')]);

return [
    // B8: one test per container (formalin LM / Michel-saline IF / glutaraldehyde EM). The combined packages PKG-RENALBX and PKG-SKINBX order all
    // of them at once so the collector gets one labelled container per core; a single FOR container for LM + IF + EM would lose the only specimen.
    T('BX-RENAL', 'Renal Biopsy - Light Microscopy (Formalin Core)', 'HISTO-BX', 'TIS', 'FOR', 120, $bx('RBX'),
        ['alias' => ['Kidney biopsy', 'Native kidney biopsy'], 'out' => true, 'prep' => 'LIGHT MICROSCOPY core in formalin ONLY. A renal biopsy also needs a separate core in Michel medium / saline for immunofluorescence (BX-RENIF) and a glutaraldehyde core for electron microscopy (BX-REM): order the package PKG-RENALBX so that three labelled containers are issued. The biopsy cannot be repeated without risk to the patient.']),
    T('BX-RENIF', 'Renal Biopsy - Immunofluorescence (Michel / Saline Core)', 'HISTO-BX', 'TIS', 'MIC', 120, [X('RIF-R', 'Immunofluorescence Findings (IgG / IgA / IgM / C3 / C1q / kappa / lambda: intensity and pattern)'), X('RIF-DX', 'Interpretation / Comment')],
        ['alias' => ['Renal Biopsy for H/P & (Immunofluorescence and Light Microscopy)', 'Renal biopsy immunofluorescence'], 'out' => true, 'prep' => 'Separate fresh core in Michel transport medium or normal saline (NEVER formalin); send promptly. Light microscopy core in formalin is BX-RENAL; electron microscopy core in glutaraldehyde is BX-REM; order PKG-RENALBX for all three.']),
    T('BX-SKINIF', 'Skin Biopsy - Immunofluorescence (Michel / Saline Punch)', 'HISTO-BX', 'TIS', 'MIC', 120, [X('SBX-IF', 'Immunofluorescence Findings'), X('SBX-DX', 'Interpretation / Comment')],
        ['alias' => ['Skin Biopsy for H/P & (Immunofluorescence and Light Microscopy)', 'Skin biopsy with DIF'], 'out' => true, 'prep' => 'Punch biopsy for immunofluorescence in Michel medium or saline (NEVER formalin), peri-lesional skin for bullous disease. The light-microscopy punch goes in formalin (BX-SMALL): order PKG-SKINBX for both containers.']),
    T('BX-REM', 'Electron Microscopy - Renal Biopsy', 'HISTO-BX', 'TIS', 'GLU', 336, [X('REM-R', 'Ultrastructural Findings'), X('REM-DX', 'Diagnosis / Comment')],
        ['alias' => ['Renal Electron Microscopy', 'Kidney electron microscopy'], 'out' => true, 'gap' => ['REME'], 'prep' => 'Tissue fixed in glutaraldehyde (never formalin); 1 mm cubes of cortex in the glutaraldehyde vial.']),
    T('BX-EXTREV', 'Slide / Block Review - Referral to an External Reference Centre', 'HISTO-BX', 'TIS', 'SLD', 336, [X('XR-R', 'External Review Report'), X('XR-C', 'Comment')],
        ['alias' => ['PTHC review', 'International pathology review', 'External second opinion'], 'out' => true, 'gap' => ['PTHREV'], 'prep' => 'Original blocks and H&E slides with the clinical summary; the lab keeps a copy of the referral and a tracking record. Local second opinion is REVIEW.']),
    T('IHC-ERPR', 'ER / PR Receptors (Immunohistochemistry)', 'HISTO-IHC', 'TIS', 'FOR', 72, [X('ERPR-ER', 'Estrogen Receptor (percent positive, intensity)'), X('ERPR-PR', 'Progesterone Receptor (percent positive, intensity)'), X('ERPR-C', 'Interpretation')],
        ['alias' => ['ER/PR Receptors (Estrogen,Progesterone Receptors)', 'ER PR status', 'Hormone receptors'], 'out' => true, 'method' => 'Immunohistochemistry', 'prep' => 'Formalin-fixed 6-72 hours; cold ischaemia time under 1 hour. Full panel with HER2 and Ki-67 is IHC-BREAST.']),
    T('IHC-HK', 'HER2/neu and Ki-67 (Immunohistochemistry)', 'HISTO-IHC', 'TIS', 'FOR', 72, [X('HK-HER2', 'HER2 Score'), X('HK-KI67', 'Ki-67 Proliferation Index (%)'), X('HK-C', 'Interpretation (reflex ISH for equivocal 2+)')],
        ['alias' => ['Her 2-Neu / Ki67 (Staining)', 'HER2 Ki67'], 'out' => true, 'method' => 'Immunohistochemistry', 'prep' => 'Formalin-fixed 6-72 hours.']),
    T('IHC-MMR', 'Mismatch Repair Proteins by IHC (MLH1 / PMS2 / MSH2 / MSH6)', 'HISTO-IHC', 'TIS', 'FOR', 96, $ihc('MMR', ['MLH1', 'PMS2', 'MSH2', 'MSH6']),
        ['alias' => ['MSI/Mismatch Repair Protein(MMR) by Immunohistochemistry', 'MMR IHC', 'Lynch syndrome IHC', 'dMMR'], 'out' => true, 'method' => 'Immunohistochemistry', 'prep' => 'Four-marker panel; BRAF V600E / MLH1 promoter methylation are separate molecular tests.']),
    T('IHC-STAIN', 'IHC Staining Only (No Report, per Slide)', 'HISTO-IHC', 'TIS', 'FOR', 48, [X('IHS-R', 'Marker(s) Stained / Slide Reference')],
        ['alias' => ['IHC single slide staining without reporting', 'IHC stain only'], 'out' => true, 'prep' => 'Technical service for an external pathologist; the lab issues no interpretation.']),
    T('IHC-PDL1', 'PD-L1 Immunohistochemistry (TPS / CPS)', 'HISTO-IHC', 'TIS', 'FOR', 120, [O('PDL1-CL', 'Antibody Clone / Platform (required)', ['22C3 (Agilent / Dako)', 'SP263 (Ventana)', 'SP142 (Ventana)', '28-8 (Agilent / Dako)', 'Other (state in the comment)']), O('PDL1-SY', 'Scoring System (required)', ['TPS (tumour proportion score)', 'CPS (combined positive score)', 'IC (immune cell score)']), X('PDL1-SC', 'Score'), X('PDL1-C', 'Interpretation')],
        ['alias' => ['PDL-1 CPS', 'PD-L1 22C3', 'PD-L1 SP142', 'PD-L1 SP263'], 'out' => true, 'gap' => ['P1CS12'], 'method' => 'Immunohistochemistry (companion diagnostic)', 'prep' => 'Clone, platform and scoring system (TPS / CPS / IC) differ by clone and by the intended therapy: BOTH must be chosen before the report is issued; at least 100 viable tumour cells.']),
];
