<?php

require_once __DIR__.'/helpers.php';

// Radiology & Imaging catalog tests (department RAD). The catalog had none. Created only if missing (by code); a lab's own edits are never overwritten.
// kind = imaging, linked to a narrative template by NarrativeTemplateSeeder. No price is seeded (reference prices need a source): set prices in the price list.
$us = 'Remove tight clothing over the area. ';

return [
    'categories' => ['RAD-US' => 'Ultrasound', 'RAD-DOP' => 'Doppler Studies', 'RAD-XR' => 'X-Ray (Radiography)', 'RAD-CARD' => 'Cardiac Diagnostics'],
    'tests' => [
        rtest('USG-ABD', 'Ultrasound Abdomen', 'RAD-US', 'imaging', 4, ['alias' => ['USG abdomen', 'US abdomen'], 'fast' => true, 'prep' => 'Fast for 6 hours (sips of water allowed). '.$us]),
        rtest('USG-ABDPEL', 'Ultrasound Abdomen & Pelvis', 'RAD-US', 'imaging', 4, ['alias' => ['USG abdomen pelvis', 'USG abd pelvis', 'Whole abdomen ultrasound'], 'fast' => true, 'prep' => 'Fast for 6 hours (sips of water allowed). Drink about 1 litre of water 1 hour before and do not pass urine until the scan is done.']),
        rtest('USG-HBS', 'Ultrasound Liver, Gallbladder & Biliary Tree', 'RAD-US', 'imaging', 4, ['alias' => ['USG liver', 'USG gallbladder', 'USG hepatobiliary'], 'fast' => true, 'prep' => 'Fast for 6 hours (sips of water allowed).']),
        rtest('USG-KUB', 'Ultrasound KUB (Kidneys, Ureters & Bladder)', 'RAD-US', 'imaging', 4, ['alias' => ['USG KUB', 'USG renal', 'USG kidneys', 'US KUB'], 'prep' => 'Drink about 1 litre of water 1 hour before and do not pass urine until the scan is done.']),
        rtest('USG-PELVIS-F', 'Ultrasound Pelvis - Female (Transabdominal)', 'RAD-US', 'imaging', 4, ['sex' => 'female', 'alias' => ['USG pelvis female', 'Pelvic ultrasound female'], 'prep' => 'Drink about 1 litre of water 1 hour before and do not pass urine until the scan is done.']),
        rtest('USG-PELVIS-M', 'Ultrasound Pelvis - Male (Bladder & Prostate)', 'RAD-US', 'imaging', 4, ['sex' => 'male', 'alias' => ['USG pelvis male', 'USG prostate', 'USG bladder'], 'prep' => 'Drink about 1 litre of water 1 hour before and do not pass urine until the scan is done.']),
        rtest('USG-TVS', 'Ultrasound Transvaginal (TVS)', 'RAD-US', 'imaging', 4, ['sex' => 'female', 'alias' => ['TVS', 'Transvaginal ultrasound', 'USG TVS'], 'prep' => 'Empty the bladder before the scan. Not usually performed in girls who have not been sexually active unless the doctor advises.']),
        rtest('USG-OB1', 'Obstetric Ultrasound - 1st Trimester (Dating / Viability)', 'RAD-US', 'imaging', 6, ['sex' => 'female', 'alias' => ['Early pregnancy scan', 'Dating scan', 'USG OB first trimester'], 'prep' => 'Drink about 1 litre of water 1 hour before for a transabdominal scan.']),
        rtest('USG-OB2', 'Obstetric Ultrasound - 2nd Trimester (Growth / Anomaly)', 'RAD-US', 'imaging', 6, ['sex' => 'female', 'alias' => ['Anomaly scan', 'Level II scan', 'USG OB second trimester'], 'prep' => 'No fasting. A full bladder is not required. Bring the previous scan reports and the date of the last menstrual period.']),
        rtest('USG-OB3', 'Obstetric Ultrasound - 3rd Trimester (Growth / Wellbeing)', 'RAD-US', 'imaging', 6, ['sex' => 'female', 'alias' => ['Growth scan', 'USG OB third trimester', 'Third trimester scan'], 'prep' => 'No fasting. Bring the previous scan reports and the antenatal card. Reduced fetal movements or bleeding: tell the sonographer at once.']),
        rtest('USG-THY', 'Ultrasound Thyroid / Neck', 'RAD-US', 'imaging', 4, ['alias' => ['USG thyroid', 'USG neck', 'Thyroid scan ultrasound']]),
        rtest('USG-BRE', 'Ultrasound Breast', 'RAD-US', 'imaging', 4, ['alias' => ['USG breast', 'Breast ultrasound', 'US breast']]),
        rtest('USG-SCR', 'Ultrasound Scrotum', 'RAD-US', 'imaging', 4, ['sex' => 'male', 'alias' => ['USG scrotum', 'USG testes', 'Scrotal ultrasound']]),
        rtest('DOP-VEN-LL', 'Doppler - Lower Limb Venous (DVT Screen)', 'RAD-DOP', 'imaging', 8, ['alias' => ['Venous Doppler', 'DVT doppler', 'Lower limb venous doppler']]),
        rtest('DOP-ART-LL', 'Doppler - Lower Limb Arterial', 'RAD-DOP', 'imaging', 8, ['alias' => ['Arterial Doppler', 'Lower limb arterial doppler', 'PAD doppler']]),
        rtest('DOP-CAR', 'Doppler - Carotid Arteries', 'RAD-DOP', 'imaging', 8, ['alias' => ['Carotid doppler', 'Carotid duplex']]),
        rtest('DOP-OB', 'Doppler - Obstetric (Umbilical / Fetal Vessels)', 'RAD-DOP', 'imaging', 8, ['sex' => 'female', 'alias' => ['Obstetric doppler', 'Umbilical artery doppler', 'Fetal doppler']]),
        rtest('XR-CHEST', 'X-Ray Chest (PA)', 'RAD-XR', 'imaging', 4, ['alias' => ['Chest X-ray', 'CXR', 'Chest xray', 'Chest PA']]),
        rtest('XR-CSPINE', 'X-Ray Cervical Spine', 'RAD-XR', 'imaging', 4, ['alias' => ['C-spine X-ray', 'Cervical spine xray']]),
        rtest('XR-TSPINE', 'X-Ray Thoracic (Dorsal) Spine', 'RAD-XR', 'imaging', 4, ['alias' => ['Dorsal spine X-ray', 'Thoracic spine xray']]),
        rtest('XR-LSPINE', 'X-Ray Lumbosacral Spine', 'RAD-XR', 'imaging', 4, ['alias' => ['LS spine X-ray', 'Lumbar spine xray', 'Lumbosacral spine xray'], 'prep' => 'Pregnancy screening: ask every woman of child-bearing age for LMP / possible pregnancy before the exposure (postpone or modify if pregnancy is possible).']),
        rtest('XR-UL', 'X-Ray Upper Limb (Shoulder / Arm / Elbow / Forearm / Wrist / Hand)', 'RAD-XR', 'imaging', 4, ['alias' => ['Upper limb X-ray', 'Hand X-ray', 'Wrist X-ray', 'Elbow X-ray', 'Shoulder X-ray']]),
        rtest('XR-LL', 'X-Ray Lower Limb (Hip / Thigh / Knee / Leg / Ankle / Foot)', 'RAD-XR', 'imaging', 4, ['alias' => ['Lower limb X-ray', 'Knee X-ray', 'Ankle X-ray', 'Foot X-ray', 'Hip X-ray']]),
        rtest('XR-ABD', 'X-Ray Abdomen (Erect / Supine)', 'RAD-XR', 'imaging', 4, ['alias' => ['Abdomen X-ray', 'Erect abdomen xray', 'Plain abdomen'], 'prep' => 'Pregnancy screening: ask every woman of child-bearing age for LMP / possible pregnancy before the exposure (postpone or modify if pregnancy is possible).']),
        rtest('XR-KUB', 'X-Ray KUB (Plain Film)', 'RAD-XR', 'imaging', 4, ['alias' => ['KUB X-ray', 'Plain KUB'], 'prep' => 'Pregnancy screening: ask every woman of child-bearing age for LMP / possible pregnancy before the exposure (postpone or modify if pregnancy is possible).']),
        rtest('XR-PELVIS', 'X-Ray Pelvis', 'RAD-XR', 'imaging', 4, ['alias' => ['Pelvis X-ray', 'Pelvis AP'], 'prep' => 'Pregnancy screening: ask every woman of child-bearing age for LMP / possible pregnancy before the exposure (postpone or modify if pregnancy is possible).']),
        rtest('XR-OTHER', 'X-Ray - Other Region (Skull / Sinuses / Soft Tissue Neck etc.)', 'RAD-XR', 'imaging', 4, ['alias' => ['Skull X-ray', 'PNS X-ray', 'Neck soft tissue X-ray', 'Other X-ray']]),
        rtest('ECG', 'Electrocardiogram (ECG, 12-Lead)', 'RAD-CARD', 'imaging', 1, ['alias' => ['EKG', '12 lead ECG', 'Resting ECG']]),
        rtest('ECHO', 'Echocardiography (Transthoracic, 2D / Doppler)', 'RAD-CARD', 'imaging', 8, ['alias' => ['Echo', '2D Echo', 'Transthoracic echo', 'TTE']]),
    ],
];
