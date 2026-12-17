<?php

namespace Tests\Support;

use App\Models\Inventory\Instrument;
use App\Services\Analyzer\AnalyzerSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** A lab with one HL7 haematology analyzer (HGB, WBC mapped), one CBC-style order with its tube barcode, fake private disks. */
trait BuildsAnalyzerWorld
{
    use BuildsLabFixtures;

    private array $lab;

    private Instrument $instrument;

    private string $order;

    private string $barcode;

    protected function bootAnalyzer(string $mode = 'auto_import_direct', array $instrument = []): void
    {
        foreach (['phi', 'private', 'public_assets', 'local'] as $disk) {
            Storage::fake($disk);
        }
        config(['analyzer.drop_root' => sys_get_temp_dir().'/an-drop-'.bin2hex(random_bytes(4)), 'analyzer.drop_stable_seconds' => 0]);

        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
        $cid = $this->lab['company']->id;

        $this->instrument = $this->asSystem(function () use ($cid, $mode, $instrument) {
            $i = Instrument::factory()->state(['company_id' => $cid, 'branch_id' => $this->lab['branch']->id, 'department_id' => $this->lab['hem']->id])
                ->create($instrument + ['interface_type' => 'hl7', 'analyzer_mode' => $mode, 'api_key_id' => 'ak_sysmex01', 'api_secret' => 'top-secret-value']);
            $this->ins('analyzer_test_maps', ['company_id' => $cid, 'instrument_id' => $i->id, 'parameter_id' => $this->lab['params']['hb'], 'analyzer_code' => 'HGB', 'multiplier' => 0.1]);
            $this->ins('analyzer_test_maps', ['company_id' => $cid, 'instrument_id' => $i->id, 'parameter_id' => $this->lab['params']['wbc'], 'analyzer_code' => 'WBC', 'multiplier' => 1]);

            return $i;
        });

        [$this->order, $this->barcode] = $this->newOrder($this->lab);
    }

    /** @return array{0: string, 1: string} order id, tube barcode (Hb + WBC lines) */
    protected function newOrder(array $lab): array
    {
        $order = $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($lab, ['sex' => 'male'])->id, 'collect_now' => true,
            'items' => [['type' => 'test', 'id' => $lab['hb']->id], ['type' => 'test', 'id' => $lab['wbc']->id]]])->assertCreated()->json('data.order.id');

        return [$order, $this->asSystem(fn () => (string) DB::table('samples')->where('order_id', $order)->value('barcode'))];
    }

    protected function hl7(array $obx, ?string $barcode = null, string $control = 'M1', array $extra = []): string
    {
        $lines = ["MSH|^~\\&|XN|LAB|LIS|LAB|20260101||ORU^R01|{$control}|P|2.5", 'PID|1||P1', 'OBR|1||'.($barcode ?? $this->barcode)];
        foreach ($obx as $i => [$code, $value, $flag, $status]) {
            $lines[] = 'OBX|'.($i + 1)."|NM|{$code}||{$value}|x||{$flag}|||{$status}";
        }

        return implode("\r", [...$lines, ...$extra]);
    }

    /** OBX ED line carrying a picture (base64). */
    protected function edLine(string $code, string $bytes, string $type = 'PNG', int $n = 9): string
    {
        return "OBX|{$n}|ED|{$code}^{$code} picture||^IMAGE^{$type}^Base64^".base64_encode($bytes).'||||||F';
    }

    protected function png(int $w = 120, int $h = 80, int $shade = 40): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        $c = imagecolorallocate($im, $shade, $shade, 200);
        for ($x = 0; $x < $w; $x += 3) {
            imageline($im, $x, $h - 1, $x, (int) ($h - 1 - ($h - 4) * exp(-(($x - $w / 2) ** 2) / 900)), $c);
        }
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    protected function send(string $body, ?string $secret = null, ?int $ts = null, ?string $key = null)
    {
        $ts ??= time();
        $headers = ['X-Analyzer-Key' => $key ?? 'ak_sysmex01', 'X-Analyzer-Timestamp' => (string) $ts, 'X-Analyzer-Signature' => AnalyzerSignature::sign($secret ?? 'top-secret-value', $ts, $body), 'Accept' => 'application/json'];
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->call('POST', '/api/v1/analyzer/messages', [], [], [], $this->transformHeadersToServerVars($headers) + ['CONTENT_TYPE' => 'text/plain'], $body);
    }

    protected function results(?string $order = null)
    {
        return $this->asSystem(fn () => DB::table('results as r')->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')->where('oi.order_id', $order ?? $this->order)->get(['r.*'])->keyBy('parameter_id'));
    }

    protected function itemId(string $testKey, ?string $order = null): string
    {
        return $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $order ?? $this->order)->where('test_id', $this->lab[$testKey]->id)->value('id'));
    }

    protected function typeValue(string $paramKey, string $testKey, string $value, string $mode = 'enter'): void
    {
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$this->order}/results", ['mode' => $mode, 'entries' => [['order_item_id' => $this->itemId($testKey), 'parameter_id' => $this->lab['params'][$paramKey], 'value' => $value]]])->assertOk();
    }
}
