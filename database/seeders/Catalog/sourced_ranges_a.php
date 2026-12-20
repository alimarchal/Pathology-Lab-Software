<?php

// Batch A of web-sourced numeric ranges (clinical chemistry, endocrinology, tumour markers, serology, TDM/toxicology, vitamins).
// Same rules and consumer as sourced_ranges.php (merged by TestCatalogSeeder::loadSourced). Every number below was read on the named MedlinePlus page
// in the 2026-12-20 session (page text fetched directly); nothing comes from memory, from a competitor lab or from a unit conversion. The sources are
// MedlinePlus Medical Encyclopedia articles (US National Library of Medicine), the 'textbook' source type of RangeProvenance.

$fetchedA = '2026-12-20';
$mlpA = fn (string $title, string $url, string $note) => "US National Library of Medicine, MedlinePlus Medical Encyclopedia: {$title}. {$url}. {$note} The page states that normal values vary slightly between laboratories. Looked up {$fetchedA}. Pathologist to verify against the lab's own method.";
$tdm = 'https://medlineplus.gov/ency/article/003430.htm';
$tdmNote = 'Therapeutic target level (not a population interval); trough/peak labelled as the page labels them; the page says the right level can vary with the situation.';

return [
    'sources' => [
        'mlp_tdm_lithium' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Therapeutic drug levels, lithium 0.5 to 1.2 mmol/L, measured 12 hours after the dose', $tdm, $tdmNote)],
        'mlp_tdm_amikacin' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Therapeutic drug levels, amikacin peak 20 to 25 and trough 5 to 10 mcg/mL', $tdm, $tdmNote)],
        'mlp_tdm_gentamicin' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Therapeutic drug levels, gentamicin peak 5 to 10 and trough 0.5 to 2 mcg/mL', $tdm, $tdmNote)],
        'mlp_tdm_phenobarbital' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Therapeutic drug levels, phenobarbital 15 to 40 mcg/mL', $tdm, $tdmNote)],
        'mlp_tdm_valproate' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Therapeutic drug levels, valproic acid 50 to 100 mcg/mL', $tdm, $tdmNote)],
        'mlp_tdm_theophylline' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Therapeutic drug levels, theophylline 8 to 20 mcg/mL', $tdm, $tdmNote)],
        'mlp_ammonia' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Ammonia blood test (adult, 10.7 to 32 umol/L as printed on the page)', 'https://medlineplus.gov/ency/article/003506.htm', 'Plasma ammonia is sensitive to sample handling; the page names no method.')],
        'mlp_magnesium' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Magnesium blood test (adult, 1.7 to 2.2 mg/dL)', 'https://medlineplus.gov/ency/article/003487.htm', 'No other MedlinePlus page read in this pass gave a different adult magnesium interval.')],
        'mlp_iron' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Serum iron test, male and female adult values for serum iron (ug/dL)', 'https://medlineplus.gov/ency/article/003488.htm', 'The companion TIBC article (https://medlineplus.gov/ency/article/003489.htm) prints identical values.')],
        'mlp_tibc' => ['type' => 'textbook', 'year' => null, 'citation' => $mlpA('Total iron binding capacity, male and female adult values (ug/dL)', 'https://medlineplus.gov/ency/article/003489.htm', 'The serum iron article (https://medlineplus.gov/ency/article/003488.htm) prints identical values.')],
    ],

    'ranges' => [
        'LITH.LITH' => [['A 0d- 0.5 1.2', 'mlp_tdm_lithium']],
        'AMIKA.AMIKAP' => [['A 0d- 20 25', 'mlp_tdm_amikacin']],
        'AMIKA.AMIKAT' => [['A 0d- 5 10', 'mlp_tdm_amikacin']],
        'GENTA.GENTAP' => [['A 0d- 5 10', 'mlp_tdm_gentamicin']],
        'GENTA.GENTAT' => [['A 0d- 0.5 2', 'mlp_tdm_gentamicin']],
        'PHENOB.PHENOB' => [['A 0d- 15 40', 'mlp_tdm_phenobarbital']],
        'VALP.VALP' => [['A 0d- 50 100', 'mlp_tdm_valproate']],
        'THEO.THEO' => [['A 0d- 8 20', 'mlp_tdm_theophylline']],
        'AMMONIA.AMMONIA' => [['A 18y- 10.7 32', 'mlp_ammonia']],
        'MG.MG' => [['A 18y- 1.7 2.2', 'mlp_magnesium']],
        'FE.FE' => [['M 18y- 59 158', 'mlp_iron'], ['F 18y- 37 145', 'mlp_iron']],
        'IRON.FE' => [['M 18y- 59 158', 'mlp_iron'], ['F 18y- 37 145', 'mlp_iron']],
        'IRON.TIBC' => [['M 18y- 171 505', 'mlp_tibc'], ['F 18y- 149 492', 'mlp_tibc']],
        'TIBC.TIBC' => [['M 18y- 171 505', 'mlp_tibc'], ['F 18y- 149 492', 'mlp_tibc']],
    ],
];
