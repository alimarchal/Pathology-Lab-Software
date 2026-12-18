<?php

namespace App\Services\Analyzer;

use App\Models\Inventory\Instrument;
use App\Services\Lab\LabAudit;
use Illuminate\Support\Facades\DB;

/**
 * "Send sample message": builds a synthetic message from the instrument's own code map, parses it with the real parser and shows how each line
 * would be mapped. A DRY RUN: nothing is written to results, the message log or the review queue, and no network is touched.
 */
class MachineSimulator
{
    public function __construct(private SampleMessageBuilder $builder, private LabAudit $audit) {}

    /** @return array<string, mixed> */
    public function run(Instrument $instrument, bool $withUnknownCode = false): array
    {
        $protocol = (string) $instrument->interface_type;
        if (! in_array($protocol, ['hl7', 'astm', 'file'], true)) {
            return ['supported' => false, 'reason' => 'This instrument has no interface type yet. Choose HL7, ASTM or file first.'];
        }

        $maps = DB::table('analyzer_test_maps as m')->forCompany()->join('test_parameters as tp', 'tp.id', '=', 'm.parameter_id')->join('tests as t', 't.id', '=', 'tp.test_id')->leftJoin('units as u', 'u.id', '=', 'tp.unit_id')
            ->where('m.instrument_id', $instrument->id)->where('m.is_active', true)->orderBy('m.analyzer_code')->limit(60)->get(['m.analyzer_code', 'm.multiplier', 'tp.code as parameter_code', 'tp.name as parameter', 't.name as test', 'u.code as unit']);
        if ($maps->isEmpty() && ! $withUnknownCode) {
            return ['supported' => false, 'reason' => 'This instrument has no mapped codes yet, so there is nothing to simulate. Apply a profile or add codes first.'];
        }

        $barcode = 'SIM'.date('ymd').'0001';
        $rows = [];
        foreach ($maps as $m) {
            $v = $this->builder->typical((string) $m->parameter_code);
            $rows[] = [(string) $m->analyzer_code, $v, $m->unit, null];
        }
        if ($withUnknownCode) {
            $rows[] = ['XYZ99', '1.0', null, null];
        }

        $raw = $this->builder->build($protocol, $barcode, $rows, trim(($instrument->manufacturer ?? '').' '.($instrument->model ?? '')) ?: 'ANALYZER');
        $parser = match ($protocol) {
            'hl7' => new Hl7OruR01Parser, 'astm' => new AstmE1394Parser, default => new CsvResultParser
        };
        $parsed = $parser->parse($raw);

        $byCode = $maps->keyBy(fn ($m) => mb_strtoupper((string) $m->analyzer_code));
        $lines = [];
        foreach ($parsed->results as $r) {
            $m = $byCode->get(mb_strtoupper($r->code));
            $lines[] = [
                'code' => $r->code, 'value' => $r->value, 'unit' => $r->unit, 'mapped' => $m !== null, 'parameter' => $m?->parameter, 'test' => $m?->test,
                'stored_value' => $m ? $this->scale($r->value, (float) $m->multiplier) : null,
            ];
        }
        $unmapped = array_values(array_column(array_filter($lines, fn ($l) => ! $l['mapped']), 'code'));

        $this->audit->custom((string) $instrument->company_id, $instrument->branch_id, 'instrument_sample_message_simulated', 'instrument', $instrument->id, null, ['protocol' => $protocol, 'lines' => count($lines), 'unmapped' => count($unmapped)]);

        return ['supported' => true, 'protocol' => $protocol, 'barcode' => $barcode, 'raw' => $raw, 'lines' => $lines, 'mapped' => count($lines) - count($unmapped), 'unmapped' => $unmapped, 'dry_run' => true];
    }

    private function scale(string $value, float $mult): string
    {
        if (! is_numeric($value) || $mult === 1.0) {
            return $value;
        }

        return rtrim(rtrim(number_format((float) $value * $mult, 6, '.', ''), '0'), '.');
    }
}
