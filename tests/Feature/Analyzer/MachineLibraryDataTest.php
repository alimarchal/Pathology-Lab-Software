<?php

namespace Tests\Feature\Analyzer;

use App\Services\Analyzer\AstmE1394Parser;
use App\Services\Analyzer\CsvResultParser;
use App\Services\Analyzer\Hl7OruR01Parser;
use App\Services\Analyzer\MachineDocs;
use App\Services\Analyzer\SampleMessageBuilder;
use App\Support\Analyzer\Library\Machines;
use Tests\TestCase;

/** The curated machine library as data (no database): coverage, honesty, and parse proof per protocol family with synthetic messages. */
class MachineLibraryDataTest extends TestCase
{
    private function parser(string $protocol)
    {
        return match ($protocol) {
            'hl7' => new Hl7OruR01Parser, 'astm' => new AstmE1394Parser, default => new CsvResultParser
        };
    }

    public function test_library_covers_every_requested_category_and_vendor(): void
    {
        $all = collect(Machines::all());
        $this->assertGreaterThanOrEqual(300, $all->count());
        foreach (['hematology', 'chemistry', 'immunoassay', 'electrolyte', 'coagulation', 'urine', 'hba1c', 'blood_gas', 'esr', 'microbiology', 'molecular', 'elisa', 'imaging', 'generic'] as $cat) {
            $this->assertGreaterThan(4, $all->where('category', $cat)->count(), $cat);
        }
        $vendors = $all->pluck('vendor')->unique()->all();
        foreach (['Sysmex', 'Mindray', 'Beckman Coulter', 'Abbott', 'Horiba', 'Erba / Transasia', 'URIT', 'Dymind', 'Diatron', 'Roche', 'Siemens', 'Dirui', 'Rayto', 'Biosystems', 'Snibe', 'DiaSorin', 'Tosoh', 'bioMerieux', 'Medica', 'Stago', 'Bio-Rad', 'Radiometer', 'BD', 'Cepheid', 'Thermo Fisher', 'GE Healthcare', 'Arkray', 'Vital Scientific / ELITech'] as $v) {
            $this->assertContains($v, $vendors, $v);
        }
        $models = $all->map(fn ($m) => $m['vendor'].' '.$m['model'])->all();
        foreach (['Sysmex XN-1000', 'Sysmex XP-300', 'Sysmex KX-21', 'Mindray BC-5000', 'Beckman Coulter DxH 800', 'Roche cobas c 311', 'Roche cobas e 411', 'Abbott ARCHITECT c4000', 'Abbott ARCHITECT i1000SR', 'Siemens IMMULITE 2000', 'Snibe Maglumi 800',
            'Mindray CL-2000i', 'Mindray BS-480', 'Medica EasyLyte', 'Stago STA Compact Max', 'Dirui H-500', 'Bio-Rad D-10', 'Tosoh HLC-723 G8', 'Radiometer ABL800 FLEX', 'bioMerieux VITEK 2 Compact', 'BD Phoenix M50', 'Cepheid GeneXpert GX-IV (4 module)',
            'Bio-Rad iMark', 'BioTek / Agilent ELx800', 'GE Healthcare MAC 2000', 'Mindray DC-N3', 'Beckman Coulter AU680', 'Erba / Transasia XL 640'] as $want) {
            $this->assertContains($want, $models, $want);
        }
    }

    public function test_every_row_is_well_formed_unique_and_makes_no_certification_claim(): void
    {
        $keys = [];
        foreach (Machines::all() as $m) {
            $this->assertArrayNotHasKey($m['key'], $keys, 'duplicate key');
            $keys[$m['key']] = true;
            $this->assertContains($m['interface_type'], ['hl7', 'astm', 'file'], $m['key']);
            $this->assertContains($m['transport'], ['tcp', 'serial', 'file', 'db'], $m['key']);
            $this->assertContains($m['direction'], ['uni', 'bi'], $m['key']);
            $this->assertSame($m['transport'] === 'serial', $m['baud'] !== null, $m['key'].' baud only for serial');
            $this->assertSame($m['interface_type'] === 'file', in_array($m['transport'], ['file', 'db'], true), $m['key'].' transport matches interface');
            $this->assertStringNotContainsStringIgnoringCase('certified by', (string) $m['notes'], $m['key']);
            $this->assertLessThanOrEqual(4, count($m['links']), $m['key']);
            foreach ($m['links'] as $l) {
                $this->assertStringStartsWith('https://', $l['url']);
                $this->assertContains($l['status'], ['checked', 'unchecked']);
            }
            $seen = [];
            foreach ($m['code_map'] as [$code, $param, , $mult]) {
                $this->assertNotContains(strtoupper($code), $seen, $m['key'].' duplicate code '.$code);
                $seen[] = strtoupper($code);
                $this->assertNotEquals(0, $mult);
                $this->assertMatchesRegularExpression('/^[A-Z0-9][A-Z0-9\-]*$/', $param, $m['key']);
            }
            if ($m['has_results'] && $m['category'] !== 'generic') {
                $this->assertNotEmpty($m['code_map'], $m['key'].' needs a mapping template');
            }
        }
    }

    public function test_every_model_produces_a_message_its_parser_reads_back_code_for_code(): void
    {
        $b = new SampleMessageBuilder;
        $families = [];
        foreach (Machines::all() as $m) {
            if ($m['code_map'] === []) {
                continue;
            }
            $rows = array_map(fn ($r) => [$r[0], $b->typical($r[1]), 'u', null], $m['code_map']);
            $parsed = $this->parser($m['interface_type'])->parse($b->build($m['interface_type'], 'TUBE-001', $rows, $m['vendor'].' '.$m['model']));
            $this->assertSame(array_column($rows, 0), array_map(fn ($r) => $r->code, $parsed->results), $m['key']);
            $this->assertSame('TUBE-001', $parsed->firstBarcode(), $m['key']);
            $families[$m['family'].'/'.$m['interface_type']] = true;
        }
        foreach (['haematology_5part/astm', 'haematology_5part/hl7', 'haematology_3part/astm', 'haematology_3part/hl7', 'biochemistry/astm', 'biochemistry/hl7', 'immunoassay/astm', 'immunoassay/hl7', 'electrolyte/astm', 'coagulation/astm', 'urine_strip/astm', 'urine_sediment/astm', 'blood_gas/astm', 'other/astm', 'other/file', 'immunoassay/file'] as $f) {
            $this->assertArrayHasKey($f, $families, $f.' family has no profile');
        }
    }

    public function test_fixture_files_parse_and_every_code_is_in_a_library_profile_of_that_family(): void
    {
        $dir = base_path('tests/Fixtures/analyzers');
        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        $this->assertGreaterThanOrEqual(12, count($manifest));
        $library = collect(Machines::all());
        foreach ($manifest as $file => $meta) {
            $parsed = $this->parser($meta['protocol'])->parse((string) file_get_contents($dir.'/'.$file));
            $this->assertSame($meta['codes'], array_map(fn ($r) => $r->code, $parsed->results), $file);
            $this->assertSame($meta['barcode'], $parsed->firstBarcode(), $file);
            $known = $library->where('family', $meta['family'])->where('interface_type', $meta['protocol'])->flatMap(fn ($m) => array_map(fn ($r) => strtoupper($r[0]), $m['code_map']))->all();
            foreach ($meta['codes'] as $code) {
                $this->assertContains(strtoupper($code), $known, "$file: $code is not in any {$meta['family']}/{$meta['protocol']} library profile");
            }
        }
    }

    public function test_sysmex_style_astm_codes_with_four_carets_are_read(): void
    {
        $parsed = (new AstmE1394Parser)->parse("H|\\^&|||XN-1000\rO|1|S1\rR|1|^^^^WBC^1|7.2|10*3/uL||N||F\rL|1|N\r");
        $this->assertSame('WBC', $parsed->results[0]->code);
    }

    public function test_the_generated_machine_list_document_is_up_to_date(): void
    {
        $this->assertSame(MachineDocs::render(), (string) file_get_contents(base_path('docs/analyzer-machines.md')), 'run: php artisan analyzer:library-docs');
    }
}
