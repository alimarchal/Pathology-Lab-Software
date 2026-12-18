<?php

require_once __DIR__.'/helpers.php';

$M = 'CLIA / ECLIA';
$TSH = ['A 0d-28d 1.0 39.0', 'A 28d-1y 1.7 9.1', 'A 1y-18y 0.7 6.4', 'A 18y- 0.4 4.2 0.01 50'];
$FT4 = ['A 0d-28d 0.9 2.2', 'A 28d-18y 0.8 1.8', 'A 18y- 0.8 1.8 0.3 6.0'];
$FT3 = ['A 0d-18y 2.0 5.2', 'A 18y- 2.3 4.2'];
$T3 = ['A 0d-18y 80 250', 'A 18y- 80 200'];
$T4 = ['A 0d-28d 8.2 19.9', 'A 28d-18y 5.9 16', 'A 18y- 5.1 14.1'];
// Female cycle: ranges up to 50 y are follicular phase; >= 50 y is a post-menopausal AGE PROXY (no cycle/condition column - see checklist).
$FSHF = ['M 18y- 1.5 12.4', 'F 18y-50y 3.5 12.5', 'F 50y- 25.8 134.8', 'A 0d-18y 0.3 11'];
$LHF = ['M 18y- 1.7 8.6', 'F 18y-50y 2.4 12.6', 'F 50y- 7.7 58.5', 'A 0d-18y 0.1 7'];
$E2F = ['M 18y- 11 44', 'F 18y-50y 30 160', 'F 50y- 0 138'];
$DHEAF = ['F 18y-30y 65 380', 'F 30y-40y 45 270', 'F 40y-50y 32 240', 'F 50y-60y 26 200', 'F 60y- 13 130'];
$DHEAM = ['M 18y-30y 108 640', 'M 30y-40y 120 520', 'M 40y-50y 95 530', 'M 50y-60y 70 310', 'M 60y- 42 290'];

return [
    // ---- Thyroid ----
    S('TSH', 'TSH (Thyroid Stimulating Hormone)', 'ENDO-THY', 'SER', 'SST', 6, 'uIU/mL', 2, $TSH, ['alias' => ['TSH', 'Thyroid stimulating hormone', 'Thyrotropin', 'Thyroid test'], 'method' => $M, 'prep' => 'Biotin supplements interfere; stop for 48 h. Pregnant women: do NOT use these adult limits - order TSH-T1 / TSH-T2 / TSH-T3 (trimester-specific).']),
    S('FT4', 'Free T4 (FT4)', 'ENDO-THY', 'SER', 'SST', 6, 'ng/dL', 2, $FT4, ['alias' => ['FT4', 'Free thyroxine'], 'method' => $M]),
    S('FT3', 'Free T3 (FT3)', 'ENDO-THY', 'SER', 'SST', 6, 'pg/mL', 2, $FT3, ['alias' => ['FT3', 'Free triiodothyronine'], 'method' => $M]),
    S('T3', 'Total T3', 'ENDO-THY', 'SER', 'SST', 6, 'ng/dL', 0, $T3, ['alias' => ['T3', 'Triiodothyronine'], 'method' => $M]),
    S('T4', 'Total T4', 'ENDO-THY', 'SER', 'SST', 6, 'ug/dL', 1, $T4, ['alias' => ['T4', 'Thyroxine'], 'method' => $M]),
    T('TFT', 'Thyroid Function Tests (T3, T4, TSH)', 'ENDO-THY', 'SER', 'SST', 6, [N('T3', 'Total T3', 'ng/dL', 0, $T3), N('T4', 'Total T4', 'ug/dL', 1, $T4), N('TSH', 'TSH', 'uIU/mL', 2, $TSH)], ['alias' => ['TFTs', 'Thyroid profile', 'T3 T4 TSH', 'Thyroid function test'], 'method' => $M]),
    T('TFT-FREE', 'Thyroid Profile (FT3, FT4, TSH)', 'ENDO-THY', 'SER', 'SST', 6, [N('FT3', 'Free T3', 'pg/mL', 2, $FT3), N('FT4', 'Free T4', 'ng/dL', 2, $FT4), N('TSH', 'TSH', 'uIU/mL', 2, $TSH)], ['alias' => ['Free thyroid profile', 'FT3 FT4 TSH'], 'method' => $M]),
    S('TSH-T1', 'TSH - Pregnancy 1st Trimester', 'ENDO-THY', 'SER', 'SST', 6, 'uIU/mL', 2, ['F 12y- 0.1 2.5'], ['sex' => 'female', 'alias' => ['TSH first trimester', 'TSH pregnancy T1'], 'method' => $M, 'prep' => 'ATA-style limits (upper limit 4.0 mIU/L if a local pregnancy range is unavailable); biotin interferes.']),
    S('TSH-T2', 'TSH - Pregnancy 2nd Trimester', 'ENDO-THY', 'SER', 'SST', 6, 'uIU/mL', 2, ['F 12y- 0.2 3.0'], ['sex' => 'female', 'alias' => ['TSH second trimester', 'TSH pregnancy T2'], 'method' => $M]),
    S('TSH-T3', 'TSH - Pregnancy 3rd Trimester', 'ENDO-THY', 'SER', 'SST', 6, 'uIU/mL', 2, ['F 12y- 0.3 3.0'], ['sex' => 'female', 'alias' => ['TSH third trimester', 'TSH pregnancy T3'], 'method' => $M]),
    S('THYROGLOB', 'Thyroglobulin', 'ENDO-THY', 'SER', 'SST', 48, 'ng/mL', 1, ['A 18y- 1.4 78'], ['alias' => ['Thyroglobulin level'], 'out' => true]),
    S('CALCITON', 'Calcitonin', 'ENDO-THY', 'SER', 'SST', 72, 'pg/mL', 1, ['M 18y- 0 8.4', 'F 18y- 0 5.0'], ['out' => true]),
    S('TRAB', 'TSH Receptor Antibody (TRAb)', 'ENDO-THY', 'SER', 'SST', 72, 'IU/L', 2, ['A 0d- 0 1.75'], ['out' => true, 'alias' => ['Graves antibody']]),

    // ---- Reproductive ----
    S('FSH', 'FSH (Follicle Stimulating Hormone)', 'ENDO-REP', 'SER', 'SST', 8, 'mIU/mL', 1, $FSHF, ['alias' => ['FSH', 'Follicular stimulating hormone'], 'method' => $M, 'prep' => 'Women: day 2-3 of menstrual cycle (follicular-phase range up to age 50; from age 50 the post-menopausal range is applied). Mid-cycle peak is not ranged.']),
    S('LH', 'LH (Luteinizing Hormone)', 'ENDO-REP', 'SER', 'SST', 8, 'mIU/mL', 1, $LHF, ['alias' => ['LH', 'Luteinising hormone'], 'method' => $M, 'prep' => 'Women: day 2-3 of cycle (follicular range up to age 50; post-menopausal range from age 50). Mid-cycle peak (about 14-96 mIU/mL) is not ranged.']),
    S('PRL', 'Prolactin', 'ENDO-REP', 'SER', 'SST', 8, 'ng/mL', 1, ['M 18y- 4.0 15.2', 'F 18y- 4.8 23.3', 'A 0d-18y 2 20'], ['alias' => ['Prolactin', 'PRL', 'Milk hormone'], 'method' => $M, 'prep' => 'Rest 30 min before sampling; avoid breast stimulation and stress. Morning sample.']),
    S('E2', 'Estradiol (E2)', 'ENDO-REP', 'SER', 'SST', 8, 'pg/mL', 0, $E2F, ['alias' => ['Estradiol', 'E2', 'Oestradiol'], 'method' => $M, 'prep' => 'Women: follicular range up to age 50, post-menopausal range from age 50; interpret with cycle day (mid-cycle peak about 100-400 pg/mL is not ranged).']),
    S('PROG', 'Progesterone', 'ENDO-REP', 'SER', 'SST', 8, 'ng/mL', 2, ['M 18y- 0.0 0.5', 'F 18y-50y 0.2 1.5', 'F 50y- 0.0 0.7'], ['alias' => ['Progesterone', 'P4'], 'method' => $M, 'prep' => 'Ranges are follicular phase (to age 50) and post-menopausal (from age 50). For ovulation confirmation order PROG-LUTEAL; in pregnancy order PROG-T1 / PROG-T2 / PROG-T3.']),
    S('PROG-LUTEAL', 'Progesterone - Mid-Luteal (Day 21) Ovulation Confirmation', 'ENDO-REP', 'SER', 'SST', 8, 'ng/mL', 2, ['F 12y- 10 -'], ['sex' => 'female', 'alias' => ['Day 21 progesterone', 'Progesterone day 21', 'Ovulation confirmation', 'Mid luteal progesterone'], 'method' => $M, 'prep' => 'Sample on day 21 of a 28-day cycle (7 days before the expected period). > 10 ng/mL = ovulatory; 3-10 equivocal (repeat); < 3 anovulatory.']),
    S('PROG-T1', 'Progesterone - Pregnancy 1st Trimester', 'ENDO-PREG', 'SER', 'SST', 8, 'ng/mL', 1, ['F 12y- 11 44'], ['sex' => 'female', 'method' => $M]),
    S('PROG-T2', 'Progesterone - Pregnancy 2nd Trimester', 'ENDO-PREG', 'SER', 'SST', 8, 'ng/mL', 1, ['F 12y- 25 83'], ['sex' => 'female', 'method' => $M]),
    S('PROG-T3', 'Progesterone - Pregnancy 3rd Trimester', 'ENDO-PREG', 'SER', 'SST', 8, 'ng/mL', 1, ['F 12y- 58 214'], ['sex' => 'female', 'method' => $M]),
    S('TESTO', 'Testosterone (Total)', 'ENDO-REP', 'SER', 'SST', 8, 'ng/dL', 0, ['M 18y- 240 830', 'F 18y- 8 60', 'A 1y-10y 0 20', 'M 10y-14y 0 300', 'M 14y-18y 100 1000', 'F 10y-18y 5 60'], ['alias' => ['Testosterone', 'Total testosterone'], 'method' => $M, 'prep' => 'Morning (8-10 am) sample.']),
    S('FTESTO', 'Free Testosterone', 'ENDO-REP', 'SER', 'SST', 72, 'pg/mL', 1, ['M 18y- 50 210', 'F 18y- 0.3 1.9'], ['out' => true, 'prep' => 'Free testosterone is method specific (equilibrium dialysis, calculated from total testosterone + SHBG + albumin, or analogue immunoassay; analogue immunoassays are unreliable at female levels). Interpret only against the range of the method used; morning sample.']),
    S('SHBG', 'SHBG', 'ENDO-REP', 'SER', 'SST', 48, 'nmol/L', 1, ['M 18y- 18 54', 'F 18y- 18 144'], ['out' => true]),
    S('DHEAS', 'DHEA-Sulphate (DHEA-S)', 'ENDO-REP', 'SER', 'SST', 24, 'ug/dL', 0, array_merge($DHEAM, $DHEAF), ['alias' => ['DHEAS', 'DHEA'], 'prep' => 'DHEA-S falls steadily with age - age-banded ranges applied.']),
    S('17OHP', '17-OH Progesterone', 'ENDO-REP', 'SER', 'SST', 72, 'ng/mL', 2, ['A 0d-28d 0 5.0', 'M 18y- 0.2 1.3', 'F 18y- 0.1 1.0'], ['out' => true, 'alias' => ['17 OHP', 'CAH screen']]),
    S('AMH', 'AMH (Anti-Mullerian Hormone)', 'ENDO-REP', 'SER', 'SST', 24, 'ng/mL', 2, ['F 12y-45y 1.0 3.5', 'M 18y- 0.7 19'], ['alias' => ['AMH', 'Ovarian reserve', 'Anti Mullerian hormone'], 'method' => $M, 'sex' => 'any']),
    T('FERTW', 'Female Fertility Profile (FSH, LH, Prolactin, E2, TSH)', 'ENDO-REP', 'SER', 'SST', 8, [
        N('FSH', 'FSH', 'mIU/mL', 1, ['F 12y-50y 3.5 12.5', 'F 50y- 25.8 134.8']), N('LH', 'LH', 'mIU/mL', 1, ['F 12y-50y 2.4 12.6', 'F 50y- 7.7 58.5']), N('PRL', 'Prolactin', 'ng/mL', 1, ['F 12y- 4.8 23.3']),
        N('E2', 'Estradiol', 'pg/mL', 0, ['F 12y-50y 30 160', 'F 50y- 0 138']), N('TSH', 'TSH', 'uIU/mL', 2, $TSH),
    ], ['sex' => 'female', 'alias' => ['Infertility profile female', 'Hormone profile female', 'Fertility hormones'], 'prep' => 'Day 2-3 of menstrual cycle.']),
    T('FERTM', 'Male Fertility Profile (FSH, LH, Testosterone, Prolactin)', 'ENDO-REP', 'SER', 'SST', 8, [
        N('FSH', 'FSH', 'mIU/mL', 1, ['M 18y- 1.5 12.4']), N('LH', 'LH', 'mIU/mL', 1, ['M 18y- 1.7 8.6']), N('TESTO', 'Testosterone', 'ng/dL', 0, ['M 18y- 240 830']), N('PRL', 'Prolactin', 'ng/mL', 1, ['M 18y- 4.0 15.2']),
    ], ['sex' => 'male', 'alias' => ['Infertility profile male', 'Hormone profile male']]),
    T('PCOS', 'PCOS Profile (FSH, LH, LH/FSH, Testosterone, Prolactin, TSH, DHEAS, Insulin)', 'ENDO-REP', 'SER', 'SST', 24, [
        N('FSH', 'FSH', 'mIU/mL', 1, ['F 12y-50y 3.5 12.5']), N('LH', 'LH', 'mIU/mL', 1, ['F 12y-50y 2.4 12.6']), F('LHFSH', 'LH / FSH Ratio', null, 2, '[LH]/[FSH]', ['F 12y-50y 0 2.0']),
        N('TESTO', 'Testosterone', 'ng/dL', 0, ['F 12y- 8 60']), N('PRL', 'Prolactin', 'ng/mL', 1, ['F 12y- 4.8 23.3']), N('TSH', 'TSH', 'uIU/mL', 2, $TSH),
        N('DHEAS', 'DHEA-S', 'ug/dL', 0, $DHEAF), N('INS', 'Insulin Fasting', 'uIU/mL', 1, ['A 18y- 2.6 24.9']),
    ], ['sex' => 'female', 'alias' => ['PCO profile', 'PCOD profile', 'Polycystic ovary hormones'], 'fast' => true, 'prep' => 'Day 2-3 of cycle, 8-hour fasting.']),
    S('INHB', 'Inhibin B', 'ENDO-REP', 'SER', 'SST', 96, 'pg/mL', 0, ['M 18y- 25 325'], ['out' => true]),

    // ---- Adrenal & pituitary ----
    T('CORT', 'Cortisol (Serum)', 'ENDO-ADR', 'SER', 'SST', 8, [
        N('CORTAM', 'Cortisol (Morning, 8 am)', 'ug/dL', 1, ['A 18y- 6.2 19.4 - -']), N('CORTPM', 'Cortisol (Evening, 4 pm)', 'ug/dL', 1, ['A 18y- 2.3 11.9']),
    ], ['alias' => ['Cortisol', 'Serum cortisol', 'Cortisol AM PM'], 'method' => $M, 'prep' => 'Record exact collection time; 8 am sample for AM, 4-5 pm for PM.']),
    S('CORT-AM', 'Cortisol Morning (8 am) only', 'ENDO-ADR', 'SER', 'SST', 8, 'ug/dL', 1, ['A 18y- 6.2 19.4'], ['alias' => ['Morning cortisol'], 'method' => $M]),
    T('DST', 'Dexamethasone Suppression Test (1 mg overnight)', 'ENDO-ADR', 'SER', 'SST', 24, [N('DSTC', 'Cortisol post 1 mg dexamethasone (8 am)', 'ug/dL', 1, ['A 18y- 0 1.8'])], ['alias' => ['DST', 'Overnight dex suppression'], 'prep' => '1 mg dexamethasone at 11 pm; sample at 8 am.']),
    S('ACTH', 'ACTH', 'ENDO-ADR', 'PLS', 'EDTA', 48, 'pg/mL', 1, ['A 18y- 7.2 63.3'], ['out' => true, 'prep' => 'EDTA plasma on ice, separate within 30 min and freeze.']),
    S('GH', 'Growth Hormone (GH)', 'ENDO-ADR', 'SER', 'SST', 24, 'ng/mL', 2, ['M 18y- 0 3', 'F 18y- 0 8', 'A 0d-18y 0 10'], ['alias' => ['HGH', 'GH', 'Somatotropin'], 'fast' => true, 'prep' => 'Fast overnight (10-12 hours, water allowed) and rest for 30 minutes before the sample; a single random GH is not diagnostic: dynamic (stimulation / suppression) testing follows the doctor\'s protocol.']),
    S('IGF1', 'IGF-1 (Somatomedin C)', 'ENDO-ADR', 'SER', 'SST', 72, 'ng/mL', 0, ['A 18y-40y 100 290', 'A 40y- 60 220'], ['out' => true]),
    S('ALDO', 'Aldosterone', 'ENDO-ADR', 'SER', 'SST', 72, 'ng/dL', 1, ['A 18y- 3 16'], ['out' => true]),
    S('RENIN', 'Renin (Plasma, Direct)', 'ENDO-ADR', 'PLS', 'EDTA', 72, 'uIU/mL', 1, ['A 18y- 4.4 46.1'], ['out' => true]),
    S('ADH', 'ADH (Vasopressin)', 'ENDO-ADR', 'PLS', 'EDTA', 96, 'pg/mL', 1, ['A 18y- 0 4.7'], ['out' => true]),
    // clinical review 2 S8: metanephrine and normetanephrine have different upper limits (assay-specific), so one combined range was invalid
    T('METAN', 'Plasma Metanephrines', 'ENDO-ADR', 'PLS', 'EDTA', 96, [N('METAN', 'Plasma Free Metanephrine', 'pg/mL', 0, ['A 18y- - - - -|Per assay (LC-MS/MS) / manufacturer insert; supine reference limits']), N('METAN-N', 'Plasma Free Normetanephrine', 'pg/mL', 0, ['A 18y- - - - -|Per assay (LC-MS/MS) / manufacturer insert; supine reference limits'])],
        ['out' => true, 'prep' => 'Supine for 20-30 min with a cannula in place, EDTA plasma separated and frozen; avoid interfering drugs and caffeine; seated sampling raises the upper limits.']),

    // ---- Pancreatic & calcium hormones ----
    S('INSF', 'Insulin (Fasting)', 'ENDO-PAN', 'SER', 'SST', 8, 'uIU/mL', 1, ['A 18y- 2.6 24.9'], ['fast' => true, 'alias' => ['Insulin', 'Fasting insulin', 'Serum insulin'], 'method' => $M, 'prep' => '8-12 hours fasting.']),
    S('PTH', 'Parathyroid Hormone (Intact PTH)', 'ENDO-PAN', 'SER', 'SST', 12, 'pg/mL', 1, ['A 18y- 15 65'], ['alias' => ['PTH', 'iPTH', 'Parathormone', 'Parathyroid'], 'method' => $M]),
    S('OSTEOC', 'Osteocalcin', 'ENDO-PAN', 'SER', 'SST', 96, 'ng/mL', 1, ['A 18y- 11 46'], ['out' => true]),
    S('CTX', 'Beta-CrossLaps (CTX)', 'ENDO-PAN', 'SER', 'SST', 96, 'ng/mL', 2, ['M 18y- 0.1 0.85', 'F 18y- 0.1 0.65'], ['out' => true, 'fast' => true, 'prep' => 'Morning sample (before 10:00) after an overnight fast of 8-12 hours: CTX is highest in the early morning and falls after food. Stop biotin supplements as advised by the laboratory.']),
    S('P1NP', 'P1NP', 'ENDO-PAN', 'SER', 'SST', 96, 'ng/mL', 1, ['M 18y- 20 76', 'F 18y- 15 69'], ['out' => true]),
    T('INSR', 'HOMA-IR (Fasting Glucose & Insulin)', 'ENDO-PAN', 'SER', 'SST', 24, [
        N('HG', 'Glucose Fasting', 'mg/dL', 0, ['A 0d- 70 100']), N('HI', 'Insulin Fasting', 'uIU/mL', 1, ['A 18y- 2.6 24.9']), F('HOMA', 'HOMA-IR', null, 2, '[HG]*[HI]/405', ['A 18y- 0 2.5']),
    ], ['fast' => true, 'alias' => ['HOMA', 'Insulin resistance'], 'prep' => 'Overnight fast of 8-12 hours (water allowed); glucose and insulin must come from the same fasting sample. No insulin or glucose-lowering drug before the sample unless the doctor advises.']),

    // ---- Pregnancy ----
    Q('UPT', 'Urine Pregnancy Test (UPT / hCG Card)', 'ENDO-PREG', 'URN', 'URC', 1, ['Negative', '!Positive'], 'Negative', ['sex' => 'female', 'alias' => ['UPT', 'Pregnancy test urine', 'Urine hCG', 'Pregnancy card'], 'method' => 'Immunochromatography']),
    S('BHCG', 'Beta-hCG Quantitative (Serum)', 'ENDO-PREG', 'SER', 'SST', 6, 'mIU/mL', 1, ['F 12y- 0 5.3', 'M 18y- 0 2.5'], ['alias' => ['Beta HCG', 'BHCG', 'Serum pregnancy test', 'hCG quantitative', 'Pregnancy test blood'], 'method' => $M, 'prep' => 'Non-pregnant cut-off shown (diagnostic threshold for pregnancy: >= 5.3 mIU/mL). Pregnancy: see gestational table (BHCG-PREG).']),
    T('BHCG-PREG', 'Beta-hCG Quantitative - Pregnancy Dating (Weeks from LMP)', 'ENDO-PREG', 'SER', 'SST', 6, [
        N('GA-WK', 'Gestational Age (weeks from LMP)', 'weeks', 0, []),
        N('BHCGP', 'Beta-hCG', 'mIU/mL', 1, ['F 12y- - - - -|3 wk 5-72; 4 wk 10-708; 5 wk 217-8245; 6 wk 152-32177; 7 wk 4059-153767; 8-12 wk 31366-149094 mIU/mL']),
    ], ['sex' => 'female', 'method' => $M, 'alias' => ['hCG pregnancy dating', 'Serial beta hCG', 'Ectopic pregnancy hCG'], 'prep' => 'No weekly hCG range is printed: gestational values vary widely between patients and between assays. Use the manufacturer insert; serial values 48 h apart on the SAME assay are used to follow early pregnancy / exclude ectopic pregnancy and GTD.']),
    T('DOUBLE', 'Double Marker (Dual Screen, 1st Trimester)', 'ENDO-PREG', 'SER', 'SST', 72, [N('PAPPA', 'PAPP-A', 'mIU/mL', 2, []), N('FBHCG', 'Free beta-hCG', 'ng/mL', 2, []), X('DRISK', 'Risk (T21 / T18)')], ['sex' => 'female', 'out' => true, 'alias' => ['Dual marker', 'First trimester screening'], 'prep' => 'Gestation 9-13 wk + 6 d with NT scan details; results reported as MoM/risk by software.']),
    T('TRIPLE', 'Triple / Quad Marker (2nd Trimester)', 'ENDO-PREG', 'SER', 'SST', 72, [N('AFP-M', 'AFP', 'ng/mL', 1, ['F 12y- - - - -|Interpret as MoM; normal 0.5-2.5 MoM']), N('HCG-M', 'hCG (total)', 'mIU/mL', 0, []), N('UE3-M', 'Unconjugated Estriol (uE3)', 'ng/mL', 2, []), N('INHA-M', 'Inhibin A', 'pg/mL', 0, []), X('TRISK', 'Risk (T21 / T18 / NTD)')], ['sex' => 'female', 'out' => true, 'alias' => ['Quad marker', 'Second trimester screen']]),
    T('AFPPREG', 'AFP (Maternal Serum, MoM)', 'ENDO-PREG', 'SER', 'SST', 24, [
        N('AFPPREG', 'AFP (Maternal Serum)', 'ng/mL', 1, ['F 12y- - - - -|Gestation-specific median; non-pregnant adult limit does not apply. Normal 0.5-2.5 MoM']),
        N('AFPMOM', 'AFP (MoM)', null, 2, ['F 12y- 0.5 2.5']),
    ], ['sex' => 'female', 'alias' => ['MSAFP'], 'prep' => 'Gestational age (ultrasound dating), maternal weight, diabetes status and ethnicity are needed to convert to MoM. Report as MoM; high values suggest NTD / abdominal wall defect, low values Down syndrome risk.']),

    // ---- Added after domain review (section E) ----
    S('EPO', 'Erythropoietin (EPO)', 'ENDO-ADR', 'SER', 'SST', 72, 'mIU/mL', 1, ['A 18y- 4.3 29'], ['out' => true, 'alias' => ['Erythropoietin', 'EPO level', 'Polycythaemia work-up']]),
    S('GASTRIN', 'Gastrin (Fasting)', 'ENDO-PAN', 'SER', 'SST', 72, 'pg/mL', 0, ['A 18y- 13 115'], ['out' => true, 'fast' => true, 'alias' => ['Serum gastrin', 'Fasting gastrin'], 'prep' => 'Overnight fast; stop PPIs / H2 blockers for 1-2 weeks if clinically safe (falsely high gastrin).']),
    S('GAD65', 'Anti-GAD65 Antibody (Type 1 Diabetes)', 'IMM-AUTO', 'SER', 'SST', 96, 'IU/mL', 1, ['A 0d- 0 5.0'], ['out' => true, 'alias' => ['GAD antibody', 'Anti GAD', 'GAD Ab', 'Glutamic acid decarboxylase antibody', 'Type 1 diabetes antibodies'], 'method' => 'ELISA / RIA']),
    S('IA2', 'Anti-IA-2 Antibody (Islet Antigen 2)', 'IMM-AUTO', 'SER', 'SST', 96, 'U/mL', 1, ['A 0d- 0 7.5'], ['out' => true, 'alias' => ['IA-2 antibody', 'Islet cell antibody IA2', 'Anti IA2'], 'method' => 'ELISA / RIA']),
];
