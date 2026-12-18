<?php

namespace App\Services\Analyzer;

/** Builds a small, synthetic result message in the instrument's protocol. Used by the "Send sample message" simulator and by the tests. */
final class SampleMessageBuilder
{
    /** typical adult values by catalog parameter code (only to make the simulator read naturally) */
    private const TYPICAL = [
        'HB' => '13.8', 'WBC' => '7.2', 'RBC' => '4.9', 'HCT' => '41.5', 'MCV' => '86.0', 'MCH' => '29.1', 'MCHC' => '33.8', 'PLT' => '254', 'RDWCV' => '13.2', 'RDWSD' => '42.1', 'MPV' => '9.8', 'PDW' => '12.4', 'PLTCRIT' => '0.25',
        'NEUP' => '58.0', 'LYMP' => '31.0', 'MONP' => '6.0', 'EOSP' => '4.0', 'BASP' => '1.0', 'NEUA' => '4.2', 'LYMA' => '2.2', 'MONA' => '0.4', 'EOSA' => '0.3', 'BASA' => '0.1',
        'FBS' => '92', 'UREA' => '28', 'BUN' => '13', 'CREAT' => '0.9', 'URIC' => '5.1', 'TBIL' => '0.8', 'DBIL' => '0.2', 'ALT' => '24', 'AST' => '22', 'ALP' => '88', 'GGT' => '26', 'TP' => '7.1', 'ALB' => '4.3', 'TC' => '176', 'TG' => '112', 'HDL' => '48', 'LDL' => '104',
        'CA' => '9.4', 'PHOS' => '3.6', 'MG' => '2.0', 'FE' => '95', 'TIBC' => '320', 'CK' => '110', 'CKMB' => '12', 'LDH' => '180', 'AMY' => '60', 'LIP' => '32', 'CRP' => '3.2', 'HBA1C' => '5.6', 'HBA1CI' => '38', 'EAG' => '114', 'HCVI' => '0.35', 'DENM' => '0.4', 'COV-R' => 'NOT DETECTED', 'GXP-MTB' => 'NOT DETECTED', 'GXP-RIF' => 'NOT DETECTED', 'HCVQ-V' => '0', 'HBVQ-V' => '0', 'BC-GRO' => 'No growth', 'BC-ORG' => 'None',
        'TSH' => '2.1', 'FT4' => '1.2', 'FT3' => '3.1', 'T3' => '1.1', 'T4' => '8.0', 'NA' => '140', 'K' => '4.2', 'CL' => '103', 'HCO3' => '25', 'PT-PAT' => '13.2', 'INR' => '1.0', 'APTTT' => '31.5', 'ESR' => '12', 'PH' => '7.40', 'PCO2' => '40', 'PO2' => '95',
    ];

    /** @param  list<array{0: string, 1: string, 2: ?string, 3: ?string}>  $rows  [code, value, unit, flag] */
    public function build(string $protocol, string $barcode, array $rows, string $sender = 'ANALYZER', string $control = 'SIM0001'): string
    {
        return match ($protocol) {
            'hl7' => $this->hl7($barcode, $rows, $sender, $control),
            'astm' => $this->astm($barcode, $rows, $sender, $control),
            default => $this->csv($barcode, $rows),
        };
    }

    public function typical(string $parameterCode): string
    {
        $c = strtoupper($parameterCode);
        if (isset(self::TYPICAL[$c])) {
            return self::TYPICAL[$c];
        }

        return match (true) {
            $c === 'UR-PH' => '6.0', $c === 'UR-SG' => '1.015', str_starts_with($c, 'UR-') => 'NEG', in_array($c, ['HBSAG', 'ANTIHCV', 'HIV'], true) => '0.21', default => '1.0',
        };
    }

    private function hl7(string $barcode, array $rows, string $sender, string $control): string
    {
        $lines = ['MSH|^~\\&|'.$this->t($sender).'|LAB|LIS|LAB|'.date('YmdHis').'||ORU^R01|'.$control.'|P|2.5', 'PID|1||SIM-PATIENT', 'OBR|1||'.$barcode.'|PANEL'];
        foreach ($rows as $i => [$code, $value, $unit, $flag]) {
            $type = is_numeric($value) ? 'NM' : 'ST';
            $lines[] = 'OBX|'.($i + 1).'|'.$type.'|'.$this->t($code).'||'.$this->t($value).'|'.$this->t((string) $unit).'|||'.$this->t((string) $flag).'|||F';
        }

        return implode("\r", $lines);
    }

    private function astm(string $barcode, array $rows, string $sender, string $control): string
    {
        $lines = ['H|\\^&||'.$control.'|'.$this->t($sender).'|||||||P|1|'.date('YmdHis'), 'P|1||SIM-PATIENT', 'O|1|'.$barcode.'||^^^PANEL|R'];
        foreach ($rows as $i => [$code, $value, $unit, $flag]) {
            $lines[] = 'R|'.($i + 1).'|^^^'.$this->t($code).'|'.$this->t($value).'|'.$this->t((string) $unit).'||'.$this->t((string) $flag).'||F';
        }
        $lines[] = 'L|1|N';

        return implode("\r", $lines)."\r";
    }

    private function csv(string $barcode, array $rows): string
    {
        $out = ['barcode,code,value,unit,flag'];
        foreach ($rows as [$code, $value, $unit, $flag]) {
            $out[] = implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', [$barcode, $code, $value, $unit, $flag]));
        }

        return implode("\n", $out)."\n";
    }

    /** keep separators out of values */
    private function t(string $v): string
    {
        return str_replace(['|', '^', '~', '\\', '&', "\r", "\n"], ' ', $v);
    }
}
