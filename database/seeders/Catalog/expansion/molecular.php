<?php

require_once __DIR__.'/_dsl.php';

$PCR = 'Real-time PCR';
$consent = 'Written informed consent and a clinical / family history are required; results are issued by the referral laboratory.';
/** genetic / molecular send-out with a free-text report */
$gen = fn (string $code, string $name, array $alias, array $gap, array $o = []) => SOT($code, $name, 'MOL-GEN', $o['sample'] ?? 'WB', $o['cont'] ?? 'EDTA', 672, $o + ['alias' => $alias, 'gap' => $gap, 'prep' => $consent]);
$ONCPREP = 'Molecular tests: peripheral blood or bone marrow in EDTA (liquid biopsy: cell-free DNA tube); tissue as formalin-fixed paraffin block. State the diagnosis and the specimen type.';
$FISHPREP = 'FISH / cytogenetic tests: sodium-heparin (green) bone marrow or blood, room temperature, never refrigerated or frozen; process within 24 hours. Fixed tissue FISH: formalin-fixed paraffin block. State the diagnosis.';
$GERMPREP = 'GERMLINE (inherited) panel: EDTA blood (or saliva) from the patient, NOT tumour tissue. Pre-test genetic counselling and written informed consent are required (hereditary implications for relatives); results are issued by the referral laboratory with a counselling recommendation.';
$onc = fn (string $code, string $name, array $alias, array $gap, string $sample = 'WB', string $cont = 'EDTA', array $o = []) => SOT($code, $name, 'MOL-ONC', $sample, $cont, $o['tat'] ?? 336, $o + ['alias' => $alias, 'gap' => $gap, 'prep' => $cont === 'HEP' ? $FISHPREP : $ONCPREP]);
$nipt = fn (string $code, string $name, array $alias, array $gap, array $o = []) => SOT($code, $name, 'MOL-NIPT', $o['sample'] ?? 'PLS', $o['cont'] ?? 'CFD', 336, $o + ['alias' => $alias, 'gap' => $gap, 'prep' => 'Maternal blood in a cell-free DNA stabiliser tube from 10 weeks of gestation; gestational age, ultrasound findings and fetal number required. Screening test only: abnormal results need diagnostic confirmation; vanishing twin, maternal malignancy, transplant or transfusion can cause false results.']);
/** viral PCR send-out: detection plus optional quantitation (no number written: ranges follow the assay) */
$vq = fn (string $code, string $name, array $alias, array $gap, string $sample, string $cont, string $unit, array $o = []) => T($code, $name, 'MOL-VIR', $sample, $cont, 120, [
    O($code.'-R', 'Result', ['Not detected', '!Detected', '!Below limit of quantification'], 'Not detected'), N($code.'-V', 'Viral Load', $unit, 0, AR('Per assay: report the limit of detection / quantification of the method used')), X($code.'-C', 'Comment'),
], $o + ['out' => true, 'alias' => $alias, 'gap' => $gap, 'method' => $PCR]);
$vd = fn (string $code, string $name, array $alias, array $gap, string $sample = 'PLS', string $cont = 'EDTA', array $o = []) => SOD($code, $name, 'MOL-VIR', $sample, $cont, $o['tat'] ?? 120, $o + ['alias' => $alias, 'gap' => $gap, 'method' => $PCR]);
$vt = fn (string $code, string $name, array $alias, array $gap, string $sample = 'PLS', string $cont = 'EDTA', array $o = []) => SOT($code, $name, 'MOL-VIR', $sample, $cont, 120, $o + ['alias' => $alias, 'gap' => $gap, 'method' => $PCR]);
$panel = fn (string $code, string $name, array $alias, array $gap, string $sample, string $cont, string $prep) => SOT($code, $name, 'MOL-VIR', $sample, $cont, 24, ['alias' => $alias, 'gap' => $gap, 'method' => 'Multiplex PCR (syndromic panel)', 'prep' => $prep]);

return [
    // ---- viral / syndromic PCR (HBV/HCV/HIV qualitative vs quantitative are explicit: see HBVQ/HBVQL, HCVQ/HCVQL, HIVQ/HIVQL)
    T('HIVQL', 'HIV-1 RNA PCR - Qualitative', 'MOL-VIR', 'PLS', 'EDTA', 96, [O('HIVQL-R', 'HIV-1 RNA', ['Not detected', '!Detected'], 'Not detected')],
        ['alias' => ['HIV RNA qualitative', 'HIV PCR qualitative'], 'out' => true, 'method' => $PCR.' (qualitative)', 'prep' => 'Qualitative detection only (window-period and blood-bank NAT); for treatment monitoring order the quantitative viral load (HIVQ).']),
    $vd('NATSCR', 'NAT Screening - HIV / HBV / HCV (Multiplex, Qualitative)', ['NAAT for Screening', 'Blood donor NAT', 'Triplex NAT'], ['NAASCR'], 'PLS', 'EDTA', ['prep' => 'Reports detected / not detected for the combined assay; a detected result needs discriminatory testing for each virus. Blood-donor NAT is a blood-bank service: do NOT add it to a recipient order (donor results never belong on the recipient report).']),
    $vq('HDVPCRQN', 'HDV RNA PCR - Quantitative (Viral Load)', ['HDV PCR (Viral Load / Quantitation)', 'Hepatitis D RNA quantitative'], ['HDVPCRQU'], 'PLS', 'EDTA', 'IU/mL'),
    $vd('HDVPCRQL', 'HDV RNA PCR - Qualitative', ['HDV PCR (Qualitative)', 'Hepatitis D RNA qualitative'], ['HDVPCRQU']),
    $vq('HEVPCRQN', 'HEV RNA PCR - Quantitative', ['HEV BY PCR (Quantitation)', 'Hepatitis E RNA'], ['HEVPCRQU'], 'PLS', 'EDTA', 'IU/mL', ['prep' => 'Plasma or stool; most useful in immunocompromised patients with chronic hepatitis E.']),
    $vt('HIVGRT', 'HIV-1 Genotypic Drug Resistance (Protease / RT / Integrase)', ['HIV1 Genotypic Drug Resistance', 'HIV resistance test'], ['HGDR'], 'PLS', 'EDTA', ['prep' => 'Needs a viral load above the assay threshold (usually above 500-1000 copies/mL) while on therapy. Result is a list of mutations and a resistance interpretation per drug (free text), not detected / not detected.']),
    $vq('HHV6Q', 'Human Herpesvirus 6 (HHV-6) DNA PCR', ['Human Herpes Virus-6 (HHV-6)', 'HHV6 PCR'], ['HHV-6'], 'PLS', 'EDTA', 'copies/mL'),
    $vq('JCVQ', 'JC Virus (John Cunningham) DNA PCR - Quantitative', ['JC Virus PCR', 'JCV PCR', 'PML PCR'], ['JVJCPQ'], 'PLS', 'EDTA', 'copies/mL', ['prep' => 'Plasma (EDTA); CSF is the diagnostic specimen for PML: order JCVQC.']),
    $vq('JCVQC', 'JC Virus (John Cunningham) DNA PCR - CSF (PML)', ['JC Virus PCR CSF', 'PML CSF PCR'], [], 'CSF', 'SCN', 'copies/mL', ['prep' => 'CSF in a sterile container: the diagnostic specimen for progressive multifocal leukoencephalopathy (plasma / urine PCR is JCVQ and is less informative).']),
    $vq('BKVQP', 'BK Polyomavirus DNA PCR - Quantitative (Plasma)', ['BK Polyomavirus (Quantitative)-Plasma', 'BK virus plasma'], ['BKPOLQUA'], 'PLS', 'EDTA', 'copies/mL', ['prep' => 'Transplant monitoring; plasma and urine results are not interchangeable.']),
    $vq('BKVQU', 'BK Polyomavirus DNA PCR - Quantitative (Urine)', ['BK Polyomavirus (Quantitative)-Urine', 'BK virus urine'], ['BKPOLQ2'], 'URN', 'URC', 'copies/mL'),
    // DENGENO (dengue genotyping, research use only) was removed: research assays must not be orderable for patients (clinical review 2, S45)
    $vd('MPOXPCR', 'Monkeypox (Mpox) Virus DNA PCR - Qualitative', ['Monkeypox DNA by PCR', 'Mpox PCR'], ['MDPQ'], 'SWB', 'VTM', ['prep' => 'Lesion swab (vesicle fluid or crust) in viral transport medium; notify per public-health rules; BSL-2+ handling.']),
    $vd('MRSAPCR', 'MRSA PCR (mecA / MREJ, Screening Swab)', ['MRSA PCR', 'MRSA screening PCR', 'Methicillin Resistant Staphylococcus Aureus PCR'], ['MPMRSA'], 'SWB', 'SWT'),
    $vd('NIPAHPCR', 'Nipah Virus RT-PCR', ['Nipah Virus', 'Nipah PCR'], ['NIPVIR'], 'SER', 'SST', ['tat' => 24, 'prep' => 'URGENT (24 h target to the national reference laboratory). High-containment pathogen: do not process in routine labs; phlebotomy with full PPE, triple packaging; notify the public-health authority at once. A detected result is a critical call (log the call).']),
    $vd('CCHFPCR', 'Crimean-Congo Haemorrhagic Fever (CCHF) Virus RT-PCR - Qualitative', ['Congo Virus (CCHF) PCR Qualitative', 'CCHF PCR', 'Congo fever PCR'], ['CCHF'], 'SER', 'SST', ['tat' => 24, 'prep' => 'URGENT (24 h target to the NIH reference laboratory): the result drives isolation and ribavirin decisions. High-containment pathogen (BSL-3 handling): phlebotomy with full PPE, double packaging; notify public health. A detected result is a critical call (log the call).']),
    $vd('TYPHPCR', 'Salmonella Typhi / Paratyphi PCR (Blood)', ['Typhoid PCR', 'Enteric fever PCR'], ['TYPPCRCU'], 'WB', 'EDTA', ['prep' => 'Blood culture (CS-BLOOD) remains the reference test; PCR may be positive after antibiotics.']),
    T('PNEUPANEL', 'Pneumonia Multiplex PCR Panel (Bacteria, Viruses and Resistance Markers)', 'MOL-VIR', 'SPT', 'SPC', 24, [X('PNP-R', 'Detected Organisms / Resistance Genes'), X('PNP-C', 'Comment')],
        ['alias' => ['BIOFIRE FILMARRAY Pneumonia Panel', 'Pneumonia PCR panel', 'Lower respiratory tract panel'], 'out' => true, 'method' => 'Multiplex PCR (syndromic panel)', 'prep' => 'Sputum or tracheal aspirate / BAL; wider than the viral respiratory panel (RESPPANEL).']),
    $panel('GIPANEL', 'Gastrointestinal Pathogen Multiplex PCR Panel', ['BioFire FilmArray GI Panel', 'GI PCR panel', 'Stool pathogen panel'], ['GI'], 'STL', 'STC', 'Fresh stool in Cary-Blair medium; bacteria, viruses and protozoa in one run.'),
    $panel('MEPANEL', 'Meningitis / Encephalitis Multiplex PCR Panel', ['Meningitis / Encephalitis Infectious Panel', 'ME panel', 'CSF PCR panel'], ['MEIP'], 'CSF', 'SCN', 'At least 200 uL CSF, no preservative; does not replace CSF culture, Gram stain or cell count.'),
    $panel('BCIDPANEL', 'Blood Culture Identification (BCID) Multiplex PCR Panel', ['Blood Culture Identification 2', 'BCID2', 'Positive blood culture PCR'], ['BICD2'], 'BLC', 'BCB', 'Aliquot from a flagged positive blood-culture bottle; reports organisms and resistance genes within about an hour.'),
    $panel('SEPSISPANEL', 'Septicaemia Pathogen Multiplex PCR Panel (Whole Blood)', ['Septicemia (Blood) Infectious Panel', 'Sepsis PCR panel'], ['SEPINFPA'], 'WB', 'EDTA', 'EDTA whole blood drawn before antibiotics where possible; negative result does not exclude sepsis (culture remains required).'),
    // ---- genetic testing (report-type results, no numeric range)
    $gen('FANCONI', 'Chromosomal Breakage Analysis (Fanconi Anaemia)', ['Chromosomal Breakage Analysis for Fanconi Anemia', 'DEB / MMC breakage test'], ['CBAFSA'], ['cont' => 'HEP', 'prep' => 'Sodium-heparin blood at room temperature; never refrigerate or freeze. '.$consent]),
    $gen('ALZGEN', 'Alzheimer Disease Genetic Risk Testing (APOE and Panel)', ['Alzheimer Disease Risk Genetics', 'APOE genotype'], ['ASDRG']),
    $gen('BWSGEN', 'Beckwith-Wiedemann Syndrome Genetic Testing', ['Beckwith-Wiedemann Syndrome', 'BWS methylation'], ['TURKEY']),
    $gen('HEMCARR', 'Carrier Identification - Haemophilia A and B (F8 / F9)', ['Carrier Identification for Factor VIII and Factor IX Deficiency', 'Haemophilia carrier test'], ['CIFVFI']),
    $gen('CFTRPAN', 'CFTR Gene Mutation Panel (Cystic Fibrosis)', ['CF Gene Mutation', 'Cystic fibrosis mutation panel'], ['CFMUT']),
    $gen('CFTRF508', 'CFTR F508del Mutation (Cystic Fibrosis, Single Variant)', ['CFTR F508del Mutation Detection for Cystic Fibrosis', 'F508del'], ['CFMDCF']),
    $gen('CHIMERISM', 'Chimerism Analysis (Post-Transplant, STR)', ['Chimerism Donor', 'Chimerism engraftment study'], ['CHIDON'], ['prep' => 'Pre-transplant donor and recipient samples are needed as baseline, then serial post-transplant samples. '.$consent]),
    $gen('CNVSEQ', 'Low-Pass Genome Sequencing for Chromosomal CNV (100K)', ['Chromosome Sequencing 100K', 'Chromosomal microdeletion sequencing', 'VISTA Chromosome Sequencing 100K'], ['CHRSEQ10', 'GENETE6']),
    $gen('LIFEGEN', 'Lifestyle and Wellness Genetics Panel', ['Circle Premium DNA test for LifeStyle Genetics', 'Nutrigenomics panel'], ['CPDLG']),
    $gen('WES', 'Whole Exome Sequencing (WES)', ['Clinical Whole Exome Sequencing', 'Whole Exome Sequencing', 'Exome'], ['CWES', 'HONGKUNG'], ['prep' => 'Trio (proband and both parents) analysis is more informative. '.$consent]),
    $gen('WGS', 'Whole Genome Sequencing (WGS)', ['Clinical Whole Genome Sequencing', 'Whole Genome Sequencing', 'Genome sequencing'], ['CWGS', 'HONGKO2']),
    $gen('DPYDGEN', 'DPYD Genotyping (Fluoropyrimidine Toxicity)', ['Dihyropyrimidine dehydrogenase (DPYD)', 'DPYD genotype', 'DPYD'], ['DPYD'], ['prep' => 'Test before starting 5-fluorouracil / capecitabine. '.$consent]),
    $gen('ALPHATHAL', 'Alpha-Thalassaemia DNA Mutation Analysis', ['DNA Mutation for Alpha Thalassaemia', 'Alpha thalassemia gene deletion', 'HBA1/HBA2 analysis'], ['DMATH']),
    $gen('CHDGEN', 'Early-Onset Coronary Heart Disease Genetic Risk Panel', ['Early Onset Coronary Heart Disease Risk', 'Familial hypercholesterolaemia gene panel'], ['EOCHDR']),
    $gen('FRDAGEN', 'Friedreich Ataxia (FXN GAA Repeat) Genetic Testing', ['Friedreich Ataxia Genetic Testing', 'FXN gene'], ['TURKEY2']),
    $gen('HFEGENSEQ', 'Hereditary Haemochromatosis Gene Panel (Sequencing)', ['Hemochromatosis Panel by Sanger Sequencing', 'HFE sequencing'], ['HEMPANSE']),
    $gen('HFECOMMON', 'HFE Common Mutations (C282Y / H63D)', ['HMD-HFE Common Mutation', 'HFE C282Y H63D'], ['HHCM']),
    $gen('HEMAGENE', 'Haemophilia A Genetic Testing (F8 Gene)', ['Hemophilia A Genetic Testing', 'F8 gene sequencing'], ['HEMAGEN']),
    $gen('F8INV22', 'Factor VIII Intron 22 Inversion', ['Inversion of Factor VIII Intron 22', 'F8 intron 22 inversion'], ['IFVI2']),
    $gen('KFMA', 'Known Familial Mutation Analysis (Targeted)', ['Known Familial Mutation', 'Cascade testing'], ['KFMA'], ['prep' => 'The causative variant and the index-case report must accompany the request. '.$consent]),
    $gen('PNDKFM', 'Prenatal Diagnosis of a Known Familial Mutation (CVS / Amniotic Fluid)', ['Prenatal Diagnosis of Known Familial Mutation by CVS', 'Prenatal genetic diagnosis'], ['PDKFMC'], ['sample' => 'AMN', 'cont' => 'SCN', 'prep' => 'Invasive prenatal sample (CVS / amniotic fluid) collected by an obstetrician with maternal blood for contamination exclusion. '.$consent]),
    $gen('MONOGEN', 'Monogenic Disorder Gene Panel (NGS)', ['Monogenic Disorder', 'Single gene disorder panel'], ['MONDIS']),
    $gen('PWSGEN', 'Prader-Willi / Angelman Syndrome Genetic Testing (15q11-q13 Methylation)', ['Prader-Willi Syndrome Genetic Testing', 'Angelman syndrome test'], ['TURKEY3']),
    $gen('RPE65GEN', 'RPE65 Gene Testing (Inherited Retinal Dystrophy)', ['RPE65 Gene testing', 'Retinal dystrophy gene'], ['RPE65']),
    $gen('SCAPANEL', 'Spinocerebellar Ataxia Gene Panel', ['Spinocerebellar Ataxia Panel', 'SCA panel'], ['TURKEY4']),
    $gen('TPMTGEN', 'TPMT Genotype (Thiopurine Methyltransferase)', ['TPMT genotype', 'Thiopurine Methyl Transferase', 'TPMT genotyping'], ['THIMETTR'], ['prep' => 'Test before azathioprine / mercaptopurine therapy; genotype is not affected by recent transfusion, whereas the enzyme-activity (phenotype) assay is invalidated by it - this order is the genotype only. '.$consent]),
    $gen('XMNPOLY', 'XmnI Polymorphism (Thalassaemia Modifier)', ['XMN Polymorphism (Thalassaemia)', 'Xmn1 HBG2'], ['XMNPOLTH']),
    $gen('NEPHGEN', 'Nephrology Gene Panel (Inherited Kidney Disease, NGS)', ['Neprology Panel', 'Kidney disease gene panel'], ['NEPPAN']),
    $gen('HBBSEQ', 'Beta-Globin (HBB) Gene Sequencing', ['Beta Thalassemia Gene Sequencing', 'HBB sequencing'], [], ['prep' => 'Sequencing detects rare and novel HBB variants; common local mutations are covered by THALMUT (ARMS-PCR). '.$consent]),
    $gen('HBGENPAN', 'Thalassaemia / Haemoglobinopathy Gene Panel (Alpha and Beta, NGS)', ['Thalassemia/Hemoglobinopathies Genetic Testing', 'Haemoglobinopathy genetic profile'], []),
    $gen('NBSGEN', 'Newborn Genetic Screening (NGS Panel)', ['Newborn Genetic Screening', 'Newborn Genetic Testing', 'Nova Newborn Genetic Testing'], [], ['sample' => 'DBS', 'cont' => 'DBC', 'prep' => 'Dried blood spot collected at 24-72 hours of life on the filter card; fully dry before packing. Preterm, NICU, TPN-fed and transfused neonates: repeat at 7-14 days. Parental consent required. Any abnormal result is a call-back result.']),
    // ---- prenatal / carrier / cfDNA
    $nipt('NIPTSTD', 'NIPT - Standard (Trisomy 21 / 18 / 13 and Sex Chromosomes)', ['NIPT (Non Invasive Prenatal Testing)', 'NIPT', 'NIFTY', 'Harmony', 'Prenatal Safe', 'Panorama test'], ['GENETECH', 'NNIP', 'PANORAMA']),
    $nipt('NIPTMD', 'NIPT - with Microdeletion Panel (22q11.2 and Extended)', ['Panorama test with 22q11.2 Test', 'Panorama test With full Microdeletion Panel Test', 'NIPT with microdeletions'], ['PAN22Q2', 'PFMP']),
    $nipt('NIPTEXT', 'NIPT - Extended (Genome-wide Aneuploidy / CNV)', ['Nifty Pro', 'Genome-wide NIPT', 'Extended NIPT'], ['NIFPRO']),
    $nipt('NIPTMONO', 'NIPT - Single-Gene (Monogenic) Disorders', ['NIFTY Mono 200+ Screening', 'Monogenic NIPT'], ['NM2S']),
    SOT('POCGEN', 'Products of Conception - Genetic Analysis (Aneuploidy / CNV)', 'MOL-NIPT', 'TIS', 'SCN', 336, ['alias' => ['Anora Product of Conception', 'POC genetic testing', 'Miscarriage chromosomal analysis'], 'gap' => ['ANOPROCO'], 'prep' => 'Fresh chorionic villi in sterile saline (not formalin), refrigerated; maternal blood sample for contamination exclusion. '.$consent]),
    $nipt('CARRIEREXP', 'Expanded Carrier Screening (Pan-ethnic Gene Panel, 1000+ Genes)', ['Vista Carrier Screening 1200+ Panel', 'VISTA Carrier Screening Test', 'Expanded carrier screen'], ['VCS1P', 'HONGKONG'], ['sample' => 'WB', 'cont' => 'EDTA', 'prep' => 'EDTA blood or saliva from the prospective parent(s). '.$consent]),
    $nipt('CARRIER4', 'Carrier Screening - CF / SMA / Fragile X / DMD', ['Horizon carrier screening', 'CF SMA Fragile X DMD carrier test'], ['HCSCSF'], ['sample' => 'WB', 'cont' => 'EDTA', 'prep' => 'EDTA blood from the prospective parent(s). '.$consent]),
    $nipt('DDCFDNA', 'Donor-Derived Cell-Free DNA (Allograft Rejection Monitoring)', ['Prospera Test', 'dd-cfDNA', 'Allograft rejection cfDNA'], ['PROSPERA'], ['prep' => 'Cell-free DNA stabiliser tube; interpret with the creatinine / biopsy findings.']),
    $nipt('MRDCTDNA', 'Tumour-Informed ctDNA for Minimal Residual Disease (Baseline)', ['Signatera', 'Signatera Circulating Tumor DNA', 'ctDNA MRD'], ['SCTD'], ['prep' => 'Needs tumour tissue and a matched normal blood sample to build a patient-specific assay, plus plasma in a cell-free DNA tube.']),
    $nipt('MRDCTDNA2', 'Tumour-Informed ctDNA - Follow-up Time Point', ['Signatera Subsequent test', 'ctDNA MRD follow-up'], ['SSCTD'], ['prep' => 'Plasma in a cell-free DNA tube; requires an existing patient-specific assay (MRDCTDNA).']),
    // ---- oncology molecular / FISH
    $onc('ALLPANEL', 'Acute Lymphoblastic Leukaemia (ALL) Molecular / Cytogenetic Panel', ['Acute Lymphoblastic Leukemia (ALL)', 'ALL molecular panel'], ['ALL'], 'BM', 'EDTA', ['prep' => 'Molecular component: bone marrow or blood in EDTA. The cytogenetic / FISH component needs a SEPARATE sodium-heparin (green) tube, room temperature, never refrigerated. State the diagnosis.']),
    $onc('AMLNGS', 'Acute Myeloid Leukaemia (AML) NGS Panel', ['Acute Myeloid Leukemia (AML)', 'AML molecular panel'], ['AML']),
    $onc('AMLEXP', 'AML Expanded Diagnostic Panel', ['AML Expanded Dx'], ['AMLEXPDX']),
    $onc('MDSEXP', 'Myelodysplastic Syndrome (MDS) Expanded Diagnostic Panel', ['MDS Expanded Dx', 'MDS NGS panel'], ['MDSEXPDX']),
    $onc('MDSMPN', 'MDS / MPN Overlap Neoplasm NGS Panel', ['Myelodysplastic / Myeloproliferative neoplasm MDS/MPN', 'MPN NGS panel'], ['MMNMM']),
    $onc('MMNGS', 'Multiple Myeloma NGS Panel', ['Multiple myeloma NGS', 'Myeloma mutation panel'], ['MULMYE']),
    $onc('MMFISH', 'Multiple Myeloma FISH Panel (del17p, t(4;14), t(11;14), t(14;16), 1q)', ['Multiple Myeloma Panel by FISH', 'Myeloma FISH'], ['MMPF'], 'BM', 'HEP', ['method' => 'FISH on CD138-enriched plasma cells']),
    $onc('MMMRD', 'Multiple Myeloma Minimal Residual Disease (MRD) Assay', ['MRD Myeloma', 'Myeloma MRD'], ['MRDMYE24'], 'BM', 'EDTA'),
    $onc('BCRABLFISH', 'BCR-ABL1 Fusion by FISH', ['BCR-ABL Fusion Detection by FISH', 'Philadelphia chromosome FISH'], ['BAFDF'], 'BM', 'HEP', ['method' => 'FISH']),
    $onc('PMLRARAFISH', 'PML-RARA Fusion by FISH', ['PML-RARA Fusion Detection by FISH', 'APL FISH'], ['PRFDF'], 'BM', 'HEP', ['method' => 'FISH', 'tat' => 48, 'prep' => $FISHPREP.' URGENT (24-48 h): suspected acute promyelocytic leukaemia is a medical emergency (DIC) - treatment must not wait for this result; telephone the result.']),
    $onc('TP53FISH', 'TP53 / 17p13.1 Deletion by FISH', ['Tp53/17p13.1 deletion detection by FISH', 'del(17p) FISH'], ['T11DDF'], 'BM', 'HEP', ['method' => 'FISH']),
    $onc('FISH1P19Q', 'Glioma 1p/19q Co-deletion by FISH', ['Glioma 1p/19q co-deletion', '1p19q deletion'], ['FISH'], 'TIS', 'FOR', ['method' => 'FISH', 'prep' => 'Formalin-fixed paraffin block of the glioma with the pathology report.']),
    $onc('KMT2AFISH', 'KMT2A (MLL) Gene Rearrangement by FISH', ['MLL Gene Arrangment (Bone Marrow)', 'MLL rearrangement', 'KMT2A rearrangement'], ['MABM'], 'BM', 'HEP', ['method' => 'FISH']),
    $onc('JAK2E12', 'JAK2 Exon 12 Mutation Analysis', ['JAK2 Exon 12 Mutation', 'JAK2 exon 12'], ['JE1MA'], 'WB', 'EDTA', ['prep' => 'Complements JAK2 V617F (JAK2), CALR / MPL when V617F is negative in suspected polycythaemia vera. Peripheral blood in EDTA.']),
    $onc('ABLKD', 'BCR-ABL1 Kinase Domain Mutation Analysis (TKI Resistance)', ['TKI Domain Mutations', 'ABL kinase domain mutation', 'T315I'], ['TKIDOMMU']),
    $onc('CGPTISSUE', 'Comprehensive Genomic Profiling - Solid Tumour (Tissue)', ['Foundation Medicine CDx', 'FoundationOne CDx', 'Comprehensive genomic profiling'], ['FOUMEDCD'], 'TIS', 'FOR'),
    $onc('CGPHEME', 'Comprehensive Genomic Profiling - Haematological Malignancy', ['Foundation Medicine Heme', 'FoundationOne Heme'], ['FOUMEDHE']),
    $onc('CGPLIQUID', 'Comprehensive Genomic Profiling - Liquid Biopsy (ctDNA)', ['Foundation One Liquid', 'FoundationOne Liquid CDx', 'Liquid biopsy CGP'], ['FOUONELI'], 'PLS', 'CFD'),
    $onc('LUNGNGS', 'Lung Cancer NGS Panel (Tissue)', ['Lung Cancer Panel', 'Sentis lung cancer tissue', 'Lung cancer tissue NGS'], ['LUNCANPA', 'SLCT'], 'TIS', 'FOR'),
    $onc('LUNGLIQ', 'Lung Cancer NGS Panel (Liquid Biopsy, ctDNA)', ['Non-Invasive Lung Cancer Panel', 'Sentis lung cancer blood', 'Lung cancer ctDNA panel'], ['NILCP', 'SENLUNCA'], 'PLS', 'CFD'),
    $onc('HEMENGS', 'Haematological Malignancy NGS Panel', ['ONCOcept Heam DNA', 'Heme NGS panel'], ['ONCHEADN']),
    $onc('ONCOTYPE', 'Oncotype DX (21-Gene Breast Recurrence Score)', ['OncoType Dx', 'Oncotype breast recurrence score'], ['ONCDX'], 'TIS', 'FOR', ['prep' => 'Formalin-fixed paraffin block of invasive carcinoma (ER-positive, HER2-negative, node-negative / limited node-positive).']),
    $onc('FOCUSNGS', 'Focused Solid Tumour NGS Panel (Tissue)', ['Orion Focus Panel', 'Focused cancer panel'], ['ORIFOCPA'], 'TIS', 'FOR'),
    $onc('SOLIDEXP', 'Somatic Solid Tumour Expanded NGS Panel', ['Somatic solid tumor Expanded', 'Expanded solid tumour panel'], ['SSTE'], 'TIS', 'FOR'),
    $onc('CTDNADISC', 'Cancer Discovery ctDNA Panel (Liquid Biopsy)', ['SENTIS Cancer & Discovery Test', 'Sentis Cancer + Discovery', 'Sentis Cancer + Discovery (ctDNA)'], ['GENETE2', 'CTDNA'], 'PLS', 'CFD'),
    $onc('HBOCPANEL', 'Hereditary Breast and Ovarian Cancer Gene Panel (NGS)', ['Sentis Hereditary Breast & ovarian Cancer Panel', 'HBOC panel'], ['GENETE4'], 'WB', 'EDTA', ['prep' => $GERMPREP.' '.$consent]),
    $onc('HERCANPANEL', 'Hereditary Cancer Multi-Gene Panel (NGS)', ['Sentis Heredtary Cancer Panel', 'Hereditary cancer panel'], ['GENETE5'], 'WB', 'EDTA', ['prep' => $GERMPREP.' '.$consent]),
    $onc('HRDSCORE', 'Homologous Recombination Deficiency (HRD) Score', ['Sentis HRD Score', 'HRD test', 'Genomic instability score'], ['SENHRDSC', 'GENETE3'], 'TIS', 'FOR'),
    $onc('TMBNGS', 'Tumour Mutational Burden (TMB, NGS)', ['TMB', 'Tumor mutational burden'], ['TMB'], 'TIS', 'FOR'),
];
