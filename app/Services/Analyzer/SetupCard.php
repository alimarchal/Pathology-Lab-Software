<?php

namespace App\Services\Analyzer;

use App\Models\Catalog\AnalyzerMachineModel;
use App\Models\Inventory\Instrument;

/** The plain-language "what to set on the machine" card for one library model, filled with this instrument's real port and IP. */
class SetupCard
{
    /** @return array<string, mixed> */
    public function build(AnalyzerMachineModel $m, ?Instrument $i = null, ?string $serverHost = null): array
    {
        $port = $i?->tcp_port;
        $steps = [];
        $kv = [];
        $add = function (string $label, string $value) use (&$kv) {
            $kv[] = ['label' => $label, 'value' => $value];
        };

        if (! $m->has_results) {
            $steps[] = $m->images !== [] ? 'This device only produces pictures. Save or export each picture as JPEG or PNG into the instrument inbox folder, named with the order number (for example 2601-000123.jpg).' : 'This device has no result output. Nothing to connect.';
        } elseif ($m->transport === 'file' || $m->transport === 'db') {
            $steps[] = 'Set the analyzer software to export results as a CSV file into the instrument inbox folder (share it write-only with the analyzer PC).';
            $steps[] = 'CSV columns, first row exactly: barcode,code,value,unit,flag (unit and flag may be empty).';
            $add('CSV header', 'barcode,code,value,unit,flag');
            $add('Folder', $i ? 'See the Connection tab of this instrument for the exact inbox path' : 'Shown after the instrument is created');
        } else {
            $proto = $m->interface_type === 'hl7' ? 'HL7 v2.x (ORU^R01 results)' : 'ASTM E1394 / LIS2-A2 (E1381 low-level handshake)';
            $steps[] = 'On the analyzer open the LIS / host communication settings (the name varies: Interface, Host, LIS, Communication).';
            $add('Protocol', $proto);
            $add('Result sending', 'Automatic after each run (or press Send)');
            $add('Host query / order download', 'OFF. This LIS only receives results; the analyzer must not wait for an answer to a query.');
            if ($m->transport === 'serial') {
                $steps[] = 'This analyzer connects with a serial (RS-232) cable. Plug it into a serial-to-TCP gateway (see docs/analyzers.md, Serial bridge) and configure the gateway as a TCP client to this server.';
                $add('Serial settings on the analyzer', ($m->baud ?? 9600).' baud, '.$this->serial((string) $m->serial_format).' (confirm in the analyzer manual)');
                $add('Gateway role', 'TCP client');
                $add('Gateway server address', ($serverHost ?? 'your LIS server IP').' port '.($port ?? 'shown after creating'));
                $add('Gateway serial settings', 'Same baud rate and format as the analyzer; no flow control unless the manual says so');
            } else {
                $add('Connection', 'TCP/IP, the analyzer connects to the LIS (client)');
                $add('LIS server IP', $serverHost ?? 'your LIS server IP');
                $add('LIS server port', $port !== null ? (string) $port : 'shown after creating');
            }
            $add($m->interface_type === 'hl7' ? 'Frame' : 'Checksum', $m->interface_type === 'hl7' ? 'MLLP (start 0x0B, end 0x1C 0x0D): usually the default' : 'ON (frames numbered 1-7, checksum, 240 characters per frame)');
            $add('Character set', 'ASCII or UTF-8 (avoid GBK / local code pages)');
            $add('LIS / host ID', $i?->code ?? 'the instrument code you choose');
            $add('Sample ID', 'Must be the tube barcode (or order number). Turn on the analyzer barcode reader or type the sample number exactly.');
            $add('Allowed IP on this server', $i?->tcp_allowed_ips ?: 'the analyzer or gateway IP address (required)');
        }
        foreach ($m->setup_extra as $extra) {
            $steps[] = $extra;
        }

        $warnings = array_values(array_filter([
            $m->direction === 'bi' ? 'This machine supports two-way communication (worklist). This LIS currently receives results only, so keep host query / order download switched off and enter the test selection on the analyzer or by barcode.' : null,
            $m->units_note, $m->notes,
        ]));

        return ['title' => $m->vendor.' '.$m->model, 'flow' => $this->flow($m, $i, $serverHost), 'software' => $this->software($m), 'steps' => $steps, 'settings' => $kv, 'warnings' => $warnings, 'verify' => (string) $m->verify_note, 'transport' => $m->transport, 'protocol' => $m->interface_type, 'port' => $port, 'baud' => $m->baud,
            'serial_format' => $m->serial_format, 'server_host' => $serverHost, 'links' => $m->links, 'images' => $m->image_support, 'direction' => $m->direction];
    }

    private function serial(string $f): string
    {
        return preg_match('/^(\d)([NEO])(\d)$/', $f, $x) ? "{$x[1]} data bits, ".['N' => 'no', 'E' => 'even', 'O' => 'odd'][$x[2]]." parity, {$x[3]} stop bit" : '8 data bits, no parity, 1 stop bit';
    }

    /**
     * What (if anything) must be installed outside this LIS. Everything else (parsing, mapping, serial bridge, folder watcher, connection check) is built in.
     *
     * @return list<array{name: string, why: string, url: ?string, status: string}>
     */
    private function software(AnalyzerMachineModel $m): array
    {
        $out = [];
        if ($m->transport === 'serial') {
            $out[] = ['name' => 'USB-to-serial driver (only if you use a USB adapter): FTDI or Prolific, whichever chip your adapter has', 'why' => 'Windows needs it to show a COM port', 'url' => 'https://ftdichip.com', 'status' => 'unchecked'];
            $out[] = ['name' => 'Prolific USB-serial driver (alternative chip)', 'why' => 'Same purpose, for Prolific-based adapters', 'url' => 'https://www.prolific.com.tw', 'status' => 'unchecked'];
        }
        if ($m->category === 'imaging') {
            $out[] = ['name' => 'Orthanc (only if the machine can export DICOM only)', 'why' => 'Converts DICOM to JPEG for the drop folder', 'url' => 'https://www.orthanc-server.com', 'status' => 'unchecked'];
        }

        return $out;
    }

    /** @return list<array{key: string, kind: string, title: string, values: list<array{label: string, value: string}>, checks: list<string>}> */
    private function flow(AnalyzerMachineModel $m, ?Instrument $i, ?string $host): array
    {
        $kv = fn (array $pairs) => array_map(fn ($l, $v) => ['label' => $l, 'value' => (string) $v], array_keys($pairs), array_values($pairs));
        $port = $i?->tcp_port !== null ? (string) $i->tcp_port : 'set when created';
        $proto = $m->interface_type === 'hl7' ? 'HL7 v2.x' : ($m->interface_type === 'astm' ? 'ASTM E1394' : 'CSV / pictures');
        $steps = [];

        $steps[] = ['key' => 'analyzer', 'kind' => 'analyzer', 'title' => $m->vendor.' '.$m->model, 'checks' => ['last_message'], 'values' => $kv($m->has_results || $m->images !== [] ? [
            'Protocol' => $proto, 'Send results' => 'Automatically after each run', 'Host query' => 'OFF', 'Sample ID' => 'Tube barcode / order number'] : ['Output' => 'none (no results)'])];
        if (! $m->has_results && $m->images === []) {
            return $steps;
        }

        if ($m->transport === 'file' || $m->transport === 'db') {
            $steps[] = ['key' => 'link', 'kind' => 'folder', 'title' => 'Shared inbox folder', 'checks' => ['inbox'], 'values' => $kv(['Export format' => $m->category === 'imaging' ? 'JPEG or PNG, named <order number>.jpg' : 'CSV: barcode,code,value,unit,flag', 'Folder' => 'Shown on the instrument Connection tab'])];
            $steps[] = ['key' => 'lis', 'kind' => 'lis', 'title' => 'Our LIS: folder watcher', 'checks' => ['interface'], 'values' => $kv(['Command' => 'php artisan analyzer:watch', 'Instrument code' => $i?->code ?? 'chosen in the wizard'])];
        } else {
            if ($m->transport === 'serial') {
                $steps[] = ['key' => 'link', 'kind' => 'cable', 'title' => 'RS-232 cable', 'checks' => [], 'values' => $kv(['Baud' => $m->baud ?? 9600, 'Format' => $m->serial_format ?? '8N1', 'Flow control' => 'none', 'Cable' => 'straight or null-modem: see the analyzer manual'])];
                $steps[] = ['key' => 'bridge', 'kind' => 'gateway', 'title' => 'Serial bridge (built in)', 'checks' => [], 'values' => $kv(['Run on the PC with the cable' => 'php artisan analyzer:serial-bridge COM3 '.($i?->tcp_port ?? '<port>').' --baud='.($m->baud ?? 9600).' --format='.($m->serial_format ?? '8N1'), 'Or hardware' => 'serial-to-TCP gateway, TCP client to the LIS port'])];
            } else {
                $steps[] = ['key' => 'link', 'kind' => 'network', 'title' => 'Network cable (TCP/IP)', 'checks' => [], 'values' => $kv(['Analyzer is the' => 'client', 'LIS server IP' => $host ?? 'your LIS server IP', 'LIS server port' => $port, 'Analyzer IP' => $i?->tcp_allowed_ips ?: 'enter in the wizard'])];
            }
            $steps[] = ['key' => 'lis', 'kind' => 'lis', 'title' => 'Our LIS: listener', 'checks' => ['interface', 'port', 'listener', 'allowed_ips'], 'values' => $kv(['Port' => $port, 'Allowed IP' => $i?->tcp_allowed_ips ?: 'required', 'LIS / host ID' => $i?->code ?? 'chosen in the wizard', 'Character set' => 'ASCII / UTF-8'])];
        }
        $steps[] = ['key' => 'mapping', 'kind' => 'mapping', 'title' => 'Code mapping', 'checks' => ['maps'], 'values' => $kv(['Template' => count($m->code_map).' codes', 'Missing codes' => 'use "Map missing codes"'])];
        $steps[] = ['key' => 'sheet', 'kind' => 'sheet', 'title' => 'Result sheet', 'checks' => ['mode'], 'values' => $kv(['Mode' => $i?->analyzer_mode ?? 'manual only (start here)', 'Then' => 'switch to review, then direct'])];

        return $steps;
    }
}
