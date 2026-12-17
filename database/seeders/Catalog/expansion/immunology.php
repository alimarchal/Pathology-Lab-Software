<?php

require_once __DIR__.'/_dsl.php';

$RN = ['Non-reactive', '!Reactive'];
$PN = ['Negative', '!Positive'];

return [
    // ---- hepatitis / viral / HIV (method named; rapid-card and lab immunoassay stay separate tests)
    Q('HDVIGM', 'Hepatitis D (Delta) IgM Antibody', 'IMM-HEP', 'SER', 'SST', 72, $RN, 'Non-reactive', ['alias' => ['Hep Delta Ab (IgM)', 'HDV IgM', 'Anti-HDV IgM'], 'out' => true, 'method' => 'ELISA / CLIA', 'gap' => ['HDVIGM'], 'prep' => 'Test only in HBsAg-positive patients; total antibody is HDVAB.']),
    AB('PARVOG', 'Parvovirus B19 IgG', 'IMM-VIR', 72, ['alias' => ['Anti-Parvovirus B19 IgG', 'B19 IgG'], 'method' => 'ELISA / CLIA', 'out' => true, 'gap' => ['APBI']]),
    AB('PARVOM', 'Parvovirus B19 IgM', 'IMM-VIR', 72, ['alias' => ['Anti-Parvovirus B19 IgM', 'B19 IgM'], 'method' => 'ELISA / CLIA', 'out' => true, 'gap' => ['APBI2']]),
    // ---- fever & tropical serology
    AB('BRUIGG', 'Brucella IgG (ELISA)', 'IMM-FEV', 24, ['alias' => ['Serum Brucella IgG', 'Brucella IgG'], 'method' => 'ELISA', 'out' => true, 'prep' => 'Lab immunoassay: not the same as the Rose Bengal / agglutination screen (BRUCELLA). Paired sera 2 weeks apart help in chronic disease.']),
    AB('BRUIGM', 'Brucella IgM (ELISA)', 'IMM-FEV', 24, ['alias' => ['Serum Brucella IgM', 'Brucella IgM'], 'method' => 'ELISA', 'out' => true, 'prep' => 'Lab immunoassay: not the same as the Rose Bengal / agglutination screen (BRUCELLA).']),
    AB('LEPTOG', 'Leptospira IgG', 'IMM-FEV', 48, ['alias' => ['Leptospira Abs (IgG)', 'Serum Anti Leptospiral IgG', 'Leptospira IgG'], 'method' => 'ELISA', 'out' => true, 'gap' => ['LEPG']]),
    AB('MYCOIGG', 'Mycoplasma pneumoniae IgG', 'IMM-FEV', 48, ['alias' => ['Mycoplasma IgG', 'Mycoplasma Pneumoniae IgG'], 'method' => 'ELISA / CLIA', 'out' => true, 'gap' => ['MYCPNEIG']]),
    AB('MYCODOTG', 'Mycoplasma Antibody IgG (Mycodot)', 'IMM-FEV', 48, ['alias' => ['Serum Mycodot IgG', 'Mycodot IgG'], 'method' => 'Dot immunobinding assay', 'out' => true, 'gap' => ['MYCIGG']]),
    AB('MYCODOTM', 'Mycoplasma Antibody IgM (Mycodot)', 'IMM-FEV', 48, ['alias' => ['Serum Mycodot IgM', 'Mycodot IgM'], 'method' => 'Dot immunobinding assay', 'out' => true, 'gap' => ['MYCIGM']]),
    AB('CHIKG', 'Chikungunya IgG', 'IMM-FEV', 72, ['alias' => ['Chikungunya Virus IgG'], 'method' => 'ELISA', 'out' => true, 'gap' => ['CHIVIRIG'], 'prep' => 'Research / referral use; IgG indicates past exposure.']),
    T('LYME', 'Lyme Disease Antibodies (IgG / IgM)', 'IMM-FEV', 'SER', 'SST', 168, [O('LYME-G', 'Borrelia IgG', ['Negative', '!Positive', '!Equivocal'], 'Negative'), O('LYME-M', 'Borrelia IgM', ['Negative', '!Positive', '!Equivocal'], 'Negative'), X('LYME-C', 'Comment / Confirmatory Immunoblot')],
        ['alias' => ['Lyme IgG/IgM', 'Borrelia serology'], 'out' => true, 'method' => 'ELISA with confirmatory immunoblot', 'gap' => ['LYMIGGIG']]),
    AB('WNVG', 'West Nile Virus IgG', 'IMM-FEV', 168, ['alias' => ['West Nile IgG'], 'method' => 'ELISA', 'out' => true, 'gap' => ['WNVI'], 'prep' => 'Referral / research use only.']),
    AB('WNVM', 'West Nile Virus IgM', 'IMM-FEV', 168, ['alias' => ['West Nile IgM'], 'method' => 'ELISA', 'out' => true, 'gap' => ['WNVI2'], 'prep' => 'Referral / research use only.']),
    AB('YFVG', 'Yellow Fever Virus IgG', 'IMM-FEV', 168, ['alias' => ['Yellow Fever IgG'], 'method' => 'ELISA', 'out' => true, 'gap' => ['YFVI'], 'prep' => 'Referral / research use only; also used for vaccination-status checks.']),
    AB('YFVM', 'Yellow Fever Virus IgM', 'IMM-FEV', 168, ['alias' => ['Yellow Fever IgM'], 'method' => 'ELISA', 'out' => true, 'gap' => ['YFVI2'], 'prep' => 'Referral / research use only.']),
    AB('ZIKAG', 'Zika Virus IgG', 'IMM-FEV', 168, ['alias' => ['Zika IgG'], 'method' => 'ELISA', 'out' => true, 'gap' => ['ZIKVIRIG'], 'prep' => 'Referral / research use only; cross-reacts with dengue.']),
    AB('ZIKAM', 'Zika Virus IgM', 'IMM-FEV', 168, ['alias' => ['Zika IgM'], 'method' => 'ELISA', 'out' => true, 'gap' => ['ZIKVIR2'], 'prep' => 'Referral / research use only; cross-reacts with dengue.']),
    T('TSPOTTB', 'T-SPOT.TB (ELISPOT IGRA)', 'IMM-FEV', 'WB', 'HEP', 72, [O('TSPOT-R', 'T-SPOT.TB Result', ['Negative', '!Positive', '!Borderline', '!Invalid'], 'Negative'), X('TSPOT-S', 'Spot Counts (Nil / Panel A / Panel B / Positive)')],
        ['alias' => ['T-Spot TB Test', 'T. Spot TB', 'TSPOT'], 'out' => true, 'method' => 'ELISPOT (interferon-gamma release assay)', 'prep' => 'Lithium-heparin tube; a separate assay from QuantiFERON-TB Gold (QUANTI) - results and cut-offs are not interchangeable.']),
    // ---- syphilis
    Q('FTAABS', 'FTA-ABS (Fluorescent Treponemal Antibody Absorption)', 'IMM-STD', 'SER', 'SST', 48, $RN, 'Non-reactive', ['alias' => ['FTA-ABS', 'Serum FTA-Absorption', 'Fluorescent treponemal antibody'], 'out' => true, 'method' => 'Indirect immunofluorescence', 'prep' => 'Confirmatory treponemal test (distinct from TPHA).']),
    Q('TPHACSF', 'TPHA / Treponemal Antibody - CSF (Neurosyphilis)', 'IMM-STD', 'CSF', 'SCN', 48, $RN, 'Non-reactive', ['alias' => ['Treponema pallidum Antibodies TPHA (Syphilis) (CSF)', 'CSF TPHA'], 'out' => true, 'method' => 'Haemagglutination']),
    AB('COVSPIKE', 'SARS-CoV-2 Spike (S) Protein IgG Antibody', 'IMM-VIR', 24, ['alias' => ['COVID Spike Protein Antibodies', 'Spike antibody', 'Covid vaccine antibody'], 'method' => 'CLIA (quantitative)', 'prep' => 'Reflects vaccine or infection response; cut-offs and units are assay-specific.']),
    // ---- autoimmunity
    AB('HISTONEAB', 'Anti-Histone Antibodies', 'IMM-AUTO', 168, ['alias' => ['Anti Histone', 'Anti Histone Ab'], 'method' => 'ELISA', 'out' => true, 'gap' => ['HIS'], 'prep' => 'Drug-induced lupus work-up.']),
    AB('IAAB', 'Insulin Autoantibodies (IAA)', 'IMM-AUTO', 168, ['alias' => ['Insulin autoantibodies', 'Serum Insulin Autoantibody'], 'method' => 'ELISA / RIA', 'out' => true, 'gap' => ['IAA'], 'prep' => 'Sample before any exogenous insulin therapy (insulin antibodies develop on treatment).']),
    AB('PCAB', 'Anti-Parietal Cell Antibodies', 'IMM-AUTO', 168, ['alias' => ['Parietal Cell Ab.', 'Anti-Parietal Cells Antibodies', 'APCA'], 'method' => 'IFA / ELISA', 'out' => true, 'gap' => ['PCAB']]),
    AB('PLA2R', 'Anti-PLA2R Antibody (Membranous Nephropathy)', 'IMM-AUTO', 168, ['alias' => ['Phospholipase-A2-receptor-IgG abs', 'Anti-phospholipase A2 receptors (PLA2R)', 'PLA2R'], 'method' => 'ELISA / IFA', 'out' => true, 'gap' => ['PLRA']]),
    AB('ACENP', 'Anti-Centromere Antibody', 'IMM-AUTO', 168, ['alias' => ['Anti-Centromere Antibody', 'ACA', 'CREST antibody'], 'method' => 'IFA / ELISA', 'out' => true, 'gap' => ['AC']]),
    AB('FRAB', 'Folate Receptor Autoantibody (FRAT)', 'IMM-AUTO', 336, ['alias' => ['Folate Receptor antibody', 'FRAT'], 'out' => true, 'gap' => ['FRAT'], 'prep' => 'Referral test (cerebral folate deficiency work-up).']),
    AB('IFAB', 'Intrinsic Factor Antibody', 'IMM-AUTO', 168, ['alias' => ['Intrinsic Factor Ab.', 'Anti-intrinsic factor', 'Pernicious anaemia antibody'], 'method' => 'ELISA / CLIA', 'out' => true, 'gap' => ['IFA']]),
    AB('ICAAB', 'Islet Cell Antibodies (ICA)', 'IMM-AUTO', 168, ['alias' => ['Islet cell antibodies'], 'method' => 'Indirect immunofluorescence', 'out' => true, 'gap' => ['ICAB']]),
    AB('RIBPAB', 'Anti-Ribosomal P Antibody', 'IMM-AUTO', 168, ['alias' => ['Ribosomal P', 'Anti ribosomal P'], 'method' => 'ELISA', 'out' => true, 'gap' => ['RIBP']]),
    AB('SLAAB', 'Anti-SLA / LP (Soluble Liver Antigen) Antibody', 'IMM-AUTO', 168, ['alias' => ['SLA', 'Anti-SLA', 'Soluble liver antigen'], 'method' => 'ELISA / immunoblot', 'out' => true, 'gap' => ['SLA'], 'prep' => 'Autoimmune hepatitis type 3 marker.']),
    T('ANAIB', 'ANA Profile by Immunoblot (Line Assay)', 'IMM-AUTO', 'SER', 'SST', 72, [X('ANAIB-R', 'Antigens Reactive (nRNP, Sm, SS-A, SS-B, Scl-70, Jo-1, CENP-B, dsDNA, nucleosomes, histones, ribosomal P, AMA-M2)'), X('ANAIB-C', 'Comment')],
        ['alias' => ['ANA by Immunoblot (ANA Quantrix)', 'ANA line immunoassay', 'ANA Quantrix'], 'out' => true, 'method' => 'Line immunoassay (immunoblot)']),
    // ---- neuro-immunology
    AB('ACHRAB', 'Acetylcholine Receptor (AChR) Antibody', 'IMM-NEURO', 168, ['alias' => ['Acetyle Choline Receptor Abs', 'Serum Acetylcholine Receptor Antibodies', 'AChR Ab', 'ACRA'], 'method' => 'RIA / ELISA', 'out' => true, 'gap' => ['ACETY']]),
    AB('MUSKAB', 'Anti-MuSK Antibody', 'IMM-NEURO', 168, ['alias' => ['Anti Musk Antibodies', 'MuSK antibody'], 'method' => 'RIA / ELISA', 'out' => true, 'gap' => ['ANTMUSAN'], 'prep' => 'Seronegative myasthenia gravis work-up.']),
    AB('AQP4AB', 'Aquaporin-4 IgG Antibody (NMO)', 'IMM-NEURO', 168, ['alias' => ['Serum Anti-AQP-4', 'Aquaporin 4-IgG abs (NMO)', 'NMO-IgG', 'AQP4 antibody'], 'method' => 'Cell-based assay (preferred) / ELISA', 'out' => true, 'gap' => ['NMOG']]),
    AB('MOGAB', 'Anti-MOG Antibody', 'IMM-NEURO', 168, ['alias' => ['Serum Anti-MOG', 'Anti Myeline Oligodendrocyte Glycoprotein (MOG)Abs', 'MOG antibody'], 'method' => 'Cell-based assay', 'out' => true, 'gap' => ['MOG']]),
    AB('GD1AG', 'Anti-GD1a Antibody IgG', 'IMM-NEURO', 168, ['alias' => ['GD1A Antibody Igg'], 'method' => 'Immunoblot / ELISA', 'out' => true, 'gap' => ['GD1ANT3']]),
    AB('GD1AM', 'Anti-GD1a Antibody IgM', 'IMM-NEURO', 168, ['alias' => ['GD1A Antibody Igm'], 'method' => 'Immunoblot / ELISA', 'out' => true, 'gap' => ['GD1ANT2']]),
    AB('GD1BG', 'Anti-GD1b Antibody IgG', 'IMM-NEURO', 168, ['alias' => ['GD1B Antibody Igg'], 'method' => 'Immunoblot / ELISA', 'out' => true, 'gap' => ['GD1ANTIG']]),
    AB('GM1G', 'Anti-GM1 Antibody IgG', 'IMM-NEURO', 168, ['alias' => ['GM1 Antibody Igg'], 'method' => 'Immunoblot / ELISA', 'out' => true, 'gap' => ['GM1ANTIG']]),
    AB('GM1M', 'Anti-GM1 Antibody IgM', 'IMM-NEURO', 168, ['alias' => ['GM1 Antibody Igm'], 'method' => 'Immunoblot / ELISA', 'out' => true, 'gap' => ['GM1ANT2']]),
    AB('GQ1BG', 'Anti-GQ1b Antibody IgG', 'IMM-NEURO', 168, ['alias' => ['GQ1B Antibody Igg', 'Miller Fisher antibody'], 'method' => 'Immunoblot / ELISA', 'out' => true, 'gap' => ['GQ1ANTIG']]),
    T('NEURONAB', 'Paraneoplastic Neuronal Antibody Panel (Amphiphysin, CV2, Hu, Ri, Yo, PNMA2, SOX1, Titin)', 'IMM-NEURO', 'SER', 'SST', 336, [X('NNA-R', 'Antibodies Detected'), X('NNA-C', 'Comment')],
        ['alias' => ['Neuronal Ab', 'Paraneoplastic panel', 'Anti-Hu Yo Ri'], 'out' => true, 'method' => 'Line immunoassay / IFA', 'gap' => ['NAB']]),
    T('OLIGOBAND', 'Oligoclonal Bands (CSF and Paired Serum)', 'IMM-NEURO', 'CSF', 'SCN', 168, [O('OCB-R', 'Oligoclonal Bands', ['Absent', '!Present - CSF-restricted (type 2)', '!Present - CSF-restricted bands plus identical bands in serum (type 3)', '!Mirror pattern - identical bands in CSF and serum (type 4)', '!Monoclonal bands in CSF and serum (type 5)'], 'Absent'), X('OCB-C', 'Comment')],
        ['alias' => ['Oligoclonal Bands', 'OCB', 'CSF oligoclonal bands'], 'out' => true, 'method' => 'Isoelectric focusing with immunofixation', 'gap' => ['OLIBAN'], 'prep' => 'Send CSF with a serum sample drawn the same day.']),
    AB('NMDARAB', 'Anti-NMDA Receptor Antibody (CSF with Paired Serum)', 'IMM-NEURO', 168, ['alias' => ['Serum Anti-NMDA', 'NMDAR antibody', 'Autoimmune encephalitis antibody'], 'method' => 'Cell-based assay', 'out' => true, 'gap' => ['ANTNMD'], 'prep' => 'CSF is the preferred sample (send a paired serum drawn the same day): a serum-only negative can be falsely reassuring.'], 'CSF', 'SCN'),
    // ---- fungal serology / antigen
    AB('ASPERGAB', 'Aspergillus Antibodies (IgG)', 'IMM-FUN', 168, ['alias' => ['Aspergillus antibodies'], 'method' => 'ELISA / precipitin', 'out' => true, 'gap' => ['ASPANT']]),
    AB('BDGLUCAN', '(1,3)-Beta-D-Glucan', 'IMM-FUN', 168, ['alias' => ['Beta D Glucan', 'BDG'], 'method' => 'Chromogenic Limulus assay', 'out' => true, 'gap' => ['BETDGLU'], 'prep' => 'Avoid glass contamination; false positives with IV immunoglobulin, albumin, haemodialysis membranes.']),
    AB('CANDAB', 'Candida Antibodies (IgG / IgA / IgM)', 'IMM-FUN', 168, ['alias' => ['Candida Albican Antibodies', 'Candida serology'], 'method' => 'ELISA', 'out' => true, 'gap' => ['CAAIII']]),
    AB('GALMAN', 'Aspergillus Galactomannan Antigen (Serum)', 'IMM-FUN', 72, ['alias' => ['Serum Galactomannan', 'Aspergillus Galactomannan', 'Galactomannan', 'Aspergillus antigen'], 'method' => 'ELISA (index)', 'out' => true, 'gap' => ['ASPG'], 'prep' => 'Serum. Bronchoalveolar lavage galactomannan is GALMANBAL (own specimen and cut-off). False positives with some beta-lactam products and plasma-lyte.'], 'SER', 'SST'),
    AB('GALMANBAL', 'Aspergillus Galactomannan Antigen (BAL Fluid)', 'IMM-FUN', 72, ['alias' => ['BAL Galactomannan', 'Galactomannan BAL'], 'method' => 'ELISA (index)', 'out' => true, 'prep' => 'Bronchoalveolar lavage fluid in a sterile container; the BAL cut-off differs from serum.'], 'BAL', 'SCN'),
    // ---- inflammation / allergy / immunoglobulins
    ASY('TNFA', 'TNF-alpha', 'IMM-INF', 'SER', 'SST', 168, 'pg/mL', 1, ['alias' => ['TNF Alpha', 'Tumor necrosis factor alpha'], 'out' => true, 'gap' => ['TNFALP']]),
    ASY('IGG4', 'Serum IgG4', 'IMM-ALL', 'SER', 'SST', 72, 'mg/dL', 0, ['alias' => ['Serum Human IgG 4', 'IgG4 level', 'IgG4-related disease'], 'out' => true, 'gap' => ['HUMIGG4'], 'method' => 'Nephelometry']),
    SOT('FOODIGG', 'Food-Specific IgG (Food Intolerance Panel)', 'IMM-ALL', 'SER', 'SST', 168, ['alias' => ['Food Detective', 'Food intolerance test', 'IgG food panel'], 'gap' => ['FOODET'], 'method' => 'ELISA / microarray', 'prep' => 'Clinical validity of IgG-based food-intolerance testing is disputed (AAAAI and EAACI do not recommend it); offer only under lab-director policy. The report MUST print this disclaimer: "Food-specific IgG reflects exposure, not allergy or intolerance; it is not recommended for diagnosis." Not an allergy test (see specific IgE panels).']),
    AB('LEISHAB', 'Leishmania Antibodies (ELISA / IFAT)', 'IMM-FEV', 168, ['alias' => ['Leishmania Antibodies', 'Leishmania Antibodies (From Outsource UK)', 'Kala-azar antibody ELISA'], 'method' => 'ELISA / IFAT', 'out' => true, 'prep' => 'Laboratory antibody test: separate from the rK39 rapid card (LEISHRK39).']),
];
