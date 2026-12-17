<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Messaging\WhatsAppSetting;
use App\Services\Messaging\WhatsApp\Diagnostics;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class WhatsAppCheckCommand extends Command
{
    protected $signature = 'whatsapp:check {--company= : company id whose template mapping is checked (default: the first company)} {--offline : only check .env, do not call Meta}';

    protected $description = 'Verify the WhatsApp Cloud API setup: .env keys, token, phone number, business account, webhook and template approval. Prints exactly what is missing.';

    public function handle(CurrentTenant $tenant, Diagnostics $diagnostics): int
    {
        $companyId = $this->option('company') ?: $tenant->withoutTenancy(fn () => Company::query()->orderBy('created_at')->value('id'));

        $result = $companyId === null
            ? $diagnostics->run(new WhatsAppSetting(['templates' => []]), network: ! $this->option('offline'))
            : $tenant->runAs((string) $companyId, null, fn () => $diagnostics->run(network: ! $this->option('offline')));

        $this->newLine();
        $this->line('<options=bold>WhatsApp Cloud API check</>');
        $this->newLine();

        foreach ($result['checks'] as $c) {
            $tag = match ($c['state']) {
                'ok' => '<fg=green>[ OK ]</>', 'warn' => '<fg=yellow>[WARN]</>', 'fail' => '<fg=red>[FAIL]</>', default => '<fg=gray>[skip]</>',
            };
            $this->line(sprintf(' %s %-34s %s', $tag, $c['label'], $c['detail']));

            if ($c['fix'] !== null && in_array($c['state'], ['fail', 'warn'], true)) {
                $this->line('        -> '.$c['fix']);
            }
        }

        if ($result['templates'] !== []) {
            $this->newLine();
            $this->table(['Message', 'Lang', 'Template name', 'Code', 'Status'], collect($result['templates'])->map(fn ($t) => [$t['purpose'], $t['locale'], $t['name'], $t['language'], $t['status'].($t['reason'] && $t['reason'] !== 'NONE' ? ' ('.$t['reason'].')' : '')])->all());
        }

        $this->newLine();

        if ($result['missing'] !== []) {
            $this->error('Missing in .env: '.implode(', ', $result['missing']));
        }

        if ($result['connected']) {
            $this->info('WhatsApp is connected. Messages are sent through the Cloud API.');

            return self::SUCCESS;
        }

        $this->warn('WhatsApp is NOT fully connected. The app keeps using the wa.me click-to-chat link until the items marked FAIL are fixed.');

        return self::FAILURE;
    }
}
