<?php

require_once __DIR__.'/helpers.php';

$growth = ['No growth after 48 hours of incubation', '!Growth of organism'];
$AST = fn (string $p) => [
    X($p.'-ORG', 'Organism Isolated'), X($p.'-CC', 'Colony Count'), X($p.'-AST', 'Antibiotic Sensitivity (S / I / R, CLSI)'), X($p.'-COM', 'Comments'),
];

return [
    T('CS-URINE', 'Urine Culture & Sensitivity', 'MICRO-CS', 'URNMS', 'URS', 72, array_merge([
        X('UC-DIR', 'Direct Microscopy (pus cells / RBCs / bacteria)'), O('UC-GRO', 'Culture Result', ['No growth after 48 hours', '!Significant growth (>= 10^5 CFU/mL)', '!Insignificant growth (< 10^5 CFU/mL)', '!Mixed growth / contaminated'], 'No growth'),
    ], $AST('UC')), ['alias' => ['Urine C/S', 'Urine culture', 'Urine culture and sensitivity', 'Urine C&S'], 'method' => 'Quantitative culture, disc diffusion (CLSI)', 'prep' => 'Clean-catch midstream urine in sterile container before antibiotics; deliver within 2 hours or refrigerate.']),
    T('CS-BLOOD', 'Blood Culture & Sensitivity', 'MICRO-CS', 'BLC', 'BCB', 168, array_merge([
        O('BC-GRO', 'Culture Result', ['No growth after 5 days', '!Growth detected'], 'No growth after 5 days'),
    ], $AST('BC')), ['alias' => ['Blood C/S', 'Blood culture', 'BACTEC', 'Blood C&S'], 'method' => 'Automated continuous-monitoring culture (BACTEC / BacT/ALERT)', 'prep' => 'Two sets from separate venepunctures, skin antisepsis, before antibiotics; 8-10 mL adult / 1-3 mL paediatric per bottle.']),
    T('CS-SPUTUM', 'Sputum Culture & Sensitivity', 'MICRO-CS', 'SPT', 'SPC', 72, array_merge([
        X('SC-GRAM', 'Gram Stain Smear'), O('SC-GRO', 'Culture Result', ['Normal respiratory flora', '!Pathogen isolated', 'No growth'], 'Normal respiratory flora'),
    ], $AST('SC')), ['alias' => ['Sputum C/S', 'Sputum culture', 'Sputum C&S'], 'prep' => 'Early-morning deep cough sputum after mouth rinse; not saliva.']),
    T('CS-WOUND', 'Wound / Pus Culture & Sensitivity', 'MICRO-CS', 'PUS', 'SWT', 72, array_merge([
        X('WC-GRAM', 'Gram Stain Smear'), O('WC-GRO', 'Culture Result', ['No growth', '!Growth of organism'], 'No growth'),
    ], $AST('WC')), ['alias' => ['Pus C/S', 'Wound swab C/S', 'Wound culture', 'Pus culture']]),
    T('CS-STOOL', 'Stool Culture & Sensitivity', 'MICRO-CS', 'STL', 'STC', 72, array_merge([
        O('STC-GRO', 'Culture Result', ['No Salmonella / Shigella / Campylobacter isolated', '!Pathogen isolated'], 'No enteric pathogen isolated'),
    ], $AST('STC')), ['alias' => ['Stool C/S', 'Stool culture', 'Salmonella Shigella culture'], 'prep' => 'Fresh stool in sterile container; or rectal swab in transport medium.']),
    T('CS-SWAB', 'Swab Culture & Sensitivity (Throat / Ear / Eye / Nasal / HVS)', 'MICRO-CS', 'SWB', 'SWT', 72, array_merge([
        X('SW-SITE', 'Site of Swab'), X('SW-GRAM', 'Gram Stain Smear'), O('SW-GRO', 'Culture Result', ['Normal flora', '!Pathogen isolated', 'No growth'], 'Normal flora'),
    ], $AST('SW')), ['alias' => ['Throat swab', 'HVS culture', 'Ear swab', 'Eye swab', 'Nasal swab', 'Vaginal swab C/S', 'Swab C/S']]),
    T('CS-SEMEN', 'Semen Culture & Sensitivity', 'MICRO-CS', 'SMN', 'SCN', 72, array_merge([
        O('SMC-GRO', 'Culture Result', ['No growth', '!Growth of organism'], 'No growth'),
    ], $AST('SMC')), ['sex' => 'male', 'alias' => ['Semen C/S']]),
    T('CS-FLUID', 'Body Fluid Culture & Sensitivity (Pleural / Ascitic / Synovial / CSF)', 'MICRO-CS', 'FLD', 'SCN', 96, array_merge([
        X('FC-SITE', 'Fluid Type'), X('FC-GRAM', 'Gram Stain Smear'), O('FC-GRO', 'Culture Result', ['No growth after 5 days', '!Growth of organism'], 'No growth'),
    ], $AST('FC')), ['alias' => ['Fluid C/S', 'Pleural fluid culture', 'Ascitic culture', 'CSF culture', 'Synovial culture']]),
    T('CS-TIP', 'Catheter Tip / Device Culture & Sensitivity', 'MICRO-CS', 'CTIP', 'SCN', 96, array_merge([O('TIP-GRO', 'Culture Result', ['No growth', '!Growth of organism'], 'No growth')], $AST('TIP')), ['alias' => ['CVP tip culture', 'Catheter tip C/S'], 'prep' => '5 cm distal catheter segment cut aseptically into a sterile container; no transport medium.']),
    T('CS-GEN', 'Culture & Sensitivity (Other Specimen)', 'MICRO-CS', 'SWB', 'SCN', 72, array_merge([X('GEN-SITE', 'Specimen / Site'), O('GEN-GRO', 'Culture Result', ['No growth', '!Growth of organism'], 'No growth')], $AST('GEN')), ['alias' => ['C/S', 'Culture and sensitivity']]),
    T('CS-CSF', 'CSF Examination & Culture', 'MICRO-CS', 'CSF', 'SCN', 48, [
        X('CSF-APP', 'Appearance'), N('CSF-CELL', 'Total Cell Count', '/uL', 0, ['A 28d- 0 5']), X('CSF-DIFF', 'Differential (Neutrophils / Lymphocytes)'),
        N('CSF-PRO', 'CSF Protein', 'mg/dL', 0, ['A 28d- 15 45']), N('CSF-GLU', 'CSF Glucose', 'mg/dL', 0, ['A 28d- 40 70 - -']), X('CSF-GRAM', 'Gram Stain'), X('CSF-CUL', 'Culture & Sensitivity'),
    ], ['alias' => ['CSF DR', 'CSF analysis', 'Meningitis profile', 'CSF R/E'], 'prep' => 'Do not refrigerate; transport immediately. Paired serum glucose recommended.']),
    T('CS-TB', 'Mycobacterial Culture (AFB Culture, MGIT / LJ)', 'MICRO-CS', 'SPT', 'SPC', 1008, [O('TBC', 'AFB Culture', ['No growth of M. tuberculosis after 6 weeks', '!M. tuberculosis complex isolated', '!Non-tuberculous mycobacteria isolated'], 'No growth'), X('TBC-DST', 'Drug Susceptibility')], ['out' => true, 'alias' => ['TB culture', 'MGIT', 'AFB C/S']]),

    // Stains
    T('AFB', 'AFB Smear (Ziehl-Neelsen Stain) - Sputum', 'MICRO-STAIN', 'SPT', 'SPC', 6, [
        O('AFB1', 'AFB Smear Grade', ['No AFB seen', '!Scanty (1-9 / 100 fields)', '!1+ (10-99 / 100 fields)', '!2+ (1-10 / field)', '!3+ (> 10 / field)'], 'No AFB seen'),
    ], ['alias' => ['AFB', 'ZN stain', 'Ziehl Neelsen', 'Sputum for AFB', 'TB smear', 'Sputum AFB'], 'method' => 'Ziehl-Neelsen / Auramine', 'prep' => 'Two or three early-morning sputum samples on consecutive days.']),
    T('AFB-OTH', 'AFB Smear (ZN Stain) - Other Specimen (Pus / Fluid / Tissue / Urine)', 'MICRO-STAIN', 'FLD', 'SCN', 8, [X('AFBO-SITE', 'Specimen'), O('AFBO', 'AFB Smear Result', ['No AFB seen', '!AFB seen'], 'No AFB seen')], ['alias' => ['ZN other', 'AFB pus', 'AFB urine']]),
    T('GRAM', 'Gram Stain', 'MICRO-STAIN', 'SLD', 'SLD', 4, [X('GR-SITE', 'Specimen'), X('GR-RES', 'Gram Stain Findings')], ['alias' => ['Gram staining', 'Gram stain smear']]),
    T('KOH', 'KOH Mount (Fungal Elements)', 'MICRO-FUN', 'SKN', 'SCN', 6, [O('KOH-R', 'KOH Mount', ['No fungal elements seen', '!Fungal hyphae seen', '!Yeast cells seen'], 'No fungal elements seen')], ['alias' => ['KOH', 'Fungal smear', 'Skin scraping KOH', 'Nail scraping KOH']]),
    T('FUNGAL-C', 'Fungal Culture (Sabouraud Agar)', 'MICRO-FUN', 'SKN', 'SCN', 504, [O('FC1', 'Fungal Culture', ['No fungal growth after 4 weeks', '!Dermatophyte isolated', '!Candida species isolated', '!Mould isolated'], 'No fungal growth'), X('FC1-ORG', 'Organism Identification')], ['alias' => ['Fungus culture', 'Mycology culture', 'Fungal C/S']]),
    T('INDIA', 'India Ink / Cryptococcal Stain (CSF)', 'MICRO-STAIN', 'CSF', 'SCN', 4, [O('INK', 'India Ink', ['Capsulated yeast not seen', '!Capsulated yeast seen'], 'Not seen')], ['alias' => ['India ink']]),
    Q('CRAG', 'Cryptococcal Antigen (CrAg, LFA)', 'MICRO-STAIN', 'SER', 'SST', 8, ['Negative', '!Positive'], 'Negative', ['alias' => ['CrAg', 'Cryptococcus antigen']]),
    Q('WETMOUNT', 'Wet Mount / Saline Preparation (Trichomonas, Yeast, Clue cells)', 'MICRO-STAIN', 'SWB', 'SCN', 4, ['Negative', '!Trichomonas vaginalis seen', '!Yeast seen', '!Clue cells seen'], 'Negative', ['alias' => ['HVS wet mount', 'Vaginal wet prep']]),
    Q('LEPROSY', 'Skin Smear for AFB (Leprosy / Slit Skin)', 'MICRO-STAIN', 'SKN', 'SLD', 24, ['No AFB seen', '!AFB seen'], 'No AFB seen', ['alias' => ['Slit skin smear', 'Leprosy smear']]),
    Q('CDIFF', 'Clostridioides difficile Toxin A/B', 'MICRO-STAIN', 'STL', 'STC', 8, ['Negative', '!Positive'], 'Negative', ['alias' => ['C diff toxin', 'C difficile']]),
    Q('GIARDIA', 'Giardia / Cryptosporidium Antigen (Stool)', 'MICRO-STAIN', 'STL', 'STC', 8, ['Negative', '!Positive'], 'Negative', ['alias' => ['Giardia antigen']]),
    Q('ROTA', 'Rotavirus / Adenovirus Antigen (Stool)', 'MICRO-STAIN', 'STL', 'STC', 6, ['Negative', '!Positive'], 'Negative', ['alias' => ['Rotavirus antigen', 'Rota card']]),
    Q('STREPA', 'Rapid Strep A Antigen (Throat Swab)', 'MICRO-STAIN', 'SWB', 'SWT', 2, ['Negative', '!Positive'], 'Negative', ['alias' => ['Strep A card', 'Throat swab rapid']]),
    Q('CHLAMAG', 'Chlamydia / Gonorrhoea Antigen (Swab)', 'MICRO-STAIN', 'SWB', 'SWT', 24, ['Negative', '!Positive'], 'Negative', ['alias' => ['Chlamydia', 'GC antigen']]),
    Q('INFLAG', 'Influenza A/B Rapid Antigen', 'MICRO-STAIN', 'NPS', 'VTM', 2, ['Negative', '!Influenza A positive', '!Influenza B positive'], 'Negative', ['alias' => ['Flu A B', 'Influenza card']]),

    // ---- Added after domain review (section E) ----
    T('CS-VIBRIO', 'Stool Culture - Vibrio cholerae (TCBS) & Sensitivity', 'MICRO-CS', 'STL', 'STC', 72, array_merge([
        O('VC-GRO', 'Culture Result', ['No Vibrio cholerae isolated', '!Vibrio cholerae isolated', '!Other Vibrio species isolated'], 'No Vibrio cholerae isolated'),
    ], $AST('VC')), ['alias' => ['Cholera culture', 'Vibrio culture', 'Stool for cholera', 'Rice water stool culture'], 'prep' => 'Fresh watery stool or rectal swab in Cary-Blair / alkaline peptone water; transport promptly. Notifiable disease - report positive result to public health.']),
    T('CS-SALM', 'Stool Culture - Salmonella / Shigella (Selective Media) & Sensitivity', 'MICRO-CS', 'STL', 'STC', 72, array_merge([
        O('SAL-GRO', 'Culture Result', ['No Salmonella / Shigella isolated', '!Salmonella species isolated', '!Shigella species isolated'], 'No Salmonella / Shigella isolated'),
    ], $AST('SAL')), ['alias' => ['Salmonella stool culture', 'Typhoid stool culture', 'Shigella culture', 'Carrier stool culture'], 'prep' => 'Fresh stool or rectal swab in transport medium before antibiotics; for typhoid carrier screening collect 3 consecutive samples.']),
];
