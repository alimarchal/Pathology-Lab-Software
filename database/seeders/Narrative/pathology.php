<?php

require_once __DIR__.'/helpers.php';

// Histopathology and cytology templates. Diagnoses are NEVER pre-filled (they must be written by the pathologist); only neutral process wording is.
$clin = tsec('clinical', 'Clinical History / Indication');
$site = tsec('specimen', 'Specimen / Site / Laterality', null, true);
$proc = 'Representative sections were processed, embedded in paraffin and stained with haematoxylin and eosin.';
$caveat = 'Final diagnosis should be correlated with clinical, radiological and laboratory findings.';

return [
    ttpl('HP-BIOPSY', 'Histopathology - Biopsy / Excision Report', 'histopathology', [
        $clin, $site,
        tsec('gross', 'Gross Description'),
        tsec('processing', 'Processing / Sections', $proc),
        tsec('micro', 'Microscopic Description'),
        tsec('diagnosis', 'Diagnosis', null, true),
        tsec('comment', 'Comment / Ancillary Studies Advised'),
    ], ['dept' => 'HISTO', 'tests' => ['BX-SMALL', 'BX-MED', 'BX-PRODUCT', 'BX-BONE'], 'recommendation' => $caveat,
        'desc' => 'Small and medium biopsies, excisions, products of conception / curettage, decalcified bone. Fill gross and microscopic findings; the diagnosis is not pre-filled.']),

    ttpl('HP-RESECTION', 'Histopathology - Resection Specimen (with Margins & Nodes)', 'histopathology', [
        $clin, $site,
        tsec('gross', 'Gross Description (Dimensions, Weight, Lesion)'),
        tsec('processing', 'Processing / Sections', $proc),
        tsec('micro', 'Microscopic Description'),
        tsec('diagnosis', 'Diagnosis', null, true),
        tsec('tumour', 'Tumour Type / Grade / Extent (if tumour present)'),
        tsec('margins', 'Margins'),
        tsec('nodes', 'Lymph Nodes (Number Examined / Involved)'),
        tsec('stage', 'Pathological Stage (pTNM, if applicable)'),
        tsec('comment', 'Comment / Ancillary Studies Advised'),
    ], ['dept' => 'HISTO', 'tests' => ['BX-LARGE', 'BX-XL'], 'recommendation' => $caveat,
        'desc' => 'Large and oncologic resections. Use a recognised synoptic protocol (for example CAP or ICCR) for the organ where required; the staging edition is not seeded.']),

    ttpl('HP-FROZEN', 'Histopathology - Frozen Section Report', 'histopathology', [
        tsec('clinical', 'Clinical History / Question Asked'),
        $site,
        tsec('gross', 'Gross Description'),
        tsec('diagnosis', 'Frozen Section Diagnosis', null, true),
        tsec('comment', 'Comment', 'Frozen section diagnosis is provisional and is subject to confirmation on permanent sections.'),
    ], ['dept' => 'HISTO', 'tests' => ['FROZEN'], 'desc' => 'Intra-operative consultation.']),

    ttpl('HP-SPSTAIN', 'Histopathology - Special Stains', 'histopathology', [
        tsec('specimen', 'Specimen / Block Reference', null, true),
        tsec('stains', 'Stain(s) Performed', null, true),
        tsec('result', 'Result / Interpretation', null, true),
        tsel('controls', 'Controls', ['Positive and negative controls were run and gave the expected results', 'Controls failed or were not run (describe in the comment)'], null, true),
    ], ['dept' => 'HISTO', 'tests' => ['SPSTAIN']]),

    ttpl('HP-DIF', 'Histopathology - Direct Immunofluorescence', 'histopathology', [
        tsec('clinical', 'Clinical History / Suspected Diagnosis'),
        tsec('specimen', 'Specimen / Site', null, true),
        tsec('igg', 'IgG'),
        tsec('iga', 'IgA'),
        tsec('igm', 'IgM'),
        tsec('c3', 'C3'),
        tsec('other', 'Other Markers (Fibrinogen / C1q / Kappa / Lambda)'),
        tsec('interpretation', 'Interpretation', null, true),
    ], ['dept' => 'HISTO', 'tests' => ['DIF'], 'desc' => 'Record pattern, location and intensity for each marker.']),

    ttpl('HP-REVIEW', 'Histopathology - Second Opinion / Slide & Block Review', 'histopathology', [
        tsec('source', 'Original Laboratory / Accession Number', null, true),
        tsec('material', 'Material Received (Slides / Blocks)'),
        tsec('original_dx', 'Original Diagnosis'),
        tsec('review', 'Review Findings'),
        tsec('diagnosis', 'Review Diagnosis', null, true),
        tsec('comment', 'Comment', 'Review is based on the material submitted and the clinical information supplied.'),
    ], ['dept' => 'HISTO', 'tests' => ['REVIEW']]),

    ttpl('HP-IHC', 'Immunohistochemistry / FISH Report', 'histopathology', [
        tsec('specimen', 'Specimen / Block Reference', null, true),
        tsec('clinical', 'Clinical Question / Provisional Diagnosis'),
        tsec('markers', 'Marker(s) Performed', null, true),
        tsec('results', 'Result (Pattern / Intensity / Percentage / Score)', null, true),
        tsel('controls', 'Controls', ['Positive and negative controls were run and gave the expected results', 'Controls failed or were not run (describe in the comment)'], null, true),
        tsec('interpretation', 'Interpretation / Final Diagnosis', null, true),
        tsec('comment', 'Comment'),
    ], ['dept' => 'HISTO', 'tests' => ['IHC-LYMPH', 'IHC-PROSTATE', 'IHC-SINGLE', 'FISH-HER2'], 'recommendation' => $caveat,
        'desc' => 'Generic IHC / FISH report. Scoring systems and cut-offs (for example ASCO/CAP for HER2) are not seeded.']),

    ttpl('CY-FNAC', 'Cytology - FNAC Report', 'cytology', [
        tsec('clinical', 'Clinical History'),
        tsec('site', 'Site / Aspirate Description', null, true),
        tsel('adequacy', 'Adequacy', ['Adequate for evaluation', 'Limited by scant cellularity / blood', 'Inadequate for evaluation'], null, true),
        tsec('micro', 'Microscopic Description'),
        tsec('diagnosis', 'Cytological Diagnosis', null, true),
        tsec('comment', 'Comment', 'FNAC is a screening and diagnostic aid; histopathological confirmation may be required.'),
    ], ['dept' => 'HISTO', 'tests' => ['FNAC', 'FNAC-US'], 'recommendation' => $caveat]),

    ttpl('CY-PAP', 'Cytology - Cervical Smear (Pap / LBC, Bethesda)', 'cytology', [
        tsec('clinical', 'Clinical History / LMP'),
        tsel('adequacy', 'Specimen Adequacy', ['Satisfactory for evaluation', 'Satisfactory, limited by obscuring blood / inflammation / scant cellularity (describe)', 'Unsatisfactory for evaluation (specify reason)'], null, true),
        tsel('category', 'General Categorisation', ['Negative for intraepithelial lesion or malignancy (NILM)', 'Epithelial cell abnormality (specify below)', 'Other (e.g. endometrial cells in a woman 45 years or older)'], null, true),
        tsel('organisms', 'Organisms / Non-Neoplastic Findings', ['No specific organism identified', 'Trichomonas vaginalis', 'Candida species', 'Shift in flora suggestive of bacterial vaginosis', 'Actinomyces-like organisms', 'Herpes simplex virus cytopathic effect', 'Reactive cellular changes (inflammation / repair / radiation / IUD)', 'Atrophy', 'Other (describe)'], null, true),
        tsec('epithelial', 'Epithelial Cell Abnormality (ASC-US / ASC-H / LSIL / HSIL / SCC / AGC / AIS / adenocarcinoma)'),
        tsec('interpretation', 'Interpretation / Result', null, true),
    ], ['dept' => 'HISTO', 'tests' => ['PAP', 'LBC'],
        'recommendation' => 'Routine screening at the interval advised by the clinician or local guideline. A negative smear does not exclude all cervical pathology.',
        'desc' => 'No result is pre-filled: adequacy, categorisation, organisms and the interpretation must be chosen / written by the cytologist after screening the slide (Bethesda pick-lists, nothing selected).']),

    ttpl('CY-GEN', 'Cytology - Fluid / Urine / Sputum / Smears & Brushings', 'cytology', [
        tsec('clinical', 'Clinical History'),
        tsec('specimen', 'Specimen / Volume / Preparation', null, true),
        tsel('adequacy', 'Adequacy', ['Adequate for evaluation', 'Limited by scant cellularity / degeneration', 'Inadequate for evaluation'], null, true),
        tsec('micro', 'Microscopic Description'),
        tsec('diagnosis', 'Cytological Diagnosis', null, true),
        tsec('comment', 'Comment'),
    ], ['dept' => 'HISTO', 'tests' => ['FLUID-CYT', 'URINE-CYT', 'SPUTUM-CYT', 'CYT-GEN', 'CELLBLOCK'], 'recommendation' => $caveat]),

    // ---------------------------------------------------------------- haematology
    ttpl('HM-PBF', 'Peripheral Blood Film (PBF) Report', 'other', [
        tsec('clinical', 'Clinical History / CBC Summary'),
        tsec('rbc', 'RBC Morphology', null, true),
        tsec('wbc', 'WBC Morphology / Differential Comment (including immature cells / blasts)', null, true),
        tsec('platelets', 'Platelets (Number / Clumping / Morphology)', null, true),
        tsel('parasites', 'Haemoparasites', ['Not seen (after examination of an adequate number of fields; thick and thin film where malaria is suspected)', 'Seen: Plasmodium vivax', 'Seen: Plasmodium falciparum', 'Seen: other Plasmodium species / mixed infection (describe)', 'Seen: other (microfilaria / Babesia / trypanosome - describe)'], null, true),
        tsec('comment', 'Other Findings / Comment'),
    ], ['dept' => 'HEM', 'tests' => ['PBF'], 'impression' => null,
        'recommendation' => 'Correlate with clinical findings and the complete blood count.',
        'desc' => 'No normal film is pre-filled: red cells, white cells, platelets and the haemoparasite statement are required and must be written / chosen after reviewing the slide; the impression is written by the reporter. Blasts, haemoparasites and schistocytes are critical-call findings (tick Critical finding and log the call).']),

    ttpl('HM-BMA', 'Bone Marrow Aspirate Report', 'other', [
        tsec('clinical', 'Clinical History / Indication / CBC Summary'),
        tsec('site', 'Site / Aspirate Quality', null, true),
        tsec('cellularity', 'Cellularity'),
        tsec('erythropoiesis', 'Erythropoiesis'),
        tsec('myelopoiesis', 'Myelopoiesis'),
        tsec('megakaryopoiesis', 'Megakaryopoiesis'),
        tsec('blasts', 'Blasts / Plasma Cells / Lymphocytes (Differential Count)'),
        tsec('iron', 'Iron Stores (Perls Stain, if performed)'),
        tsec('parasites', 'Infiltrate / Parasites / Other'),
    ], ['dept' => 'HEM', 'tests' => ['BMA'], 'recommendation' => $caveat,
        'desc' => 'No normal wording is pre-filled for marrow cellular lines: reporting normal marrow requires the pathologist to review the slides.']),

    ttpl('HM-BMB', 'Bone Marrow Trephine Biopsy Report', 'other', [
        tsec('clinical', 'Clinical History / Indication'),
        tsec('specimen', 'Specimen / Core Length', null, true),
        tsec('processing', 'Processing', 'Decalcified, processed and stained with haematoxylin and eosin; reticulin stain performed where indicated.'),
        tsec('micro', 'Microscopic Description (Cellularity, Lineages, Fibrosis, Infiltrate)'),
        tsec('diagnosis', 'Diagnosis', null, true),
        tsec('comment', 'Comment'),
    ], ['dept' => 'HEM', 'tests' => ['BMB'], 'recommendation' => $caveat]),

    ttpl('HM-FLOW', 'Flow Cytometry Report (Leukaemia / Lymphoma)', 'other', [
        tsec('clinical', 'Clinical History / Suspected Diagnosis'),
        tsec('specimen', 'Specimen / Viability', null, true),
        tsec('panel', 'Antibody Panel Used'),
        tsec('immunophenotype', 'Immunophenotype', null, true),
        tsec('interpretation', 'Interpretation / Impression', null, true),
    ], ['dept' => 'HEM', 'tests' => ['FLOW'], 'recommendation' => 'Correlate with morphology, cytogenetics and clinical findings.']),

    // ---------------------------------------------------------------- microbiology
    ttpl('MB-CS-URINE', 'Urine Culture & Sensitivity Report', 'other', [
        tsel('collection', 'Collection Method', ['Midstream clean catch', 'Catheter specimen (in-out / indwelling)', 'Suprapubic aspirate', 'Cystoscopic / ureteric specimen', 'Bag specimen (child)', 'Not stated'], null, true),
        tsec('direct', 'Direct Microscopy (Pus Cells / RBCs / Bacteria)'),
        tsel('culture', 'Culture Result', ['No growth at 24 hours - incubation continues, final report pending', 'No growth after 48 hours of incubation - FINAL', 'Significant growth (10^5 CFU/mL or more)', 'Growth below the usual significance threshold for a clean-catch specimen (less than 10^5 CFU/mL) - interpret by collection method', 'Mixed growth - likely contaminated, repeat sample advised'], null, true),
        tsec('organism', 'Organism Isolated (required when there is growth)'),
        tsec('count', 'Colony Count (CFU/mL)'),
        tsec('ast', 'Antibiotic Sensitivity (S / I / R, per CLSI; required with an organism)'),
        tsec('comment', 'Comments'),
    ], ['dept' => 'MICRO', 'tests' => ['CS-URINE'],
        'desc' => 'The culture result is not pre-filled: choose it after the plates are read (24 h reading is not a final negative). The significance threshold depends on the collection method (catheter, suprapubic and cystoscopic specimens use lower counts). Enter the organism, count and sensitivities together whenever growth is chosen; the interpretive breakpoints (CLSI edition) are the laboratory\'s own.']),

    ttpl('MB-CS-BLOOD', 'Blood Culture & Sensitivity Report', 'other', [
        tsec('bottles', 'Bottles / Sets Received'),
        tsel('culture', 'Culture Result', ['No growth after 5 days of incubation', 'Preliminary: positive bottle, Gram stain reported', 'Growth of organism'], null, true),
        tsec('gram', 'Gram Stain (of positive bottle)'),
        tsec('organism', 'Organism Isolated'),
        tsec('ast', 'Antibiotic Sensitivity (S / I / R, per CLSI)'),
        tsec('comment', 'Comments'),
    ], ['dept' => 'MICRO', 'tests' => ['CS-BLOOD'], 'recommendation' => 'A positive blood culture is a critical result: telephone the treating physician and record the call.',
        'desc' => 'No negative default is pre-filled because the final negative is issued only after the full incubation period. The result is critical when positive.']),

    ttpl('MB-CS', 'Culture & Sensitivity Report (Sputum / Wound / Stool / Swab / Semen / Fluid / Device)', 'other', [
        tsec('specimen', 'Specimen Type / Site', null, true),
        tsec('direct', 'Direct Microscopy / Gram Stain'),
        tsel('culture', 'Culture Result', ['No growth after 48 hours of incubation', 'Normal flora only', 'Growth of organism', 'Mixed growth - likely contaminated'], null, true),
        tsec('organism', 'Organism(s) Isolated'),
        tsec('ast', 'Antibiotic Sensitivity (S / I / R, per CLSI)'),
        tsec('comment', 'Comments'),
    ], ['dept' => 'MICRO', 'tests' => ['CS-SPUTUM', 'CS-WOUND', 'CS-STOOL', 'CS-SWAB', 'CS-SEMEN', 'CS-FLUID', 'CS-TIP', 'CS-GEN', 'CS-VIBRIO', 'CS-SALM'],
        'desc' => 'Generic culture template for all non-urine, non-blood specimens. The culture result is not pre-filled: the specimen type decides what is normal flora.']),

    ttpl('MB-CS-TB', 'Mycobacterial / Fungal Culture Report', 'other', [
        tsec('specimen', 'Specimen / Site', null, true),
        tsec('smear', 'Smear Result (if performed)'),
        tsec('culture', 'Culture Result', null, true),
        tsec('identification', 'Identification / Susceptibility (if performed)'),
        tsec('comment', 'Comments', 'Mycobacterial and fungal cultures require prolonged incubation; a negative report is final only after the full incubation period.'),
    ], ['dept' => 'MICRO', 'tests' => ['CS-TB', 'FUNGAL-C']]),

    ttpl('MB-SMEAR', 'Stained Smear Report (Gram / AFB)', 'other', [
        tsec('specimen', 'Specimen / Site', null, true),
        tsec('findings', 'Microscopy Findings', null, true),
        tsec('comment', 'Comment'),
    ], ['dept' => 'MICRO', 'tests' => ['GRAM', 'AFB-OTH']]),

    // ---------------------------------------------------------------- urine / stool / semen microscopy
    ttpl('UR-STOOL-OP', 'Stool for Ova & Parasites (Concentration Technique)', 'other', [
        tsec('macro', 'Macroscopic (Colour / Consistency / Blood / Mucus)'),
        tsec('direct', 'Direct Wet Mount', null),
        tsel('concentration', 'Concentration Technique Result', ['None seen after concentration (this specimen)', 'Seen: protozoa (cysts / trophozoites - name below)', 'Seen: helminth ova or larvae (name below)', 'Seen: protozoa and helminths (name below)'], null, true),
        tsec('seen', 'Organisms Seen (species / stage / quantity)'),
        tsec('comment', 'Comment', 'A single negative examination does not exclude intestinal parasites; repeat specimens may be needed.'),
    ], ['dept' => 'URS', 'tests' => ['STOP']]),

    ttpl('UR-SEMEN-PV', 'Post-Vasectomy Semen Analysis', 'other', [
        tsec('abstinence', 'Time Since Vasectomy / Abstinence'),
        tsec('volume', 'Volume / Appearance'),
        tsec('wet_prep', 'Wet Preparation (Sperm Seen / Not Seen)', null, true),
        tsec('centrifuged', 'Centrifuged Pellet Examination'),
        tsec('comment', 'Comment'),
    ], ['dept' => 'URS', 'tests' => ['SEMEN-PV']]),
];
