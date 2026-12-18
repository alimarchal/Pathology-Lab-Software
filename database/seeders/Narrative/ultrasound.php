<?php

require_once __DIR__.'/helpers.php';

// Ultrasound and Doppler templates. Defaults are conservative "normal" wording; measurements are left empty.
$clin = tsec('indication', 'Clinical Indication / History');
$noteLimit = 'Correlate clinically. Further imaging or follow-up as advised by the referring physician.';

$kidneys = fn () => [
    tsec('right_kidney', 'Right Kidney', 'Normal in size, shape and position. Normal cortical echogenicity with preserved corticomedullary differentiation. No calculus, hydronephrosis or focal lesion.'),
    tsec('left_kidney', 'Left Kidney', 'Normal in size, shape and position. Normal cortical echogenicity with preserved corticomedullary differentiation. No calculus, hydronephrosis or focal lesion.'),
    tmeas('rk_length', 'Right Kidney Length', 'cm'),
    tmeas('lk_length', 'Left Kidney Length', 'cm'),
];
$liverBiliary = fn () => [
    tsec('liver', 'Liver', 'Normal in size with smooth margins and normal echotexture. No focal lesion. Intrahepatic biliary radicles are not dilated. Portal vein appears normal in calibre.'),
    tmeas('liver_span', 'Liver Span (Mid-Clavicular Line)', 'cm'),
    tsec('gallbladder', 'Gallbladder', 'Normally distended with a thin wall. No calculus, sludge or pericholecystic fluid.'),
    tsec('cbd', 'Common Bile Duct', 'Not dilated. No intraluminal calculus seen in the visualised portion.'),
    tmeas('cbd_diameter', 'Common Bile Duct Diameter', 'mm'),
];
$spleenEtc = fn () => [
    tsec('pancreas', 'Pancreas', 'The visualised portions appear normal in size and echotexture. (Parts may be obscured by bowel gas.)'),
    tsec('spleen', 'Spleen', 'Normal in size and echotexture. No focal lesion.'),
    tmeas('spleen_length', 'Spleen Length', 'cm'),
];
$vessels = fn () => [
    tsec('vessels', 'Aorta / IVC / Retroperitoneum', 'The visualised abdominal aorta and inferior vena cava appear normal. No retroperitoneal lymphadenopathy seen in the visualised portions.'),
    tsec('fluid', 'Free Fluid', 'No free fluid in the abdomen or pelvis.'),
];
$bladder = fn () => [
    tsec('bladder', 'Urinary Bladder', 'Adequately distended with a smooth, thin wall. No calculus or mass.'),
    tmeas('pvr', 'Post-Void Residual Volume (if measured)', 'mL'),
];
$uterusOvaries = fn () => [
    tsec('uterus', 'Uterus', 'Normal in size, shape and position with homogeneous myometrial echotexture. No focal lesion.'),
    tsec('endometrium', 'Endometrium', 'Normal for the stated menstrual phase. No focal thickening or intracavitary collection.'),
    tmeas('endometrial_thickness', 'Endometrial Thickness', 'mm'),
    tsec('right_ovary', 'Right Ovary', 'Normal in size and echotexture. No cyst or mass.'),
    tsec('left_ovary', 'Left Ovary', 'Normal in size and echotexture. No cyst or mass.'),
    tsec('adnexa', 'Adnexa / Pouch of Douglas', 'No adnexal mass. No free fluid in the pouch of Douglas.'),
];

$numberOpts = ['Single', 'Twins', 'Triplets', 'Higher-order multiple'];
$cardiacOpts = ['Present', 'Absent', 'Not assessed'];
$chorionOpts = ['Not applicable (single)', 'Dichorionic diamniotic', 'Monochorionic diamniotic', 'Monochorionic monoamniotic', 'Trichorionic / other (describe)', 'Not determined'];
$liquorOpts = ['Normal', 'Reduced (oligohydramnios)', 'Increased (polyhydramnios)', 'Anhydramnios', 'Not assessed'];

$ob = fn (string $code, string $name, array $sections, array $o) => ttpl($code, $name, 'ultrasound', array_merge([
    tsec('indication', 'Clinical Indication / LMP / Gestational Age by Dates'),
], $sections), $o + ['recommendation' => 'Correlate with antenatal clinical findings. Follow-up as advised by the obstetrician.']);

return [
    ttpl('USG-ABD', 'Ultrasound Abdomen', 'ultrasound', array_merge([$clin], $liverBiliary(), $spleenEtc(), $kidneys(), $vessels()), [
        'tests' => ['USG-ABD'], 'impression' => 'No significant abnormality detected in the abdominal organs on this examination.', 'recommendation' => $noteLimit,
        'desc' => 'Upper/whole abdominal survey: liver, gallbladder, bile ducts, pancreas, spleen, kidneys, great vessels.']),

    ttpl('USG-ABDPEL', 'Ultrasound Abdomen & Pelvis', 'ultrasound', array_merge([$clin], $liverBiliary(), $spleenEtc(), $kidneys(), $bladder(), [
        tsec('uterus_prostate', 'Uterus & Ovaries (Female) / Prostate & Seminal Vesicles (Male)', 'Pelvic organs appear normal for age. No pelvic mass.'),
    ], $vessels()), [
        'tests' => ['USG-ABDPEL'], 'impression' => 'No significant abnormality detected in the abdomen and pelvis on this examination.', 'recommendation' => $noteLimit,
        'desc' => 'Combined abdomen and pelvis survey. Edit the pelvic organ line for the patient sex.']),

    ttpl('USG-HBS', 'Ultrasound Liver, Gallbladder & Biliary Tree', 'ultrasound', array_merge([$clin], $liverBiliary(), [
        tsec('portal_hepatic', 'Portal / Hepatic Veins', 'Portal vein and hepatic veins appear patent with normal calibre on grey-scale.'),
        tsec('fluid', 'Free Fluid', 'No free fluid.'),
    ]), ['tests' => ['USG-HBS'], 'impression' => 'Normal ultrasound of the liver, gallbladder and biliary tree.', 'recommendation' => $noteLimit]),

    ttpl('USG-KUB', 'Ultrasound KUB (Kidneys, Ureters & Bladder)', 'ultrasound', array_merge([$clin], $kidneys(), [
        tsec('ureters', 'Ureters', 'Not dilated in the visualised portions.'),
    ], $bladder(), [
        tsec('prostate', 'Prostate (Male Patients)', 'Normal in size with homogeneous echotexture.'),
        tmeas('prostate_volume', 'Prostate Volume (if measured)', 'mL'),
    ]), ['tests' => ['USG-KUB'], 'impression' => 'No sonographic evidence of renal or urinary bladder abnormality.', 'recommendation' => $noteLimit]),

    ttpl('USG-PELVIS-F', 'Ultrasound Pelvis - Female (Transabdominal)', 'ultrasound', array_merge([
        tsec('indication', 'Clinical Indication / LMP / Cycle Day'),
    ], $uterusOvaries(), [
        tsec('bladder', 'Urinary Bladder', 'Adequately distended with a smooth, thin wall. No calculus or mass.'),
    ]), ['tests' => ['USG-PELVIS-F'], 'impression' => 'Normal transabdominal pelvic ultrasound.', 'recommendation' => $noteLimit]),

    ttpl('USG-TVS', 'Ultrasound Transvaginal (TVS)', 'ultrasound', array_merge([
        tsec('indication', 'Clinical Indication / LMP / Cycle Day'),
    ], $uterusOvaries(), [
        tsec('cervix', 'Cervix', 'Normal in appearance. No focal lesion seen.'),
    ]), ['tests' => ['USG-TVS'], 'impression' => 'Normal transvaginal ultrasound examination of the pelvis.', 'recommendation' => $noteLimit]),

    ttpl('USG-PELVIS-M', 'Ultrasound Pelvis - Male (Bladder & Prostate)', 'ultrasound', array_merge([$clin], $bladder(), [
        tsec('prostate', 'Prostate', 'Normal in size with homogeneous echotexture. No focal lesion.'),
        tmeas('prostate_volume', 'Prostate Volume', 'mL'),
        tsec('seminal_vesicles', 'Seminal Vesicles', 'Normal in appearance.'),
        tsec('fluid', 'Free Fluid', 'No free pelvic fluid.'),
    ]), ['tests' => ['USG-PELVIS-M'], 'impression' => 'No significant abnormality of the urinary bladder or prostate on this examination.', 'recommendation' => $noteLimit]),

    $ob('USG-OB1', 'Obstetric Ultrasound - 1st Trimester (Dating / Viability)', [
        tsel('number', 'Number of Fetuses / Embryos', $numberOpts, null, true),
        tsel('presentation', 'Gestational Sac / Pregnancy Location', ['Intrauterine gestational sac seen', 'No intrauterine gestational sac seen (pregnancy of unknown location)', 'Extra-uterine / adnexal pregnancy suspected', 'Not assessed'], null, true),
        tsel('yolk_sac', 'Yolk Sac / Embryo', ['Yolk sac and embryo seen', 'Yolk sac seen, no embryo seen', 'Empty sac (no yolk sac or embryo)', 'Not assessed'], null, true),
        tmeas('crl', 'Crown-Rump Length (CRL)', 'mm'),
        tmeas('msd', 'Mean Sac Diameter (if no embryo seen)', 'mm'),
        tsel('cardiac', 'Fetal Cardiac Activity', $cardiacOpts, null, true),
        tmeas('fhr', 'Fetal Heart Rate', 'bpm'),
        tmeas('ga_us', 'Gestational Age by Ultrasound', 'weeks'),
        tmeas('edd_ga', 'Gestational Age by Dates', 'weeks'),
        tsel('chorionicity', 'Chorionicity / Amnionicity (multiple pregnancy only)', $chorionOpts),
        tsec('fetus_2', 'Additional Fetus / Embryo 2 (multiple pregnancy: sac, cardiac activity, CRL)'),
        tsec('fetus_3', 'Additional Fetus / Embryo 3 (higher-order multiple)'),
        tsec('uterus_adnexa', 'Uterus / Adnexa', 'No subchorionic collection seen. Both ovaries and adnexa appear unremarkable.'),
        tsec('fluid', 'Free Fluid', 'No free fluid in the pouch of Douglas.'),
    ], ['tests' => ['USG-OB1'], 'impression' => null,
        'desc' => 'Early pregnancy: location, viability, dating. Number of fetuses, sac location, yolk sac/embryo and cardiac activity are required choices with no default; the impression is written by the reporter. Absent cardiac activity or an extra-uterine pregnancy is a critical-call finding (tick Critical finding and log the call). Confirm viability criteria against the department protocol. Twins and triplets: pick the number, fill the additional fetus sections.']),

    $ob('USG-OB2', 'Obstetric Ultrasound - 2nd Trimester (Growth / Anomaly)', [
        tsel('number', 'Number of Fetuses', $numberOpts, null, true),
        tsec('presentation', 'Lie / Presentation / Position', null, true),
        tsel('cardiac', 'Fetal Cardiac Activity', $cardiacOpts, null, true),
        tmeas('fhr', 'Fetal Heart Rate', 'bpm', true),
        tsel('movements', 'Fetal Movements', ['Present', 'Reduced', 'Absent', 'Not assessed'], null),
        tmeas('bpd', 'Biparietal Diameter (BPD)', 'mm'),
        tmeas('hc', 'Head Circumference (HC)', 'mm'),
        tmeas('ac', 'Abdominal Circumference (AC)', 'mm'),
        tmeas('fl', 'Femur Length (FL)', 'mm'),
        tmeas('efw', 'Estimated Fetal Weight', 'g'),
        tmeas('ga_us', 'Gestational Age by Ultrasound', 'weeks'),
        tsel('chorionicity', 'Chorionicity / Amnionicity (multiple pregnancy only)', $chorionOpts),
        tsec('fetus_2', 'Fetus 2 (multiple pregnancy: position, cardiac activity, biometry, anatomy, fluid)'),
        tsec('fetus_3', 'Fetus 3 (higher-order multiple)'),
        tsec('head_brain', 'Fetal Head / Brain', 'The visualised intracranial structures appear normal.'),
        tsec('face_neck', 'Face / Neck / Spine', 'The visualised facial profile and spine appear normal.'),
        tsec('thorax_heart', 'Thorax / Heart', 'Four-chamber view appears normal. Lungs appear normal.'),
        tsec('abdomen', 'Abdomen / Kidneys / Bladder', 'Stomach bubble, kidneys and urinary bladder visualised and appear normal. Anterior abdominal wall appears intact.'),
        tsec('limbs', 'Limbs', 'The visualised long bones appear normal.'),
        tsec('placenta', 'Placenta (Site / Grade / Relation to Os)', null, true),
        tsel('liquor', 'Amniotic Fluid', $liquorOpts, null, true),
        tmeas('afi', 'Amniotic Fluid Index (AFI)', 'cm'),
        tmeas('dvp', 'Deepest Vertical Pocket (DVP)', 'cm'),
        tsec('cervix', 'Cervix (if assessed)', null),
        tsec('limits', 'Limitations', 'Anomaly assessment is limited by fetal position, maternal habitus and gestational age. This scan does not exclude all structural or chromosomal abnormalities.'),
    ], ['tests' => ['USG-OB2'], 'impression' => null,
        'desc' => 'Number of fetuses, presentation, cardiac activity, fetal heart rate, placenta and amniotic fluid are required choices with no default; the impression is written by the reporter. Absent cardiac activity (IUFD) is a critical-call finding.']),

    $ob('USG-OB3', 'Obstetric Ultrasound - 3rd Trimester (Growth / Wellbeing / BPP)', [
        tsel('number', 'Number of Fetuses', $numberOpts, null, true),
        tsec('presentation', 'Lie / Presentation / Position', null, true),
        tsel('cardiac', 'Fetal Cardiac Activity', $cardiacOpts, null, true),
        tmeas('fhr', 'Fetal Heart Rate', 'bpm', true),
        tsel('movements', 'Fetal Movements', ['Present', 'Reduced', 'Absent', 'Not assessed'], null),
        tmeas('bpd', 'Biparietal Diameter (BPD)', 'mm'),
        tmeas('hc', 'Head Circumference (HC)', 'mm'),
        tmeas('ac', 'Abdominal Circumference (AC)', 'mm'),
        tmeas('fl', 'Femur Length (FL)', 'mm'),
        tmeas('efw', 'Estimated Fetal Weight', 'g'),
        tmeas('ga_us', 'Gestational Age by Ultrasound', 'weeks'),
        tsel('chorionicity', 'Chorionicity / Amnionicity (multiple pregnancy only)', $chorionOpts),
        tsec('fetus_2', 'Fetus 2 (multiple pregnancy: presentation, cardiac activity, biometry, fluid, Doppler)'),
        tsec('fetus_3', 'Fetus 3 (higher-order multiple)'),
        tsec('placenta', 'Placenta (Site / Grade / Relation to Os)', null, true),
        tsec('retroplacental', 'Retroplacental Region', null),
        tmeas('afi', 'Amniotic Fluid Index (AFI)', 'cm', true),
        tsel('liquor', 'Amniotic Fluid', $liquorOpts, null, true),
        tsel('cord', 'Umbilical Cord (Vessels)', ['Three-vessel cord', 'Two-vessel cord (single umbilical artery)', 'Not assessed'], null),
        tsel('bpp_breathing', 'BPP: Fetal Breathing Movements', ['Present (2)', 'Absent (0)', 'Not assessed'], null),
        tsel('bpp_movement', 'BPP: Gross Body Movements', ['Present (2)', 'Absent (0)', 'Not assessed'], null),
        tsel('bpp_tone', 'BPP: Fetal Tone', ['Present (2)', 'Absent (0)', 'Not assessed'], null),
        tsel('bpp_fluid', 'BPP: Amniotic Fluid Volume', ['Adequate (2)', 'Inadequate (0)', 'Not assessed'], null),
        tmeas('bpp_score', 'BPP Total Score (if profile performed)', 'of 8'),
        tsec('cervix', 'Cervix (if assessed)', null),
    ], ['tests' => ['USG-OB3'], 'impression' => null,
        'desc' => 'Number of fetuses, presentation, cardiac activity, heart rate, placenta, AFI and fluid category are required with no default; the impression is written by the reporter. The BPP fields are optional (fill when a biophysical profile was requested). Absent cardiac activity (IUFD) is a critical-call finding.']),

    ttpl('USG-THY', 'Ultrasound Thyroid / Neck', 'ultrasound', [
        $clin,
        tsec('right_lobe', 'Right Lobe', 'Normal in size with homogeneous echotexture. No nodule or cyst.'),
        tsec('left_lobe', 'Left Lobe', 'Normal in size with homogeneous echotexture. No nodule or cyst.'),
        tsec('isthmus', 'Isthmus', 'Normal in thickness.'),
        tmeas('right_volume', 'Right Lobe Volume', 'mL'),
        tmeas('left_volume', 'Left Lobe Volume', 'mL'),
        tsec('vascularity', 'Vascularity', 'Normal on colour Doppler, if assessed.'),
        tsec('nodes', 'Cervical Lymph Nodes', 'No pathologically enlarged cervical lymph nodes seen.'),
    ], ['tests' => ['USG-THY'], 'impression' => 'Normal thyroid gland on ultrasound.', 'recommendation' => $noteLimit,
        'desc' => 'Describe any nodule (site, size, composition, echogenicity, margins, calcification) in the lobe section it belongs to.']),

    ttpl('USG-BRE', 'Ultrasound Breast', 'ultrasound', [
        tsec('indication', 'Clinical Indication / Site of Symptom'),
        tsec('right_breast', 'Right Breast', 'Normal fibroglandular tissue. No solid or cystic mass. No duct dilatation or architectural distortion.'),
        tsec('left_breast', 'Left Breast', 'Normal fibroglandular tissue. No solid or cystic mass. No duct dilatation or architectural distortion.'),
        tsec('skin_nipple', 'Skin / Nipple-Areolar Complex', 'Normal.'),
        tsec('axillae', 'Axillae', 'No pathologically enlarged axillary lymph nodes seen.'),
    ], ['tests' => ['USG-BRE'], 'impression' => 'No sonographic abnormality detected in either breast.',
        'recommendation' => 'Ultrasound does not exclude all breast pathology. Correlate with clinical examination; mammography or further assessment as advised by the referring physician.']),

    ttpl('USG-SCR', 'Ultrasound Scrotum', 'ultrasound', [
        $clin,
        tsec('right_testis', 'Right Testis', 'Normal in size, shape and homogeneous echotexture. No focal lesion. Normal vascularity on colour Doppler.'),
        tsec('left_testis', 'Left Testis', 'Normal in size, shape and homogeneous echotexture. No focal lesion. Normal vascularity on colour Doppler.'),
        tmeas('right_volume', 'Right Testicular Volume', 'mL'),
        tmeas('left_volume', 'Left Testicular Volume', 'mL'),
        tsec('epididymis', 'Epididymides', 'Normal in size and echotexture bilaterally.'),
        tsec('varicocele', 'Varicocele', 'No varicocele seen.'),
        tsec('hydrocele', 'Hydrocele / Scrotal Wall', 'No hydrocele. Scrotal wall thickness normal.'),
    ], ['tests' => ['USG-SCR'], 'impression' => 'Normal scrotal ultrasound.', 'recommendation' => $noteLimit]),

    ttpl('DOP-VEN-LL', 'Doppler - Lower Limb Venous', 'doppler', [
        tsec('indication', 'Clinical Indication / Side'),
        tsec('common_femoral', 'Common Femoral Vein', 'Compressible with normal phasic flow and normal augmentation. No intraluminal thrombus.'),
        tsec('femoral_popliteal', 'Femoral / Popliteal Veins', 'Compressible with normal flow. No intraluminal thrombus.'),
        tsec('calf_veins', 'Calf Veins (Visualised)', 'No evidence of thrombus in the visualised calf veins.'),
        tsec('saphenous', 'Great Saphenous Vein / Saphenofemoral Junction', 'Patent. No reflux assessed unless stated.'),
        tsec('soft_tissue', 'Soft Tissue', 'No collection or mass.'),
    ], ['tests' => ['DOP-VEN-LL'], 'impression' => null, // data audit: no canned normal impression for vascular / cardiac studies (the reporter writes it)
        'recommendation' => 'If clinical suspicion of thrombosis persists, repeat examination or further imaging as advised by the referring physician.']),

    ttpl('DOP-ART-LL', 'Doppler - Lower Limb Arterial', 'doppler', [
        tsec('indication', 'Clinical Indication / Side'),
        tsec('femoral', 'Common / Superficial Femoral Arteries', 'Normal triphasic waveform. No haemodynamically significant stenosis.'),
        tsec('popliteal', 'Popliteal Artery', 'Normal triphasic waveform. No significant stenosis.'),
        tsec('distal', 'Tibial / Pedal Arteries (Visualised)', 'Patent with normal flow in the visualised segments.'),
        tsec('wall', 'Arterial Wall', 'No significant plaque or calcification seen.'),
    ], ['tests' => ['DOP-ART-LL'], 'impression' => null, 'recommendation' => $noteLimit]),

    ttpl('DOP-CAR', 'Doppler - Carotid Arteries', 'doppler', [
        tsec('indication', 'Clinical Indication'),
        tsec('right_cca', 'Right Common / Internal / External Carotid', 'Normal calibre and flow. No plaque or haemodynamically significant stenosis.'),
        tsec('left_cca', 'Left Common / Internal / External Carotid', 'Normal calibre and flow. No plaque or haemodynamically significant stenosis.'),
        tmeas('right_imt', 'Right Intima-Media Thickness', 'mm'),
        tmeas('left_imt', 'Left Intima-Media Thickness', 'mm'),
        tsel('right_stenosis', 'Right Internal Carotid Stenosis (Grade)', ['No stenosis', 'Less than 50 %', '50 - 69 %', '70 % or more (short of near-occlusion)', 'Near-occlusion', 'Occluded'], null),
        tsel('left_stenosis', 'Left Internal Carotid Stenosis (Grade)', ['No stenosis', 'Less than 50 %', '50 - 69 %', '70 % or more (short of near-occlusion)', 'Near-occlusion', 'Occluded'], null),
        tsec('vertebral', 'Vertebral Arteries', 'Antegrade flow bilaterally.'),
    ], ['tests' => ['DOP-CAR'], 'impression' => null, 'recommendation' => $noteLimit]),

    ttpl('DOP-OB', 'Doppler - Obstetric (Umbilical / Fetal Vessels)', 'doppler', [
        tsec('indication', 'Clinical Indication / Gestational Age'),
        tsel('cardiac', 'Fetal Cardiac Activity', $cardiacOpts, null, true),
        tmeas('ua_pi', 'Umbilical Artery Pulsatility Index', '', true),
        tsel('ua_flow', 'Umbilical Artery End-Diastolic Flow', ['Forward end-diastolic flow present', 'Absent end-diastolic flow (AEDF)', 'Reversed end-diastolic flow (REDF)', 'Not assessed'], null, true),
        tmeas('mca_pi', 'Middle Cerebral Artery Pulsatility Index (if assessed)', ''),
        tsec('uterine', 'Uterine Arteries (if assessed)', null),
        tsel('liquor', 'Amniotic Fluid', $liquorOpts, null),
    ], ['tests' => ['DOP-OB'], 'impression' => null,
        'recommendation' => 'Follow-up as advised by the obstetrician. Interpret indices against gestational-age reference values.',
        'desc' => 'Umbilical artery flow pattern, PI and cardiac activity are required choices with no default. Absent or reversed end-diastolic flow and absent cardiac activity are critical-call findings (tick Critical finding and log the call).']),
];
