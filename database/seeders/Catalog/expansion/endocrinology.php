<?php

require_once __DIR__.'/_dsl.php';

$ins = 'Per manufacturer insert / lab-established range';
$dyn = 'Per protocol and manufacturer insert; response criteria are assay- and protocol-specific';
$stim = fn (string $p, array $times, string $unit, int $dec) => array_map(fn ($t) => N("$p-$t", "Level at $t min", $unit, $dec, AR($dyn)), $times);
$mgrp = 'Late-night sample (23:00-24:00); sleeping and awake midnight cortisol have different cut-offs, so record the patient state.';

return [
    // ---- dynamic / timed endocrine tests
    T('ACTHST', 'ACTH (Synacthen) Stimulation Test - Cortisol (0 / 30 / 60 min)', 'ENDO-DYN', 'SER', 'SST', 24, [
        N('ACTHST-0', 'Cortisol baseline', 'ug/dL', 1, AR($dyn)), N('ACTHST-30', 'Cortisol 30 min', 'ug/dL', 1, AR($dyn)), N('ACTHST-60', 'Cortisol 60 min', 'ug/dL', 1, AR($dyn)),
        F('ACTHST-PK', 'Peak Cortisol', 'ug/dL', 1, 'max([ACTHST-0],[ACTHST-30],[ACTHST-60])', ['A 18y- - - - -|Adequate-response (peak cortisol) cut-off is assay- and protocol-specific: use the value verified for this laboratory\'s cortisol assay (manufacturer insert); newer assays use lower cut-offs than the older fixed value']),
    ], ['alias' => ['Short Synacthen Test', 'ACTH Stimulation Test (Short)', 'Synacthen test', 'Cosyntropin stimulation test'], 'gap' => ['SSPG'], 'prep' => 'Adults: 250 ug tetracosactide IM/IV after a baseline sample (morning); stop hydrocortisone for 24 hours first; not valid in recent-onset secondary adrenal insufficiency. Children and neonates: dose by age / weight per the paediatric endocrine protocol (neonatal 125 ug); a low-dose 1 ug variant exists and has its own interpretation.']),
    T('CAHSTIM', 'ACTH (Synacthen) Stimulation - 17-OH Progesterone (CAH)', 'ENDO-DYN', 'SER', 'SST', 72, [
        N('CAHST-0', '17-OH Progesterone baseline', 'ng/mL', 2, AR($dyn)), N('CAHST-60', '17-OH Progesterone 60 min', 'ng/mL', 2, AR($dyn)),
        N('CAHST-C0', 'Cortisol baseline', 'ug/dL', 1, AR($dyn)), N('CAHST-C60', 'Cortisol 60 min', 'ug/dL', 1, AR($dyn)),
    ], ['alias' => ['Synacthen Stimulation of 17 OH Progesterone', 'ACTH Stimulation Test (for CAH)', 'CAH stimulation test'], 'out' => true, 'gap' => ['SSPG'], 'prep' => '250 ug tetracosactide with samples at 0 and 60 minutes; follicular phase in menstruating women.']),
    T('GHSTIM', 'Growth Hormone Stimulation Test (Timed GH)', 'ENDO-DYN', 'SER', 'SST', 48, array_merge(
        [X('GHST-AG', 'Provocative Agent (insulin / clonidine / glucagon / arginine / L-dopa)'), X('GHST-MON', 'Glucose / Cortisol Monitoring (insulin tolerance test: record glucose at every sample)')], $stim('GHST', [0, 30, 60, 90, 120], 'ng/mL', 2),
        [F('GHST-PK', 'Peak GH', 'ng/mL', 2, 'max([GHST-0],[GHST-30],[GHST-60],[GHST-90],[GHST-120])', ['A 0d- - - - -|Peak GH cut-off is assay-, protocol-, age- and BMI-specific: use the value established for this laboratory\'s assay'])]),
        ['alias' => ['Growth Hormone Stimulation', 'Growth Hormone Basal & Stimulation', 'GH stimulation test', 'GH provocation test'], 'fast' => true, 'out' => true, 'gap' => ['GHBS'], 'prep' => 'Fasting, rested, IV cannula; sex-steroid priming may be required in peripubertal children. The insulin tolerance test is hazardous (hypoglycaemia): a physician must be present throughout, with glucose monitoring and IV dextrose ready; contraindicated in seizures and ischaemic heart disease.']),
    T('GHSUPP', 'Growth Hormone Suppression Test (75 g Glucose, Timed GH)', 'ENDO-DYN', 'SER', 'SST', 48, array_merge(
        $stim('GHSU', [0, 30, 60, 90, 120], 'ng/mL', 2),
        [F('GHSU-NAD', 'Nadir GH', 'ng/mL', 2, 'min([GHSU-0],[GHSU-30],[GHSU-60],[GHSU-90],[GHSU-120])', ['A 18y- - - - -|Failure of GH to suppress below the assay-specific nadir (lower limits apply with ultrasensitive assays) supports acromegaly; diabetes, liver or renal disease and puberty can blunt suppression'])]),
        ['alias' => ['Growth Hormone Suppression', 'Growth Hormone Suppression Test (with Glucose Challenge)', 'GH suppression test', 'OGTT GH'], 'fast' => true, 'out' => true, 'gap' => ['GHSUP'], 'prep' => '75 g oral glucose after an overnight fast; GH sampled at 0, 30, 60, 90 and 120 minutes.']),
    T('INSTIME', 'Insulin - Timed (After 75 g Glucose: 0 / 60 / 120 / 180 min)', 'ENDO-DYN', 'SER', 'SST', 24, array_map(fn ($t) => N("INSTM-$t", "Insulin at $t min", 'uIU/mL', 1, AR($ins)), [0, 60, 120, 180]),
        ['alias' => ['Insulin after glucose load'], 'fast' => true, 'gap' => ['I1HA7G'], 'method' => 'CLIA / ECLIA', 'prep' => 'This order is the FULL four-point series; a single time point is drawn as part of it. Separate serum within 1 hour. Do not co-order with OGTT-INS (same insulin 0 / 60 / 120 min): OGTT-INS is the choice when glucose is also needed.']),
    T('INSRAND', 'Insulin (Random)', 'ENDO-PAN', 'SER', 'SST', 24, [N('INSRAND-V', 'Insulin', 'uIU/mL', 1, AR($ins))], ['alias' => ['Random insulin', 'Insulin random'], 'method' => 'CLIA / ECLIA', 'prep' => 'Interpret together with a simultaneous glucose; fasting reference ranges do not apply.']),
    T('CORTMN', 'Cortisol - Midnight (Serum)', 'ENDO-DYN', 'SER', 'SST', 24, [N('CORTMN', 'Cortisol (23:00-24:00)', 'ug/dL', 1, ['A 18y- - - - -|Sleeping sample: below about 1.8 ug/dL (50 nmol/L) argues against Cushing syndrome; awake sample cut-off is higher (about 7.5 ug/dL). Assay-dependent'])],
        ['alias' => ['Serum Cortisol Midnight', 'Midnight cortisol', 'Late night cortisol'], 'gap' => ['CORTMN'], 'prep' => $mgrp]),
    T('DSTLOW', 'Dexamethasone Suppression Test - Low Dose, 2-day (Liddle)', 'ENDO-DYN', 'SER', 'SST', 72, [
        N('DSTL-0', 'Cortisol baseline', 'ug/dL', 1, AR($dyn)), N('DSTL-48', 'Cortisol after 48 h (0.5 mg every 6 h)', 'ug/dL', 1, ['A 18y- - 1.8|Suppression below about 1.8 ug/dL (50 nmol/L) argues against Cushing syndrome; assay-dependent']),
    ], ['alias' => ['Low dose dexamethasone suppression test', '2 day dexamethasone suppression', 'Liddle test low dose'], 'prep' => 'Dexamethasone 0.5 mg every 6 hours for 48 hours; sample 6 hours after the last dose.']),
    T('DSTHIGH', 'Dexamethasone Suppression Test - High Dose (8 mg overnight)', 'ENDO-DYN', 'SER', 'SST', 48, [
        N('DSTH-0', 'Cortisol baseline (8 am)', 'ug/dL', 1, AR($dyn)), N('DSTH-1', 'Cortisol after 8 mg dexamethasone (8 am)', 'ug/dL', 1, AR($dyn)),
        F('DSTH-PCT', 'Cortisol Suppression', '%', 0, '([DSTH-0]-[DSTH-1])/[DSTH-0]*100', ['A 18y- - - - -|Interpretive only (not a reference range): suppression of roughly 50% or more is classically taken to favour a pituitary source of ACTH over ectopic ACTH; use the lab-verified criterion']),
    ], ['alias' => ['High dose dexamethasone suppression test', '8 mg dexamethasone test'], 'out' => false, 'prep' => '8 mg dexamethasone at 11 pm; baseline cortisol the previous morning and a second sample at 8 am. Meaningful only after ACTH-dependent Cushing syndrome has been established (plasma ACTH is not part of this test).']),
    // ---- reproductive / adrenal / calcium-pituitary
    ASY('ANDRO', 'Androstenedione', 'ENDO-REP', 'SER', 'SST', 72, 'ng/dL', 0, ['alias' => ['Serum Androstenedione', 'A4'], 'out' => true, 'gap' => ['ANDRO'], 'method' => 'LC-MS/MS or immunoassay (method-dependent ranges)']),
    ASY('DHT', 'Dihydrotestosterone (DHT)', 'ENDO-REP', 'SER', 'SST', 96, 'ng/dL', 0, ['alias' => ['Serum Dihydrotestosterone', 'DHT level'], 'out' => true, 'gap' => ['DHT'], 'method' => 'LC-MS/MS or immunoassay (method-dependent ranges)']),
    T('FAI', 'Free Androgen Index (FAI)', 'ENDO-REP', 'SER', 'SST', 24, [
        N('FAI-T', 'Total Testosterone', 'nmol/L', 2, []), N('FAI-S', 'SHBG', 'nmol/L', 1, []), F('FAI-R', 'Free Androgen Index', null, 1, '[FAI-T]/[FAI-S]*100', AR('Per lab-established range (assay-dependent); interpret with clinical features')),
    ], ['sex' => 'female', 'alias' => ['Free Androgen Index', 'FAI'], 'gap' => ['FAI'], 'prep' => 'Validated in women only. Total testosterone and SHBG must both be entered in nmol/L; if testosterone is reported in ng/dL multiply by 0.0347 to get nmol/L first. FAI is a dimensionless index (testosterone / SHBG x 100). Unreliable when SHBG is very low or very high.']),
    ASY('GASTRIN17', 'Gastrin-17 (Fasting)', 'ENDO-PAN', 'SER', 'SST', 72, 'pmol/L', 1, ['alias' => ['Serum Gastrin-17 (Fasting)', 'G-17'], 'out' => true, 'fast' => true, 'prep' => 'Overnight fast; proton-pump inhibitors alter the result.']),
    T('ADRR', 'Aldosterone / Renin Ratio (ARR)', 'ENDO-ADR', 'PLS', 'EDTA', 96, [
        N('ADRR-A', 'Aldosterone', 'ng/dL', 1, []), N('ADRR-R', 'Direct Renin Concentration', 'uIU/mL', 1, []), F('ADRR-X', 'Aldosterone / Renin Ratio', null, 2, '[ADRR-A]/[ADRR-R]', AR('Screening cut-off depends on the assay and units used; use the lab-established value')),
    ], ['alias' => ['Aldosterone / Renin Ratio', 'ARR', 'Aldosterone renin ratio'], 'out' => true, 'gap' => ['ADRR'], 'prep' => 'Mid-morning, seated 5-15 min, unrestricted salt, potassium corrected. Keep the sample at ROOM TEMPERATURE: do NOT chill (cold activates prorenin and falsely raises renin); separate and freeze plasma promptly. Mineralocorticoid-receptor antagonists and diuretics are withdrawn 4-6 weeks beforehand; other antihypertensives interfere (follow the screening protocol). Plasma renin activity (ng/mL/h) and direct renin concentration (uIU/mL or mU/L) are NOT interchangeable and the ratio cut-off differs by assay and unit.']),
    // ---- catecholamine / mediator send-outs
    SOT('ADRENAL', 'Adrenaline (Epinephrine), Plasma', 'ENDO-ADR', 'PLS', 'EDTA', 168, ['alias' => ['Adrenaline', 'Epinephrine'], 'gap' => ['ADRENALI'], 'prep' => 'Supine for 20-30 min, cannula in place; EDTA plasma on ice, separate and freeze.']),
    SOT('NORADREN', 'Noradrenaline (Norepinephrine), Plasma', 'ENDO-ADR', 'PLS', 'EDTA', 168, ['alias' => ['Nor-Adrenaline', 'Noradrenaline', 'Norepinephrine'], 'gap' => ['NORADR'], 'prep' => 'Supine for 20-30 min, cannula in place; EDTA plasma on ice, separate and freeze.']),
    SOT('DOPAMINE', 'Dopamine, Plasma', 'ENDO-ADR', 'PLS', 'EDTA', 168, ['alias' => ['Dopamine'], 'gap' => ['DOPAMINE'], 'prep' => 'Supine for 20-30 min; EDTA plasma on ice, separate and freeze.']),
    SOT('HISTAMINE', 'Histamine', 'ENDO-ADR', 'PLS', 'EDTA', 168, ['alias' => ['Histamine level'], 'gap' => ['HISTAMIN'], 'prep' => 'Mast-cell activation work-up; EDTA plasma on ice, frozen immediately.']),
    SOT('LTE4', 'Leukotriene E4 (Urinary, LTE4)', 'ENDO-ADR', 'URN', 'URC', 336, ['alias' => ['Leukotriene E4', 'Urinary LTE4'], 'gap' => ['TLTE4'], 'prep' => 'Random or timed urine, frozen; mast-cell activation work-up.']),
    SOT('NMHIST', 'N-Methylhistamine (Urinary)', 'ENDO-ADR', 'URN', 'URC', 336, ['alias' => ['N-Methylhistamine', 'NMH'], 'gap' => ['NMH24'], 'prep' => '24-hour or random urine, frozen; mast-cell activation work-up.']),
    SOT('PGD2M', '2,3-Dinor-11beta-Prostaglandin F2-alpha (Urinary PGD2 Metabolite)', 'ENDO-ADR', 'URN', 'URC', 336, ['alias' => ['2,3-Dinor 11B-Prostagladin F2', '23BPT', 'Urinary PGD2 metabolite'], 'gap' => ['23BPT'], 'prep' => 'Random urine, frozen; mast-cell activation work-up.']),
    SOT('SEROTONIN', 'Serotonin (Blood / Serum)', 'ENDO-ADR', 'SER', 'SST', 168, ['alias' => ['Serotonin'], 'gap' => ['SEROTONI'], 'prep' => 'Overnight fast, avoid serotonin-rich foods and interfering drugs for 3 days; serum frozen.']),
    SOT('IODUSPOT', 'Iodine (Spot Urine)', 'ENDO-THY', 'URN', 'URC', 168, ['alias' => ['Iodine (Sport Urine)', 'Urinary iodine', 'Urine iodine'], 'gap' => ['IODSPO'], 'prep' => 'Spot urine in an iodine-free container; avoid iodinated contrast within 4 weeks.']),
];
