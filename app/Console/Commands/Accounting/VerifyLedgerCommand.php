<?php

namespace App\Console\Commands\Accounting;

use App\Models\Company;
use App\Services\Accounting\LedgerChainService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class VerifyLedgerCommand extends Command
{
    protected $signature = 'accounting:verify-ledger {company? : company id or slug (default: every company)}';

    protected $description = 'Verify the SHA-256 hash chain, balance and sequence of every posted journal entry. Exit code 1 when anything was tampered with.';

    public function handle(LedgerChainService $chain, CurrentTenant $tenant): int
    {
        $arg = $this->argument('company');
        $companies = $tenant->withoutTenancy(fn () => Company::query()->when($arg, fn ($q) => Str::isUuid($arg) ? $q->where('id', $arg)->orWhere('slug', $arg) : $q->where('slug', $arg))->orderBy('name')->get());
        $failed = false;

        foreach ($companies as $company) {
            $result = $chain->verify($company->id);
            $this->line("{$company->name}: {$result['checked']} entries, head seq {$result['head_seq']}".($result['head_hash'] ? ", head hash {$result['head_hash']}" : ''));

            foreach ($result['problems'] as $problem) {
                $this->error('  '.$problem);
                $failed = true;
            }
        }

        $this->line($failed ? 'LEDGER VERIFICATION FAILED' : 'Ledger verified: every chain is intact.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
