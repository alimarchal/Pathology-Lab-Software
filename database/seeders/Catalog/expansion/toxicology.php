<?php

require_once __DIR__.'/_dsl.php';

$pn = ['Negative', '!Positive'];
$confirm = 'Presumptive screening positives are confirmed by GC-MS / LC-MS; report as detected / not detected with the cut-off used. Medico-legal chain of custody if required.';
$M = 'Immunochromatography (cut-off based) - screening only';

// name, sample, container, aliases, gap-codes, method, prep (matrix-specific collection note)
$urine = fn (string $code, string $name, array $alias, array $gap = [], string $method = 'GC-MS / LC-MS/MS', int $tat = 96) => SOD($code, $name, 'TOX-CONF', 'URN', 'URC', $tat, ['alias' => $alias, 'gap' => $gap, 'method' => $method, 'prep' => 'Fresh urine under observation; 30 mL in a clean container, tamper-evident seal. '.$confirm]);
$blood = fn (string $code, string $name, array $alias, array $gap = [], string $method = 'GC-MS / LC-MS/MS', string $prep = '', int $tat = 96) => SOD($code, $name, 'TOX-CONF', 'WB', 'FLU', $tat, ['alias' => $alias, 'gap' => $gap, 'method' => $method, 'prep' => trim('Fluoride (grey) tube, 5 mL, no alcohol swab; keep refrigerated. '.$prep.' '.$confirm)]);
$hair = fn (string $code, string $name, array $alias, array $gap = []) => SOD($code, $name, 'TOX-CONF', 'HAIR', 'HRP', 168, ['alias' => $alias, 'gap' => $gap, 'method' => 'GC-MS / LC-MS/MS (segmental hair analysis)', 'prep' => 'About 50-100 mg of head hair cut close to the scalp from the posterior vertex, root end marked, wrapped in foil. Detection window is months, not days. '.$confirm]);
$lavage = fn (string $code, string $name, array $alias, array $gap = [], string $method = 'Chemical / GC-MS screen', string $extra = '', int $tat = 48) => SOD($code, $name, 'TOX-CONF', 'GLV', 'SCN', $tat, ['alias' => $alias, 'gap' => $gap, 'method' => $method, 'prep' => $extra.' First gastric lavage aspirate (50-100 mL) in a clean glass or plastic container without preservative, before any activated charcoal where possible; keep refrigerated. '.$confirm]);
$quant = fn (string $code, string $name, string $sample, string $cont, string $unit, array $alias, array $gap = [], string $prep = '', int $tat = 120) => ASY($code, $name, 'TOX-CONF', $sample, $cont, $tat, $unit, 1, ['out' => true, 'alias' => $alias, 'gap' => $gap, 'method' => 'LC-MS/MS / GC-FID', 'prep' => trim($prep.' Not-detected / below limit of quantification is the expected finding unless therapeutic use; no population reference range.')]);

return [
    // ---- immunochromatographic urine screens (single analytes; screening only)
    Q('UD-AMP', 'Amphetamine - Urine (Screening)', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Amphetamine screen', 'Amphetamine urine'], 'method' => $M, 'prep' => 'Presumptive; confirm positives by GC-MS / LC-MS.']),
    Q('UD-MDMA', 'MDMA (Ecstasy) - Urine (Screening)', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['MDMA Screening Test in Urine', 'Ecstasy test', 'MDMA urine'], 'method' => $M, 'gap' => ['MDMSCR'], 'prep' => 'Presumptive; confirm positives by GC-MS / LC-MS.']),
    Q('UD-TRAM', 'Tramadol - Urine (Screening)', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Tramadol Screening Test in Urine', 'Tramadol urine'], 'method' => $M, 'gap' => ['TRASCR'], 'prep' => 'Presumptive; tramadol is not detected by standard opiate screens.']),
    Q('UD-MQL', 'Methaqualone - Urine (Screening)', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Screening Test for Methaqualone in Urine', 'Methaqualone urine'], 'method' => $M, 'gap' => ['SCRMET2']]),
    Q('UD-PPX', 'Propoxyphene - Urine (Screening)', 'TOX-DRG', 'URN', 'URC', 4, $pn, 'Negative', ['alias' => ['Screening Test for Propoxyphene in Urine', 'Propoxyphene urine'], 'method' => $M, 'gap' => ['SCRPRO']]),
    // ---- urine confirmation (GC-MS / LC-MS/MS)
    $urine('UC-THC', 'Cannabinoids (THC-COOH) - Urine Confirmation', ['THC urine confirmation', 'Cannabis confirmation urine'], ['COCQUACO']),
    $urine('UC-OPI', 'Opiates (Morphine / Codeine / 6-MAM) - Urine Confirmation', ['Opiates urine confirmation', 'Heroin confirmation urine'], ['COCQUACO']),
    $urine('UC-COC', 'Cocaine (Benzoylecgonine) - Urine Qualitative Confirmation', ['Urine- Cocaine-Qualitative Confirmation', 'Cocaine urine confirmation'], ['COCQUACO']),
    $urine('UC-AMP', 'Amphetamines - Urine Qualitative Confirmation', ['Urine- Amphetamines-Qualitative Confirmation', 'Amphetamine urine confirmation'], ['COCQUACO']),
    $urine('UC-MET', 'Methamphetamine - Urine Confirmation', ['Methamphetamine urine confirmation'], ['COCQUACO']),
    $urine('UC-MDMA', 'MDMA - Urine Confirmation', ['MDMA urine confirmation', 'Ecstasy confirmation'], ['COCQUACO']),
    $urine('UC-BZO', 'Benzodiazepines - Urine Confirmation', ['Benzodiazepine urine confirmation'], ['COCQUACO']),
    $urine('UC-BAR', 'Barbiturates - Urine Confirmation', ['Barbiturate urine confirmation'], ['COCQUACO']),
    $urine('UC-MTD', 'Methadone - Urine Confirmation', ['Methadone urine confirmation'], ['COCQUACO']),
    $urine('UC-PCP', 'Phencyclidine (PCP) - Urine Qualitative Confirmation', ['Urine- Phencyclidine-Qualitative Confirmation', 'PCP urine confirmation'], ['COCQUACO']),
    $urine('UC-TRAM', 'Tramadol - Urine Confirmation', ['Tramadol urine confirmation'], ['COCQUACO']),
    $quant('UQ-COC', 'Cocaine / Benzoylecgonine - Urine (Quantitative)', 'URN', 'URC', 'ng/mL', ['Cocain Urine (Quantitative)', 'Cocaine urine quantitative'], [], 'Quantitation by LC-MS/MS; screening alone is UDS5.'),
    $urine('UC-MEOH', 'Methanol - Urine Qualitative Screen', ['Qualitative Screening Test for Methanol in Urine', 'Methanol urine screen'], ['QUASCRME'], 'Headspace GC', 24),
    $urine('UC-PPD', 'Para-Phenylenediamine (PPD) - Urine Screen', ['Screening Test of Para-Phenylenediamine (PPD) in Urine', 'Hair dye poisoning urine'], ['PPD3'], 'Chemical / LC-MS screen'),
    $urine('UC-POISON', 'Poison Screening Profile - Urine', ['Poison Screening Profile in Urine', 'Urine poison screen'], ['POISCR2'], 'GC-MS / LC-MS toxicology screen'),
    $quant('UQ-PHENT', 'Phentermine Level - Urine', 'URN', 'URC', 'ng/mL', ['Phineramine Level in urine', 'Phentermine urine'], ['PHINER2']),
    $quant('UQ-MEOH', 'Methanol Level - Urine (Quantitative)', 'URN', 'URC', 'mg/dL', ['Methanol levels in Urine'], ['METHAN2']),
    // ---- blood
    $blood('BC-OPCOC', 'Opiates and Cocaine - Blood Qualitative Confirmation', ['Qualitative Confirmation of Opiates and Cocaine in Blood', 'Opiates in blood', 'Cocaine in blood'], ['QCOC']),
    $blood('BC-DOA', 'Targeted Drugs of Abuse Panel - Blood', ['Targeted Drugs of Abuse Testing in Blood', 'Blood drug screen'], ['TARDRUAB']),
    $blood('BC-MEOH', 'Methanol - Blood Qualitative Screen', ['Screening Test for Methanol in Blood', 'Methanol blood screen'], ['SCRMET'], 'Headspace GC', 'STAT ONLY: methanol poisoning is a medical emergency; bedside osmolal gap, pH and lactate come first and treatment must not wait for this result.', 24),
    $blood('BC-CNPH', 'Cyanide and Phosphine - Blood Screen', ['Screening Test for Cyanide and Phosphine in Blood', 'Rice tablet poisoning blood screen'], ['SCRCYAPH'], 'Chemical screen', 'Aluminium / zinc phosphide ("rice tablet") poisoning: phosphine is volatile - fill the tube completely, seal it airtight (sealed headspace) and send at once; gastric lavage (GL-CNPH) is the better matrix.'),
    $blood('BC-PPD', 'Para-Phenylenediamine (PPD) - Blood Screen', ['Screening Test of Para-Phenylenediamine (PPD) in Blood', 'Hair dye poisoning blood screen'], ['PPD'], 'Chemical / LC-MS screen'),
    $blood('BC-POISON', 'Poison Screening Profile - Blood', ['Poison Screening Profile in Blood', 'Blood poison screen'], ['POISCRPR'], 'GC-MS / LC-MS toxicology screen'),
    $quant('BQ-MEOH', 'Methanol Level - Blood (Quantitative)', 'WB', 'FLU', 'mg/dL', ['Methanol levels in Blood', 'Methanol level'], ['METHANOL'], 'STAT ONLY. Medical emergency in suspected methanol poisoning: consult before sending; treatment must not wait for the result.', 24),
    $quant('BQ-NICOT', 'Nicotine and Cotinine - Blood (Quantitative)', 'WB', 'FLU', 'ng/mL', ['Nicotine and cotinine levels in blood', 'Cotinine blood'], ['NICCOT']),
    $quant('BQ-PHENT', 'Phentermine Level - Blood', 'WB', 'FLU', 'ng/mL', ['Phineramine Level in blood', 'Phentermine blood'], ['PHINERAM']),
    // ---- gastric lavage
    $lavage('GL-POISON', 'Poison Screening Profile - Gastric Lavage', ['Poison Screening Profile in Gastric Lavage', 'Stomach wash poison screen'], ['PSPGL'], 'GC-MS / LC-MS toxicology screen'),
    $lavage('GL-AS-HG', 'Arsenic and Mercury - Gastric Lavage Screen', ['Screening Test for Arsenic and Mercury in Gastric Lavage'], ['SAMGL']),
    $lavage('GL-CNPH', 'Cyanide and Phosphine - Gastric Lavage Screen', ['Screening test for cyanide and phosphine in gastric lavage'], ['SCPGL'], 'Chemical / GC-MS screen', 'Phosphine is volatile: collect in a gas-tight sealed container (sealed headspace), no air gap, and send immediately; this is the better matrix for phosphide poisoning.'),
    $lavage('GL-MEOH', 'Methanol - Gastric Lavage Screen', ['Screening Test for Methanol in Gastric Lavage'], ['SMGL'], 'Headspace GC', 'STAT ONLY (medical emergency).', 24),
    $lavage('GL-PPD', 'Para-Phenylenediamine (PPD) - Gastric Lavage Screen', ['Screening Test of Para-Phenylenediamine (PPD) in Gastric Lavage'], ['PPD2']),
    // ---- hair
    $hair('HR-DOAPROF', 'Hair Drug Screening Profile', ['Hair Drug Screening Profile', 'Hair drug test'], ['HDSP']),
    $hair('HR-DOA', 'Targeted Drugs of Abuse Panel - Hair', ['Targeted Drugs of Abuse Testing in Hair'], ['TDAH']),
    $hair('HR-OPCOC', 'Opiates and Cocaine - Hair Qualitative Confirmation', ['Qualitative Confirmation of Opiates and Cocaine in Hair', 'Qualitative Confirmation Test for Cocaine in Hair'], ['QCOCH']),
    $hair('HR-NICOT', 'Nicotine - Hair Qualitative', ['Qualitative test for nicotine in hair', 'Nicotine hair test'], ['QUANICHA']),
    // ---- unknown / general toxicology
    SOD('TX-UNKGCMS', 'Unknown Compound Screening by GC-MS (Qualitative)', 'TOX-CONF', 'NBM', 'SCN', 96, ['alias' => ['Qualitative screening for unknown compounds by GCMS', 'General unknown screen', 'Unknown drug screen'], 'gap' => ['QSUCG'], 'method' => 'GC-MS library search', 'prep' => 'Choose and state the specimen type on the order (blood, urine, gastric lavage, tablet, food, drink) and the clinical history; the container follows the matrix (grey fluoride tube for blood, urine container, sterile container for lavage / tablet / residue). '.$confirm]),
    SOD('TX-NONBIO', 'Poison Profile - Non-Biological Samples (Food / Drink / Tablets / Residue)', 'TOX-CONF', 'NBM', 'SCN', 96, ['alias' => ['Poison Profile in Non-Biological Samples', 'Food poisoning analysis', 'Tablet analysis'], 'gap' => ['PPNBS'], 'method' => 'GC-MS / LC-MS toxicology screen', 'prep' => 'Original container sealed and labelled; chain of custody for medico-legal cases.']),
    $quant('TX-LCMSQ', 'Quantitative Estimation of a Named Analyte by LC-MS/MS', 'WB', 'FLU', 'ng/mL', ['Quantitative estimation of analyte of interest using LCMSMS', 'LC-MS/MS drug level'], ['QEAIUL'], 'Name the analyte and matrix when ordering; matrix-specific validation applies.'),
    SOT('TX-SCRQUANT', 'Toxicology Screen with Quantitation (Analyser-based)', 'TOX-CONF', 'URN', 'URC', 72, ['alias' => ['Screening and Quantitative estimation of analyte of interest using Tox Analyzer', 'Tox analyser screen'], 'gap' => ['SQEAIU'], 'method' => 'Toxicology analyser (LC-MS/GC-MS library)', 'prep' => 'State the matrix; results are reported per detected analyte with concentration where validated.']),
    // ---- heavy metals / trace elements
    ASY('CADMIUM', 'Cadmium (Whole Blood)', 'TOX-HM', 'WB', 'TRE', 168, 'ug/L', 1, ['out' => true, 'alias' => ['Cadmium Levels in Blood', 'Blood cadmium'], 'gap' => ['CADMIUM'], 'method' => 'ICP-MS', 'prep' => 'Trace-element (royal blue) tube; smokers have higher values; avoid metal needles.']),
    ASY('FLUORIDE', 'Fluoride (Serum)', 'TOX-HM', 'SER', 'TRE', 168, 'mg/L', 2, ['out' => true, 'alias' => ['Fluoride Level', 'Serum fluoride'], 'gap' => ['FLUORIDE'], 'method' => 'Ion-selective electrode', 'prep' => 'Plastic (not glass) trace-element tube; fluorosis assessment is often by urine fluoride.']),
    ASY('MANGANESE', 'Manganese (Whole Blood)', 'TOX-HM', 'WB', 'TRE', 168, 'ug/L', 1, ['out' => true, 'alias' => ['Manganese Blood', 'Blood manganese'], 'gap' => ['MANGANES'], 'method' => 'ICP-MS', 'prep' => 'Trace-element (royal blue) tube; avoid metal needles.']),
];
