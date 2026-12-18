<?php

namespace App\Services\Analyzer;

use App\Models\Inventory\Instrument;
use App\Services\Lab\LabAudit;
use Illuminate\Support\Facades\DB;

/** "Test connection": a plain-language checklist of everything this server can know about the link (nothing is sent to the analyzer). */
class ConnectionTester
{
    public function __construct(private PortProbe $probe, private LabAudit $audit) {}

    /** @return array{status: string, checks: list<array{key: string, status: string, title: string, fix: ?string}>} */
    public function run(Instrument $i): array
    {
        $checks = [];
        $add = function (string $key, string $status, string $title, ?string $fix = null) use (&$checks) {
            $checks[] = compact('key', 'status', 'title', 'fix');
        };

        $type = (string) $i->interface_type;
        if ($type === 'none') {
            $add('interface', 'fail', 'No interface type is set.', 'Edit the instrument and choose HL7, ASTM or file.');
        } else {
            $add('interface', 'ok', 'Interface type: '.strtoupper($type).'.');
        }

        if (in_array($type, ['hl7', 'astm'], true)) {
            if ($i->tcp_port === null) {
                $add('port', 'fail', 'No listener port is set for this instrument.', 'Set a port between 1024 and 65535 on the Connection tab.');
            } else {
                $add('port', 'ok', 'Listener port '.$i->tcp_port.' is reserved for this instrument.');
                $open = $this->probe->isOpen((int) $i->tcp_port);
                $open ? $add('listener', 'ok', 'The listener is running and accepting connections on port '.$i->tcp_port.'.')
                    : $add('listener', 'fail', 'Nothing is listening on port '.$i->tcp_port.' on this server.', 'Start the listener: "php artisan analyzer:listen" (or the pathlab-analyzer service, see docs/analyzers.md).');
            }
            if (trim((string) $i->tcp_allowed_ips) === '') {
                config('analyzer.listen.allow_any_ip')
                    ? $add('allowed_ips', 'warn', 'No allowed IP is set; any address may connect (allowed by configuration).', 'Enter the analyzer or gateway IP address.')
                    : $add('allowed_ips', 'fail', 'No allowed IP address is set: the listener refuses every connection.', 'Enter the IP address of the analyzer (or of its serial gateway) on the Connection tab.');
            } else {
                $add('allowed_ips', 'ok', 'Allowed addresses: '.$i->tcp_allowed_ips.'.');
            }
        } elseif ($type === 'file') {
            $inbox = DropFolder::inbox($i);
            $inbox !== null && is_dir($inbox)
                ? $add('inbox', 'ok', 'The inbox folder exists.')
                : $add('inbox', 'warn', 'The inbox folder has not been created yet.', 'Run "php artisan analyzer:watch --init" and share the inbox folder with the analyzer PC.');
        }

        $maps = (int) DB::table('analyzer_test_maps')->forCompany()->where('instrument_id', $i->id)->where('is_active', true)->count();
        $maps > 0 || $i->image_kind !== null
            ? $add('maps', 'ok', $maps.' code(s) are mapped to catalog parameters.')
            : $add('maps', 'warn', 'No codes are mapped yet, so values would wait in the review queue as "unmapped".', 'Use "Map missing codes" or add codes on the instrument page.');

        $mode = $i->analyzer_mode ?? 'department default';
        $add('mode', $mode === 'off' ? 'warn' : 'ok', 'Result handling: '.str_replace('_', ' ', (string) $mode).'.', $mode === 'off' ? 'The instrument is switched off: messages are logged but never applied.' : null);

        $i->last_message_at !== null
            ? $add('last_message', 'ok', 'Last message received '.$i->last_message_at->diffForHumans().'.')
            : $add('last_message', 'warn', 'No message has been received from this instrument yet.', 'Run a test sample on the analyzer and press Send / Transmit, then check again.');

        $status = collect($checks)->contains('status', 'fail') ? 'blocked' : (collect($checks)->contains('status', 'warn') ? 'attention' : 'ready');
        $this->audit->custom((string) $i->company_id, $i->branch_id, 'instrument_connection_tested', 'instrument', $i->id, null, ['status' => $status]);

        return ['status' => $status, 'checks' => $checks];
    }
}
