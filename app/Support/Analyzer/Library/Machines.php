<?php

namespace App\Support\Analyzer\Library;

/**
 * The curated machine library: analyzers commonly installed in Pakistani labs, from general market knowledge. NOT vendor-certified and NOT tested
 * against real hardware: every row is a starting template (protocol, transport, typical codes) that the lab verifies against the analyzer's own
 * interface manual. `pop` (3 = very common, 1 = occasional) is only a sort hint, it is not a statistic.
 */
final class Machines
{
    /** @var list<array<string, mixed>> */
    private static array $out = [];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        if (self::$out !== []) {
            return self::$out;
        }
        self::$out = [];
        self::hematology();
        self::chemistry();
        self::immunoassay();
        self::ise();
        self::coagulation();
        self::urine();
        self::hba1c();
        self::gas();
        self::esr();
        self::microbiology();
        self::molecular();
        self::elisa();
        self::imaging();
        self::generic();

        return self::$out;
    }

    /**
     * @param  list<string|array{0: string, 1: array<string, mixed>}>  $models
     * @param  array<string, mixed>  $c  common attributes
     */
    private static function series(string $vendor, array $models, array $c): void
    {
        foreach ($models as $entry) {
            [$model, $o] = is_array($entry) ? $entry : [$entry, []];
            $a = $o + $c;
            $tr = $a['tr'] ?? 'tcp';
            $rows = $a['rows'] instanceof \Closure ? ($a['rows'])() : ($a['rows'] ?? []);
            self::$out[] = [
                'key' => strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', str_replace('+', ' plus', $vendor.' '.$model)), '-')),
                'vendor' => $vendor, 'model' => $model, 'aliases' => (string) ($a['alias'] ?? ''), 'category' => $a['cat'], 'family' => $a['fam'] ?? 'other',
                'interface_type' => $a['iface'], 'transport' => $tr, 'direction' => $a['dir'] ?? 'bi', 'baud' => $tr === 'serial' ? ($a['baud'] ?? 9600) : null,
                'serial_format' => $tr === 'serial' ? ($a['sfmt'] ?? '8N1') : null, 'code_style' => $a['cs'] ?? 'mnemonic', 'code_map' => $rows, 'images' => $a['imgs'] ?? [],
                'image_support' => $a['isup'] ?? 'none', 'has_results' => $a['has_results'] ?? true, 'setup_extra' => $a['setup'] ?? [], 'notes' => $a['notes'] ?? null,
                'units_note' => $a['units'] ?? null, 'popularity' => $a['pop'] ?? 2, 'links' => VendorLinks::for($vendor, $tr, $a['cat']),
            ];
        }
    }

    private static function hematology(): void
    {
        $histH = ['isup' => 'hl7_ed', 'imgs' => [...CodeSets::histograms(), ...CodeSets::scatter()]];
        $hgb = 'Haemoglobin may be sent in g/L on some configurations (set multiplier 0.1 to get g/dL). Check the unit shown in the Message log.';
        $noImg = 'Histograms and scattergrams are sent as numeric arrays or not at all, not as pictures: export the images to the drop folder if you want them on the report.';

        self::series('Sysmex', [['XN-1000', ['pop' => 3]], ['XN-550', ['pop' => 3]], 'XN-350', 'XN-330', 'XN-20', 'XN-L 550', ['XS-500i', ['tr' => 'serial']], ['XS-800i', ['tr' => 'serial']], ['XS-1000i', ['tr' => 'serial']], ['XT-1800i', ['tr' => 'serial']], ['XT-4000i', ['tr' => 'serial']], ['XE-2100', ['tr' => 'serial']]], [
            'cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'rows' => fn () => CodeSets::cbc('sysmex', 5), 'pop' => 2, 'units' => $hgb, 'notes' => 'ASTM over TCP/IP (or RS-232). '.$noImg,
            'setup' => ['In the IPU: Menu > Instrument > Host Interface (or LIS setting). Enable "Send results automatically" and choose ASTM.', 'Use the sample number as the barcode (barcode reader or typed ID), otherwise results cannot be matched.'],
        ]);
        self::series('Sysmex', [['XP-300', ['pop' => 3]], ['XP-100', ['pop' => 2]], ['KX-21', ['pop' => 3]], ['KX-21N', ['pop' => 3]], 'pocH-100i'], [
            'cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('sysmex', 3), 'pop' => 2, 'units' => $hgb,
            'notes' => 'RS-232 only (KX-21 uses a Sysmex-specific serial format: only the KX-21N / newer firmware is documented to speak ASTM; verify on your unit, an older KX-21 may need a different bridge). '.$noImg,
            'setup' => ['Machine: Setup > Communication > Data output = ON, format ASTM if offered. Send after each analysis, not "on key".'],
        ]);

        $mindrayCommon = ['cat' => 'hematology', 'iface' => 'hl7', 'dir' => 'bi', 'cs' => 'loinc', 'pop' => 3, 'isup' => 'hl7_ed', 'imgs' => CodeSets::histograms(),
            'units' => $hgb.' Mindray often defaults to g/L.',
            'notes' => 'HL7 over TCP/IP. Mindray sends LOINC-style identifiers in OBX-3 (for example 6690-2 for WBC); the library maps those. Histograms can arrive as embedded pictures: if they land as "other", copy the identifier from the Message log into the profile picture codes.',
            'setup' => ['Menu > Setup > Communication (or Interface) > LIS: Protocol = HL7. Enable "Auto communication" so each result is sent.', 'Set "Send histograms" ON if you want pictures on the report.']];
        self::series('Mindray', ['BC-5000', 'BC-5150', ['BC-5380', ['pop' => 3]], 'BC-6000', 'BC-6000 Plus', 'BC-6800', 'BC-6800 Plus', 'BC-5800'], ['fam' => 'haematology_5part', 'rows' => fn () => CodeSets::cbc('mindray', 5)] + $mindrayCommon);
        self::series('Mindray', [['BC-2800', ['tr' => 'serial']], ['BC-2300', ['tr' => 'serial']], ['BC-3000 Plus', ['tr' => 'serial', 'pop' => 3]], ['BC-3600', ['tr' => 'serial']], 'BC-30s', 'BC-20s'], ['fam' => 'haematology_3part', 'rows' => fn () => CodeSets::cbc('mindray', 3), 'tr' => 'tcp', 'dir' => 'uni',
            'notes' => 'Older 3-part Mindray models talk HL7 over RS-232 (use a serial-to-TCP gateway); newer ones have a LAN port. LOINC identifiers as for the BC-5xxx series.'] + $mindrayCommon);

        self::series('Beckman Coulter', ['DxH 500', 'DxH 520', 'DxH 600', ['DxH 800', ['pop' => 3]], 'DxH 900', ['UniCel DxH 800', ['pop' => 2]]], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'rows' => fn () => CodeSets::cbc('beckman', 5), 'pop' => 2, 'units' => 'Haemoglobin g/dL by default (US configuration); some sites use g/L.',
            'notes' => 'ASTM over TCP/IP through the DxH workstation (host connectivity licence needed). DxH 500/520 have a smaller test menu.', 'setup' => ['Workstation: Settings > LIS > host communication = ASTM, enable "Auto-transmit on result approval".']]);
        self::series('Beckman Coulter', ['Ac-T 5diff', 'Ac-T 5diff CP', 'Ac-T 5diff AL', 'Ac-T diff 2'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('beckman', 5), 'pop' => 2, 'notes' => 'RS-232 ASTM. The Ac-T diff 2 has a 5-part differential; the plain Ac-T diff is 3-part (use a 3-part profile in that case).']);

        self::series('Abbott', [['CELL-DYN Ruby', ['pop' => 2]], 'CELL-DYN Sapphire', 'CELL-DYN 3700', 'CELL-DYN 1800', 'Alinity hq'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'rows' => fn () => CodeSets::cbc('abbott', 5), 'pop' => 2, 'notes' => 'ASTM over TCP/IP or RS-232 depending on model.']);
        self::series('Abbott', ['CELL-DYN Emerald', 'CELL-DYN 1700'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('abbott', 3), 'notes' => 'RS-232.']);

        self::series('Horiba', [['ABX Micros 60', ['pop' => 3]], 'ABX Micros ES 60'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('horiba', 3), 'pop' => 2, 'notes' => 'RS-232. Micros ES 60 reports a 5-part differential on some firmware: use a 5-part profile then.']);
        self::series('Horiba', ['ABX Pentra 60', 'ABX Pentra 80', 'ABX Pentra XLR', 'Yumizen H500', 'Yumizen H550', 'Yumizen H1500'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'rows' => fn () => CodeSets::cbc('horiba', 5), 'pop' => 2, 'notes' => 'ASTM; Yumizen models can also output HL7.']);

        self::series('Erba / Transasia', [['Erba H 360', ['pop' => 3]]], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('std', 3), 'pop' => 2, 'notes' => 'RS-232 ASTM-style output; verify the record layout on your unit.']);
        self::series('Erba / Transasia', [['Erba H 560', ['pop' => 3]], 'Erba Elite 580'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'tr' => 'serial', 'rows' => fn () => CodeSets::cbc('std', 5), 'pop' => 2, 'notes' => 'Serial or LAN depending on the unit.']);

        self::series('URIT', ['URIT-3000 Plus', 'URIT-3300', 'URIT-2900 Plus', 'URIT-3010'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'hl7', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('urit', 3), 'pop' => 3, 'isup' => 'hl7_ed', 'imgs' => CodeSets::histograms(),
            'notes' => 'HL7 over RS-232 or LAN. URIT names the granulocyte count GRAN.', 'units' => $hgb]);
        self::series('URIT', ['URIT-5160', 'URIT-5380'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'hl7', 'rows' => fn () => CodeSets::cbc('std', 5), 'pop' => 3, 'isup' => 'hl7_ed', 'imgs' => [...CodeSets::histograms(), ...CodeSets::scatter()], 'notes' => 'HL7 over LAN.', 'units' => $hgb]);

        self::series('Dymind', ['DF50', 'DH36', 'DF51', 'DF52', 'DH76'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'hl7', 'rows' => fn () => CodeSets::cbc('mindray', 5), 'cs' => 'loinc', 'pop' => 2, 'isup' => 'hl7_ed', 'imgs' => CodeSets::histograms(),
            'notes' => 'Dymind HL7 follows the Mindray-style (LOINC) layout as far as general knowledge goes: unverified. DF50 and DH36 are 3-part: remove the 5-part rows after applying.', 'units' => $hgb]);
        self::series('Diatron', ['Abacus 380', 'Abacus 3', 'Abacus Junior 30'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('std', 3), 'notes' => 'RS-232.']);
        self::series('Diatron', ['Abacus 5', 'Abacus 5 Plus'], ['cat' => 'hematology', 'fam' => 'haematology_5part', 'iface' => 'astm', 'tr' => 'serial', 'rows' => fn () => CodeSets::cbc('std', 5), 'notes' => 'RS-232.']);
        self::series('Nihon Kohden', ['Celltac MEK-6500', 'Celltac MEK-6420'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('std', 3), 'pop' => 1]);
        self::series('Orphee', ['Mythic 18', 'Mythic 22'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('horiba', 3), 'pop' => 1]);
        self::series('Rayto', ['RT-7600', 'RT-7600S'], ['cat' => 'hematology', 'fam' => 'haematology_3part', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::cbc('std', 3), 'pop' => 2]);
    }

    private static function chemistry(): void
    {
        $lab = 'Test codes on chemistry analyzers are defined by the lab in the analyzer test definition (often a number or short name). The codes below are common names: change the LIS code on the analyzer to match, or edit the map here.';
        $c = ['cat' => 'chemistry', 'fam' => 'biochemistry', 'iface' => 'astm', 'rows' => fn () => CodeSets::chem(), 'cs' => 'lab_defined', 'notes' => $lab, 'units' => 'Check units: glucose, urea, creatinine, bilirubin and lipids may be sent in SI (mmol/L, umol/L) or conventional units (mg/dL); the catalog needs one of them per parameter.'];

        self::series('Roche', [['cobas c 311', ['pop' => 3]], ['cobas c 501', ['pop' => 3]], 'cobas c 502', ['cobas c 701', []], 'cobas c 702', ['cobas 6000 (c 501)', ['pop' => 3]], 'cobas 8000 (c 702)', 'cobas pure (c 303)', 'cobas c 111', ['cobas Integra 400 plus', ['pop' => 2]], 'cobas Integra 800', ['Hitachi 902', ['tr' => 'serial', 'pop' => 2]], ['Hitachi 917', ['tr' => 'serial']]], ['pop' => 3,
            'setup' => ['cobas: Utilities > Application > Host/LIS > Host communication: ASTM, enable "Result transmission".', 'Roche usually needs the "host test number" to match: enter the LIS code in the test definition (Utilities > Application > Test definition).']] + $c);
        self::series('Abbott', [['ARCHITECT c4000', ['pop' => 3]], 'ARCHITECT c8000', 'ARCHITECT c16000', 'Alinity c', 'ARCHITECT ci4100', 'ARCHITECT ci8200', 'Alinity ci'], ['pop' => 2, 'notes' => $lab.' Abbott uses its test number as the host code; the Abbott "assay number" is shown in the assay list.'] + $c);
        self::series('Siemens', ['Dimension RxL Max', 'Dimension EXL 200', 'Dimension Xpand Plus', 'Dimension Vista 500', 'Dimension Vista 1500', 'Atellica CH 930', 'Atellica CI 1900', 'ADVIA 1800', 'ADVIA 2400', 'ADVIA Chemistry XPT'], ['pop' => 2] + $c);
        self::series('Beckman Coulter', [['AU480', ['pop' => 3]], ['AU680', ['pop' => 3]], 'AU400', 'AU640', 'AU5800', 'DxC 700 AU', 'DxC 600', 'DxC 800', 'Synchron CX5'], ['pop' => 2,
            'setup' => ['AU: Utility > System > Host (LIS) = ON, protocol ASTM (or Beckman Standard), TCP/IP or serial. Set the "LIS test code" for each channel in Utility > Test (Parameter) > LIS Code.']] + $c);

        $mindray = ['BS-120', 'BS-200', ['BS-200E', ['pop' => 3]], 'BS-230', 'BS-240', 'BS-240 Pro', ['BS-300', ['pop' => 3]], 'BS-330E', 'BS-350E', ['BS-380', ['pop' => 3]], 'BS-390', 'BS-400', ['BS-480', ['pop' => 3]], 'BS-800', 'BS-800M', 'BS-2000M'];
        self::series('Mindray', $mindray, ['iface' => 'hl7', 'pop' => 3, 'notes' => $lab.' Mindray BS-series HL7 uses the test short name set in the channel list (Setup > Test > Channel) as the OBX-3 identifier.',
            'setup' => ['Setup > System > Communication (LIS): Protocol HL7 (or ASTM on some versions), Connection TCP/IP client. Set the LIS interface "Channel code" per test.']] + $c);
        self::series('Erba / Transasia', [['XL 200', ['pop' => 3]], ['XL 300', ['pop' => 3]], 'XL 480', ['XL 640', ['pop' => 3]], 'XL 1000', 'EM 200', 'EM 360'], ['pop' => 3, 'tr' => 'serial'] + $c);
        self::series('Erba / Transasia', ['Chem 5 Plus V2', 'Chem 7', 'Chem Touch'], ['tr' => 'serial', 'dir' => 'uni', 'pop' => 3, 'notes' => 'Semi-automatic photometer: the printout/serial output is typically one test at a time and may not carry the sample ID: use CSV file-drop or check that the sample number is sent.'] + ['rows' => fn () => CodeSets::chem(true)] + $c);
        self::series('Vital Scientific / ELITech', [['Selectra ProM', ['pop' => 2]], 'Selectra ProXL', 'Selectra ProS', 'Selectra Junior', 'Vitalab Flexor E'], ['pop' => 2, 'tr' => 'serial'] + $c);
        self::series('Dirui', [['CS-T240', ['pop' => 3]], 'CS-T180', ['CS-400', ['pop' => 3]], 'CS-600B', 'CS-800', 'CS-1200', 'CS-300B'], ['iface' => 'astm', 'pop' => 3, 'tr' => 'serial', 'notes' => $lab.' Dirui software can usually also export results as a file.'] + $c);
        self::series('Rayto', [['Chemray 120', ['pop' => 3]], ['Chemray 240', ['pop' => 3]], 'Chemray 420', 'Chemray 800'], ['pop' => 3, 'tr' => 'serial'] + $c);
        self::series('Rayto', ['RT-9200', 'RT-1904C'], ['tr' => 'serial', 'dir' => 'uni', 'pop' => 3, 'notes' => 'Semi-automatic: confirm that the sample ID is part of the output; otherwise use manual entry for this machine.'] + ['rows' => fn () => CodeSets::chem(true)] + $c);
        self::series('Biosystems', ['A15', 'A25', 'BA200', 'BA400'], ['pop' => 2, 'tr' => 'serial'] + $c);
        self::series('Randox', ['Daytona', 'Imola', 'RX Monaco'], ['pop' => 1] + $c);
        self::series('Ortho Clinical Diagnostics', ['VITROS 350', 'VITROS 5600', 'VITROS XT 7600'], ['pop' => 1, 'notes' => $lab.' VITROS chemistry and immunoassay share one host interface.'] + $c);
        self::series('Snibe', ['Biossays 240 Plus', 'Biossays 440', 'Biossays 640'], ['pop' => 1] + $c);
        self::series('Medica', [['EasyRA', ['pop' => 1]]], ['tr' => 'serial', 'dir' => 'uni'] + $c);
    }

    private static function immunoassay(): void
    {
        $note = 'Assay codes on immunoassay analyzers are the assay names defined on the analyzer; typical names are used below. Many results are in different units per country (ng/mL vs pmol/L): check each.';
        $c = ['cat' => 'immunoassay', 'fam' => 'immunoassay', 'iface' => 'astm', 'rows' => fn () => CodeSets::immuno(), 'cs' => 'lab_defined', 'notes' => $note, 'pop' => 2];

        self::series('Roche', [['cobas e 411', ['pop' => 3]], ['Elecsys 2010', ['pop' => 2]], ['cobas e 601', ['pop' => 3]], 'cobas e 602', 'cobas e 801', 'cobas pro', 'Elecsys 1010', ['cobas 6000 (e 601)', ['pop' => 3]]], ['setup' => ['cobas e 411: Utilities > System > Host: communication ASTM over TCP/IP (or RS-232 to a gateway); enable "Result transmission".']] + $c);
        self::series('Abbott', [['ARCHITECT i1000SR', ['pop' => 3]], ['ARCHITECT i2000SR', ['pop' => 3]], 'ARCHITECT i2000', 'Alinity i'], $c);
        self::series('Siemens', [['IMMULITE 1000', ['pop' => 3]], ['IMMULITE 2000', ['pop' => 3]], 'IMMULITE 2000 XPi', ['ADVIA Centaur XP', ['pop' => 3]], 'ADVIA Centaur XPT', 'ADVIA Centaur CP', 'Atellica IM 1300', 'Atellica IM 1600'], $c);
        self::series('Beckman Coulter', ['Access 2', 'UniCel DxI 600', 'UniCel DxI 800', 'DxI 9000'], $c);
        self::series('Mindray', ['CL-900i', 'CL-1000i', ['CL-2000i', ['pop' => 3]], 'CL-6000i', 'CL-1200i'], ['iface' => 'hl7', 'pop' => 3, 'cs' => 'lab_defined'] + $c);
        self::series('Snibe', [['Maglumi 600', ['pop' => 3]], ['Maglumi 800', ['pop' => 3]], ['Maglumi 1000', ['pop' => 3]], 'Maglumi 2000', ['Maglumi 2000 Plus', ['pop' => 3]], 'Maglumi 4000 Plus', 'Maglumi X3', 'Maglumi X6', 'Maglumi X8'], ['iface' => 'astm', 'pop' => 3,
            'notes' => $note.' Maglumi sends the assay abbreviation (TSH, FT4...) as ASTM test id.'] + $c);
        self::series('DiaSorin', ['LIAISON', 'LIAISON XL', 'LIAISON XS', 'LIAISON Murex', 'ETI-MAX 3000'], ['pop' => 2] + $c);
        self::series('Tosoh', ['AIA-360', 'AIA-600 II', 'AIA-900', 'AIA-2000', 'AIA-CL2400'], ['pop' => 2, 'tr' => 'serial'] + $c);
        self::series('bioMerieux', ['VIDAS 3', 'miniVIDAS', 'VIDAS PC'], ['pop' => 2, 'tr' => 'serial', 'notes' => $note.' VIDAS reports an index or a concentration plus a qualitative interpretation: map the value, keep the interpretation as the flag.'] + $c);
        self::series('Ortho Clinical Diagnostics', ['VITROS ECiQ', 'VITROS 3600', 'VITROS 5600 (immuno)'], ['pop' => 1] + $c);
        self::series('Boditech', ['AFIAS-1', 'AFIAS-3', 'AFIAS-6', 'ichroma II'], ['cat' => 'immunoassay', 'fam' => 'immunoassay', 'iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'rows' => fn () => CodeSets::immuno(), 'cs' => 'csv_header', 'pop' => 3,
            'notes' => 'Point-of-care fluorescence readers. Results leave the reader as a printout, USB or the vendor LIS software: set up a small export to CSV (barcode,code,value) in the drop folder. Unverified: check what your reader and its software can export.']);
        self::series('Wondfo', ['Finecare FIA Meter Plus', 'Finecare FIA Meter'], ['cat' => 'immunoassay', 'fam' => 'immunoassay', 'iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'rows' => fn () => CodeSets::immuno(), 'cs' => 'csv_header', 'pop' => 2, 'notes' => 'Point-of-care reader: CSV export into the drop folder (check what your reader can export).']);
        self::series('Autobio', ['AutoLumo A2000', 'AutoLumo A2000 Plus'], ['pop' => 1] + $c);
    }

    private static function ise(): void
    {
        $c = ['cat' => 'electrolyte', 'fam' => 'electrolyte', 'iface' => 'astm', 'rows' => fn () => CodeSets::ise(), 'tr' => 'serial', 'dir' => 'uni', 'pop' => 3,
            'notes' => 'ISE analyzers usually print and offer an RS-232 output with a simple ASCII line per sample; ASTM may need a firmware option. Unverified: check what your unit sends (a gateway can pass it as is, a small converter may be needed).'];
        self::series('Medica', [['EasyLyte', ['pop' => 3]], 'EasyLyte Plus', 'EasyLyte Calcium', 'EasyLyte Expand', 'EasyLyte Na/K/Cl/Li'], $c);
        self::series('Roche', ['AVL 9180', 'AVL 9181', 'AVL 9120', 'AVL 9130', 'cobas ISE module'], $c + ['pop' => 2]);
        self::series('Erba / Transasia', ['Erba Lyte', 'Erba Lyte Plus', 'Erba Lyte Plus Na/K/Cl/Li'], $c);
        self::series('Sensa Core', ['Sensa Core ST-200'], $c + ['pop' => 1]);
    }

    private static function coagulation(): void
    {
        $c = ['cat' => 'coagulation', 'fam' => 'coagulation', 'iface' => 'astm', 'rows' => fn () => CodeSets::coag(), 'cs' => 'lab_defined', 'notes' => 'PT is stored as seconds and INR; control rows are only mapped if your catalog has them. Check ISI/INR calculation on the analyzer.'];
        self::series('Stago', [['STA Compact Max', ['pop' => 3]], 'STA Compact', ['STA-R Evolution', ['pop' => 2]], 'STA-R Max', 'STA Satellite', 'STA Satellite Max', 'STart 4'], ['pop' => 3] + $c);
        self::series('Sysmex', ['CA-50', 'CA-500', 'CA-600', 'CA-660', 'CA-1500', 'CS-2500', 'CS-5100'], ['pop' => 2, 'tr' => 'serial'] + $c);
        self::series('Mindray', ['C1000', 'C2000', 'C3000', 'C6000'], ['iface' => 'hl7', 'pop' => 2, 'notes' => 'Model names for the Mindray coagulation range are from memory and may be incomplete: pick the closest and verify.'] + $c);
        self::series('Werfen / Instrumentation Laboratory', ['ACL Elite Pro', 'ACL Top 300', 'ACL Top 500', 'ACL Top 700', 'ACL 7000'], ['pop' => 1] + $c);
        self::series('Rayto', ['RT-2204C', 'RT-2204'], ['tr' => 'serial', 'dir' => 'uni', 'pop' => 2] + ['rows' => fn () => CodeSets::coag(false)] + $c);
    }

    private static function urine(): void
    {
        $txt = 'Strip results arrive as words or symbols (NEG, TRACE, +, ++, 1+, NORMAL). The catalog option labels must match, otherwise the value waits in the review queue: add the machine words as aliases or edit the map.';
        $strip = ['cat' => 'urine', 'fam' => 'urine_strip', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::strip(), 'cs' => 'mnemonic', 'notes' => $txt, 'pop' => 3];
        self::series('Dirui', ['H-100', 'H-300', 'H-500', 'H-800', 'N-600', 'H-100 Plus'], $strip);
        self::series('URIT', ['URIT-500B', 'URIT-600', 'URIT-50', 'URIT-31'], $strip);
        self::series('Siemens', ['CLINITEK Status+', 'CLINITEK Status Connect', 'CLINITEK Novus', 'CLINITEK Atlas'], ['notes' => $txt.' Clinitek speaks ASTM or HL7 depending on the connectivity option (CLINITEK Status Connect: HL7).'] + ['rows' => fn () => CodeSets::strip(true), 'pop' => 3] + $strip);
        self::series('Mindray', ['UA-66', 'UA-600'], ['iface' => 'hl7'] + $strip);
        self::series('Arkray', ['AUTION Eleven AE-4020', 'AUTION MINI AX-4030', 'AUTION MAX AX-4280'], ['pop' => 2] + $strip);
        self::series('Roche', ['urisys 1100', 'urisys 2400', 'cobas u 411'], ['pop' => 2] + $strip);
        self::series('ACON', ['Mission U120', 'Mission U500'], ['pop' => 2] + $strip);
        self::series('Sysmex', ['UF-1000i', 'UF-500i', 'UF-5000', 'UC-3500'], ['cat' => 'urine', 'fam' => 'urine_sediment', 'iface' => 'astm', 'dir' => 'bi', 'rows' => fn () => CodeSets::sediment(), 'pop' => 2, 'isup' => 'none',
            'notes' => 'Sediment counts per HPF/uL; scattergram pictures are not sent as images (export from the analyzer to the drop folder if needed). Sysmex UF counts are per microlitre: convert or map to a parameter of the same unit.']);
        self::series('Dirui', ['FUS-100', 'FUS-200', 'FUS-2000'], ['cat' => 'urine', 'fam' => 'urine_sediment', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::sediment(), 'pop' => 2, 'isup' => 'file_drop', 'imgs' => [['UF_IMG', 'urine_image', 'Urine sediment picture']],
            'notes' => 'Automated urine microscopy: sediment pictures are saved by the analyzer software and can be copied to the drop folder.']);
    }

    private static function hba1c(): void
    {
        $c = ['cat' => 'hba1c', 'fam' => 'other', 'iface' => 'astm', 'rows' => fn () => CodeSets::hba1c(), 'dir' => 'uni', 'pop' => 3, 'units' => 'NGSP % and IFCC mmol/mol are different parameters: map only what your catalog reports.', 'notes' => 'HbA1c analyzers usually send one result line per sample (some also send chromatogram data).'];
        self::series('Bio-Rad', [['D-10', ['pop' => 3]], 'D-100', ['VARIANT II', ['pop' => 2]], 'VARIANT II Turbo', 'VARIANT II Turbo 2.0', 'VARIANT nbs'], ['tr' => 'serial', 'notes' => $c['notes'].' D-10: Output via RS-232 ASCII (verify: some firmwares use a Bio-Rad format, not ASTM).'] + $c);
        self::series('Tosoh', [['HLC-723 G8', ['pop' => 3]], 'HLC-723 G11', 'HLC-723 G7'], ['tr' => 'serial', 'notes' => $c['notes'].' Tosoh G8: ASTM E1394 over RS-232 or LAN (LAN needs the optional interface).'] + $c);
        self::series('Arkray', ['ADAMS A1c HA-8180', 'ADAMS A1c HA-8190', 'ADAMS A1c HA-8160'], ['tr' => 'serial', 'pop' => 2] + $c);
        self::series('Trinity Biotech', ['Premier Hb9210'], ['tr' => 'serial', 'pop' => 2] + $c);
        self::series('Abbott', ['Afinion 2', 'Afinion AS100'], ['tr' => 'file', 'iface' => 'file', 'cs' => 'csv_header', 'pop' => 2, 'notes' => 'Point-of-care: export to CSV via the vendor software (unverified).'] + $c);
        self::series('Siemens', ['DCA Vantage', 'DCA 2000+'], ['tr' => 'file', 'iface' => 'file', 'cs' => 'csv_header', 'pop' => 1, 'notes' => 'Point-of-care: export to CSV (unverified).'] + $c);
        self::series('Roche', ['cobas b 101'], ['tr' => 'file', 'iface' => 'file', 'cs' => 'csv_header', 'pop' => 1, 'notes' => 'Point-of-care HbA1c / lipids / CRP (unverified).'] + $c);
    }

    private static function gas(): void
    {
        $c = ['cat' => 'blood_gas', 'fam' => 'blood_gas', 'iface' => 'astm', 'rows' => fn () => CodeSets::gas(), 'dir' => 'bi', 'pop' => 2, 'notes' => 'Blood gas results are usually linked to a patient ID, not a tube barcode: check that the sample ID matches an order number or barcode, otherwise the results wait for matching.'];
        self::series('Radiometer', ['ABL80 FLEX', 'ABL800 FLEX', 'ABL90 FLEX', 'ABL90 FLEX PLUS', 'ABL9'], ['notes' => $c['notes'].' Radiometer connects through RADIANCE or direct ASTM/HL7: verify which.'] + $c);
        self::series('Siemens', ['RAPIDLab 248', 'RAPIDLab 348', 'RAPIDLab 1265', 'RAPIDPoint 500'], ['tr' => 'serial'] + $c);
        self::series('Roche', ['cobas b 121', 'cobas b 221', 'cobas b 123'], ['tr' => 'serial'] + $c);
        self::series('Abbott', ['i-STAT 1'], ['tr' => 'file', 'iface' => 'file', 'cs' => 'csv_header', 'pop' => 2, 'notes' => 'Handheld: results go through the i-STAT Central Data Station / Abbott Point of Care Data Manager: export CSV from there (unverified).'] + $c);
        self::series('Werfen / Instrumentation Laboratory', ['GEM Premier 3000', 'GEM Premier 4000', 'GEM Premier 5000'], ['pop' => 1] + $c);
        self::series('Nova Biomedical', ['Stat Profile Prime', 'Stat Profile pHOx Plus'], ['pop' => 1] + $c);
    }

    private static function esr(): void
    {
        $c = ['cat' => 'esr', 'fam' => 'other', 'iface' => 'astm', 'tr' => 'serial', 'dir' => 'uni', 'rows' => fn () => CodeSets::esr(), 'pop' => 2, 'notes' => 'ESR analyzers send one value (mm/h) per tube; confirm the output includes the sample barcode.'];
        self::series('Alifax', ['Test 1', 'Test 1 BCL', 'iSED', 'Roller 10', 'Roller 20 PN'], $c);
        self::series('Diesse', ['Ves-Matic Cube 30', 'Ves-Matic Cube 80', 'Ves-Matic Easy', 'Ves-Matic 5'], $c);
        self::series('Sarstedt', ['Sediplus S 2000'], ['pop' => 1] + $c);
    }

    private static function microbiology(): void
    {
        $c = ['cat' => 'microbiology', 'fam' => 'other', 'iface' => 'astm', 'rows' => fn () => CodeSets::microbiology(), 'dir' => 'bi', 'pop' => 2,
            'notes' => 'Culture instruments report organisms, MICs and S/I/R calls, which do not fit single numeric parameters. This link carries bottle flags and simple text results only; keep full ID/AST in the culture report module or the instrument printout.'];
        self::series('bioMerieux', ['VITEK 2 Compact', 'VITEK 2 XL', 'BACT/ALERT 3D', 'BACT/ALERT VIRTUO'], $c);
        self::series('BD', ['Phoenix M50', 'Phoenix 100', 'BACTEC FX40', 'BACTEC 9050', 'BACTEC MGIT 960'], $c);
    }

    private static function molecular(): void
    {
        $c = ['cat' => 'molecular', 'fam' => 'other', 'iface' => 'astm', 'rows' => fn () => CodeSets::molecular(), 'dir' => 'bi', 'pop' => 2, 'cs' => 'lab_defined',
            'notes' => 'Results are text (DETECTED / NOT DETECTED) or viral loads. Assay names are defined in the instrument software: edit codes to match. GeneXpert is very common in national TB programmes in Pakistan.'];
        self::series('Cepheid', [['GeneXpert GX-I (1 module)', ['pop' => 3]], ['GeneXpert GX-IV (4 module)', ['pop' => 3]], 'GeneXpert GX-XVI', 'GeneXpert Infinity', 'GeneXpert Xpress'], ['pop' => 3, 'notes' => $c['notes'].' GeneXpert Dx: Settings > LIS > ASTM over TCP/IP (host interface is a separately licensed option on some versions).'] + $c);
        self::series('Roche', ['cobas 4800', 'cobas 5800', 'cobas 6800', 'cobas 8800', 'cobas Liat'], $c);
        self::series('Abbott', ['m2000 (sp + rt)', 'Alinity m'], $c);
        self::series('Qiagen', ['Rotor-Gene Q', 'QIAsymphony + Rotor-Gene'], ['notes' => 'Real-time PCR cyclers without LIS output: export the call table as CSV into the drop folder.'] + ['iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'cs' => 'csv_header'] + $c);
        self::series('Bio-Rad', ['CFX96', 'CFX Opus 96'], ['notes' => 'Export the result table as CSV (barcode, code, value).'] + ['iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'cs' => 'csv_header'] + $c);
        self::series('Applied Biosystems / Thermo', ['7500 Real-Time PCR', 'QuantStudio 5'], ['pop' => 1] + ['iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'cs' => 'csv_header'] + $c);
    }

    private static function elisa(): void
    {
        $c = ['cat' => 'elisa', 'fam' => 'other', 'iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'rows' => fn () => CodeSets::elisa(), 'cs' => 'csv_header', 'pop' => 2,
            'notes' => 'ELISA readers report optical density; the LIS needs the calculated result (cut-off index S/CO and the Reactive / Non-reactive call). Use the reader software to export a CSV with columns barcode,code,value[,unit,flag] after its own cut-off calculation.'];
        self::series('Bio-Rad', ['iMark', 'PR 4100', 'Evolis Twin Plus'], ['pop' => 2] + $c);
        self::series('Thermo Fisher', ['Multiskan FC', 'Multiskan GO', 'Multiskan SkyHigh'], $c);
        self::series('BioTek / Agilent', ['ELx800', 'ELx808', 'Epoch 2', 'Synergy H1'], ['pop' => 2] + $c);
        self::series('Tecan', ['Sunrise', 'Infinite F50'], ['pop' => 1] + $c);
        self::series('Rayto / Mindray / Awareness', ['Rayto RT-2100C', 'Mindray MR-96A', 'Awareness Stat Fax 2100'], ['pop' => 2] + $c);
        self::series('Washers (no result output)', ['BioTek ELx50 washer', 'BioTek ELx405 washer', 'Bio-Rad PW 40 washer', 'Thermo Wellwash 4 MK2'], $c + ['has_results' => false, 'rows' => [], 'pop' => 1, 'notes' => 'A plate washer has no result output: nothing to connect. Listed so staff can see it is not an analyzer link; connect the plate reader instead.']);
    }

    private static function imaging(): void
    {
        $ecg = ['cat' => 'imaging', 'fam' => 'ecg', 'iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'rows' => [], 'isup' => 'file_drop', 'imgs' => [['ECG', 'ecg', 'ECG strip']], 'cs' => 'image_file', 'pop' => 2, 'has_results' => false,
            'notes' => 'Image only. Export or print the ECG as JPEG/PNG into the drop folder, named <order number>.jpg. PDF export and DICOM are not read by this LIS (see docs/analyzers.md).'];
        self::series('GE Healthcare', ['MAC 600', 'MAC 2000', 'MAC 5500 HD', 'MAC 800'], ['pop' => 3] + $ecg);
        self::series('Philips', ['PageWriter TC30', 'PageWriter TC50', 'PageWriter TC70'], $ecg);
        self::series('Schiller', ['CARDIOVIT AT-1', 'CARDIOVIT AT-2', 'CARDIOVIT AT-102 plus', 'CARDIOVIT AT-10 plus'], $ecg);
        self::series('Nihon Kohden', ['Cardiofax ECG-1250', 'Cardiofax S ECG-2550'], $ecg);
        self::series('Edan / Contec / BPL', ['Edan SE-1200', 'Contec ECG-300G', 'BPL Cardiart 6208', 'Biocare ECG-300'], ['pop' => 2] + $ecg);

        $us = ['cat' => 'imaging', 'fam' => 'ultrasound', 'iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'rows' => [], 'isup' => 'file_drop', 'imgs' => [['US', 'ultrasound', 'Ultrasound frame']], 'cs' => 'image_file', 'pop' => 2, 'has_results' => false,
            'notes' => 'Image only. Export key frames as JPEG/PNG (USB or the machine\'s network share) into the drop folder named <order number>.jpg. DICOM storage/worklist is not implemented here: if the machine only offers DICOM, use a converter such as Orthanc with a JPEG export script.'];
        self::series('GE Healthcare', ['LOGIQ P5', 'LOGIQ P7', 'LOGIQ e', 'LOGIQ F8', 'Voluson E8', 'Vivid iq'], ['pop' => 3] + $us);
        self::series('Mindray', ['DC-N3', 'DC-70', 'DC-8', 'Z60', 'DP-10'], ['pop' => 3] + $us);
        self::series('Philips', ['Affiniti 50', 'HD7', 'HD11 XE', 'CX50'], $us);
        self::series('Samsung / Sonoscape / Esaote / Siemens / Canon', ['Samsung HS40', 'Sonoscape S8', 'Sonoscape E2', 'Esaote MyLab', 'Siemens ACUSON X300', 'Canon Aplio i700'], $us);
        self::series('Generic', ['Microscope camera (Motic / Olympus / Optika)'], ['cat' => 'imaging', 'fam' => 'microscope', 'iface' => 'file', 'tr' => 'file', 'dir' => 'uni', 'rows' => [], 'isup' => 'file_drop', 'imgs' => [['MICRO', 'microscope', 'Microscope capture']], 'cs' => 'image_file', 'has_results' => false, 'pop' => 2,
            'notes' => 'Image only. Save captures as JPEG/PNG into the drop folder named <sample barcode>.jpg (or __microscope.jpg).']);
    }

    private static function generic(): void
    {
        $g = ['cat' => 'generic', 'fam' => 'other', 'pop' => 3, 'cs' => 'lab_defined', 'rows' => []];
        self::$out[] = self::generic1('generic-hl7', 'Any analyzer (HL7 over TCP)', 'hl7', 'tcp', $g, 'Choose this for any analyzer that can send HL7 ORU^R01 over TCP/IP; start with an empty map and use "Map missing codes" after the first test messages.');
        self::$out[] = self::generic1('generic-astm', 'Any analyzer (ASTM E1394 over TCP)', 'astm', 'tcp', $g, 'Any analyzer with an ASTM E1381/E1394 LAN interface.');
        self::$out[] = self::generic1('generic-serial-astm', 'Any RS-232 analyzer (ASTM) via serial-to-TCP gateway', 'astm', 'serial', $g, 'See docs/analyzers.md: the serial bridge. 9600 baud 8N1 is the usual start; check the manual.');
        self::$out[] = self::generic1('generic-serial-hl7', 'Any RS-232 analyzer (HL7) via serial-to-TCP gateway', 'hl7', 'serial', $g, 'HL7 over RS-232 with a gateway. Some serial HL7 machines do not use the MLLP wrapper: choose the gateway option that adds it.');
        self::$out[] = self::generic1('generic-csv', 'Any analyzer or software that exports CSV', 'file', 'file', $g, 'CSV with the header barcode,code,value[,unit,flag,run_id] dropped into the instrument inbox folder.');
        self::$out[] = self::generic1('generic-db-export', 'Analyzer software with a database or report export (no live link)', 'file', 'db', $g, 'For machines whose PC software stores results in a database or only prints: schedule a small export (CSV) of new results into the inbox folder. Never let the LIS read the analyzer PC database directly.');
    }

    /** @param array<string, mixed> $g */
    private static function generic1(string $key, string $model, string $iface, string $tr, array $g, string $notes): array
    {
        return ['key' => $key, 'vendor' => 'Generic', 'model' => $model, 'aliases' => 'other not listed unknown custom', 'category' => 'generic', 'family' => 'other', 'interface_type' => $iface, 'transport' => $tr, 'direction' => 'uni', 'baud' => $tr === 'serial' ? 9600 : null,
            'serial_format' => $tr === 'serial' ? '8N1' : null, 'code_style' => 'lab_defined', 'code_map' => [], 'images' => [], 'image_support' => 'none', 'has_results' => true, 'setup_extra' => [], 'notes' => $notes, 'units_note' => null, 'popularity' => 3, 'links' => $tr === 'serial' ? VendorLinks::for('Generic', 'serial', 'generic') : []];
    }
}
