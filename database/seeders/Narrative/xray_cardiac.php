<?php

require_once __DIR__.'/helpers.php';

// X-ray, ECG and echo templates. Conservative "normal" defaults; the radiologist / cardiologist edits only what differs.
$clin = tsec('indication', 'Clinical Indication / History');
$comp = tsec('comparison', 'Comparison', 'No previous study available for comparison.');
$xrRec = 'Clinical correlation. Further imaging or follow-up as advised by the referring physician.';
$side = ['Right', 'Left', 'Both', 'Not applicable'];

return [
    ttpl('XR-CHEST', 'X-Ray Chest (PA)', 'xray', [
        $clin,
        tsec('technique', 'Technique / Projection', 'Frontal (PA) projection.'),
        tsec('lungs', 'Lung Fields', 'Both lung fields are clear. No consolidation, mass, nodule or effusion.'),
        tsec('pleura', 'Pleura / Costophrenic Angles', 'Costophrenic angles are sharp. No pneumothorax.'),
        tsec('heart', 'Heart / Cardiothoracic Ratio', 'Heart size is within normal limits.'),
        tsec('mediastinum', 'Mediastinum / Hila', 'Mediastinum is central. Hila are normal in size and position.'),
        tsec('diaphragm', 'Diaphragm', 'Both hemidiaphragms are normal in position and contour.'),
        tsec('bones', 'Bones / Soft Tissues', 'The visualised bony thorax and soft tissues appear normal.'),
        $comp,
    ], ['tests' => ['XR-CHEST'], 'impression' => 'No acute cardiopulmonary abnormality on this radiograph.', 'recommendation' => $xrRec]),

    ttpl('XR-SPINE', 'X-Ray Spine (Cervical / Thoracic / Lumbosacral)', 'xray', [
        $clin,
        tsel('region', 'Region Examined', ['Cervical spine', 'Thoracic spine', 'Lumbosacral spine'], null, true),
        tsec('views', 'Views', 'AP and lateral views.'),
        tsec('alignment', 'Alignment', 'Normal vertebral alignment. Normal lordosis/kyphosis for the region.'),
        tsec('vertebrae', 'Vertebral Bodies', 'Vertebral body heights are maintained. No fracture or destructive lesion.'),
        tsec('discs', 'Disc Spaces / Facet Joints', 'Disc spaces are preserved. No significant degenerative change.'),
        tsec('soft', 'Paravertebral Soft Tissues', 'Normal.'),
        $comp,
    ], ['tests' => ['XR-CSPINE', 'XR-TSPINE', 'XR-LSPINE'], 'impression' => 'No acute bony abnormality of the examined spine on this radiograph.', 'recommendation' => $xrRec,
        'desc' => 'One template for all spine regions: choose the region first. Plain films do not assess discs, cord or nerve roots.']),

    ttpl('XR-LIMB', 'X-Ray Limb (Upper / Lower)', 'xray', [
        $clin,
        tsel('region', 'Region Examined', ['Shoulder', 'Humerus / Arm', 'Elbow', 'Forearm', 'Wrist', 'Hand / Fingers', 'Hip', 'Femur / Thigh', 'Knee', 'Leg (Tibia / Fibula)', 'Ankle', 'Foot / Toes'], null, true),
        tsel('side', 'Side', $side, null, true),
        tsec('views', 'Views', 'AP and lateral views.'),
        tsec('bones', 'Bones', 'No fracture or dislocation. Normal bone density and cortical outline. No destructive lesion.'),
        tsec('joints', 'Joints', 'Joint spaces are preserved with normal alignment.'),
        tsec('soft', 'Soft Tissues', 'No soft tissue swelling or radio-opaque foreign body.'),
        $comp,
    ], ['tests' => ['XR-UL', 'XR-LL'], 'impression' => 'No acute bony or joint abnormality on this radiograph.', 'recommendation' => $xrRec,
        'desc' => 'Upper and lower limb radiographs share one template: choose region and side first.']),

    ttpl('XR-ABD', 'X-Ray Abdomen / KUB', 'xray', [
        $clin,
        tsel('position', 'Position', ['Erect', 'Supine', 'Erect and supine'], null, true),
        tsec('gas', 'Bowel Gas Pattern', 'Normal non-obstructive bowel gas pattern. No dilated bowel loops or air-fluid levels.'),
        tsec('free_air', 'Free Air', 'No free intraperitoneal air seen.'),
        tsec('calcification', 'Calcifications / Opacities', 'No abnormal calcification or radio-opaque calculus along the urinary tract.'),
        tsec('organs', 'Soft Tissue Outlines', 'Psoas outlines and renal shadows (where visible) appear normal.'),
        tsec('bones', 'Visualised Bones', 'No obvious bony abnormality.'),
        $comp,
    ], ['tests' => ['XR-ABD', 'XR-KUB'], 'impression' => 'No acute abnormality on this plain abdominal radiograph.',
        'recommendation' => 'A normal plain film does not exclude renal or ureteric stones or other pathology; ultrasound or CT as advised by the referring physician.']),

    ttpl('XR-GEN', 'X-Ray - Other Region (Pelvis / Skull / Sinuses / Soft Tissue)', 'xray', [
        $clin,
        tsec('region', 'Region / Projection', null, true),
        tsec('bones', 'Bones', 'No fracture or destructive lesion in the visualised bones.'),
        tsec('joints', 'Joints / Alignment', 'Normal alignment. Joint spaces preserved.'),
        tsec('soft', 'Soft Tissues / Air-Filled Spaces', 'No abnormality seen.'),
        $comp,
    ], ['tests' => ['XR-PELVIS', 'XR-OTHER'], 'impression' => 'No acute abnormality on this radiograph.', 'recommendation' => $xrRec,
        'desc' => 'Generic skeletal / soft-tissue radiograph. Name the region and projection in the first section.']),

    ttpl('ECG-12', 'Electrocardiogram (ECG, 12-Lead)', 'ecg', [
        tsec('indication', 'Clinical Indication / Symptoms'),
        tsel('rhythm', 'Rhythm', ['Sinus rhythm', 'Sinus bradycardia', 'Sinus tachycardia', 'Sinus arrhythmia', 'Atrial fibrillation', 'Atrial flutter', 'Supraventricular tachycardia', 'Junctional rhythm', 'Ventricular tachycardia', 'Ventricular fibrillation', 'Paced rhythm', 'Asystole / no electrical activity', 'Other (describe in the comment)'], null, true),
        tmeas('rate', 'Heart Rate', 'bpm', true),
        tsel('axis', 'QRS Axis', ['Normal axis', 'Left axis deviation', 'Right axis deviation', 'Extreme axis deviation', 'Indeterminate'], null, true),
        tmeas('pr', 'PR Interval', 'ms', true),
        tmeas('qrs', 'QRS Duration', 'ms', true),
        tmeas('qt', 'QT Interval', 'ms'),
        tmeas('qtc', 'Corrected QT (QTc)', 'ms', true),
        tsec('p_wave', 'P Waves', 'Normal morphology.'),
        tsec('conduction', 'Conduction (AV Block / Bundle Branch Block)', 'Normal AV and intraventricular conduction.'),
        tsec('qrs_morph', 'QRS Morphology / Hypertrophy / Q Waves', 'Normal QRS morphology. No criteria for chamber hypertrophy. No pathological Q waves.'),
        tsel('st_t', 'ST Segment / T Waves', ['No significant ST-segment or T-wave abnormality', 'ST-segment elevation (describe leads)', 'ST-segment depression (describe leads)', 'T-wave inversion (describe leads)', 'Non-specific ST-T changes', 'Other (describe in the comment)'], null, true),
        tsec('st_t_detail', 'ST-T / Ischaemia Details (leads, territory)'),
        tsec('comparison', 'Comparison', 'No previous tracing available for comparison.'),
    ], ['tests' => ['ECG'], 'impression' => null,
        'recommendation' => 'Clinical correlation. Any chest pain or symptoms should be assessed by a physician regardless of a normal tracing.',
        'desc' => 'Rhythm, rate, axis, PR, QRS, QTc and ST-T are required with NO defaults and the impression is written by the reporter (no normal impression is offered). Critical-call findings: ST-elevation / acute MI pattern, complete heart block, ventricular tachycardia or fibrillation, asystole, QTc above 500 ms (tick Critical finding and log the call). Computer-measured intervals should be confirmed by the reporter; interval limits depend on age, sex and rate and are not seeded.']),

    ttpl('ECHO-TTE', 'Echocardiography (Transthoracic, 2D / Doppler)', 'echo', [
        tsec('indication', 'Clinical Indication'),
        tmeas('lvidd', 'LV Internal Diameter (Diastole)', 'mm'),
        tmeas('lvids', 'LV Internal Diameter (Systole)', 'mm'),
        tmeas('ivs', 'Interventricular Septum (Diastole)', 'mm'),
        tmeas('pw', 'LV Posterior Wall (Diastole)', 'mm'),
        tmeas('la', 'Left Atrium Diameter', 'mm'),
        tmeas('ao', 'Aortic Root Diameter', 'mm'),
        tmeas('ef', 'LV Ejection Fraction', '%'),
        tsec('lv', 'Left Ventricle', 'Normal size with normal wall thickness. Normal global systolic function.'),
        tsec('rwma', 'Regional Wall Motion', 'No regional wall motion abnormality.'),
        tsec('diastolic', 'LV Diastolic Function', 'No significant diastolic dysfunction.'),
        tsec('rv', 'Right Ventricle', 'Normal size and systolic function.'),
        tsec('atria', 'Atria / Interatrial Septum', 'Normal atrial size. Interatrial septum appears intact.'),
        tsec('mitral', 'Mitral Valve', 'Normal structure and motion. No significant stenosis or regurgitation.'),
        tsec('aortic', 'Aortic Valve', 'Normal structure and opening. No significant stenosis or regurgitation.'),
        tsec('tricuspid', 'Tricuspid Valve', 'Normal. No significant regurgitation.'),
        tmeas('tr_velocity', 'Tricuspid Regurgitation Peak Velocity (if measurable)', 'm/s'),
        tsec('pulmonary', 'Pulmonary Valve / Pulmonary Artery / Estimated Pulmonary Pressure', 'Normal valve. No significant regurgitation.'),
        tsec('pericardium', 'Pericardium', 'No pericardial effusion.'),
        tsec('ivc', 'IVC', 'Normal calibre with normal respiratory variation.'),
        tsec('masses', 'Thrombus / Vegetation / Mass', 'None seen.'),
    ], ['tests' => ['ECHO'], 'impression' => 'Structurally normal heart with normal biventricular systolic function.',
        'recommendation' => 'Clinical correlation. Follow-up as advised by the cardiologist.',
        'desc' => 'Basic transthoracic study. Reference limits for chamber sizes depend on age, sex and body size and are not seeded.']),
];
