<?php

namespace App\Console\Commands\Accounting;

use App\Models\Company;
use App\Services\Accounting\AutoPoster;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BackfillCommand extends Command
{
    protected $signature = 'accounting:backfill {company : company id or slug} {--from= : only documents dated on/after this day (YYYY-MM-DD)}';

    protected $description = 'Post existing invoices, receipts, refunds, commission payouts, shifts, goods receipts and stock movements that are not in the ledger yet. Idempotent.';

    public function handle(AutoPoster $poster, CurrentTenant $tenant): int
    {
        $arg = (string) $this->argument('company');
        $company = $tenant->withoutTenancy(fn () => Company::query()->when(Str::isUuid($arg), fn ($q) => $q->where('id', $arg)->orWhere('slug', $arg), fn ($q) => $q->where('slug', $arg))->first());

        if ($company === null) {
            $this->error("No company matches [{$arg}].");

            return self::FAILURE;
        }
        if (! $poster->active($company->id)) {
            $this->error('This company has no chart of accounts yet. Run: php artisan lab:seed-chart '.$company->slug);

            return self::FAILURE;
        }

        $from = $this->option('from');
        // oldest first, so vouchers and the hash chain follow the business timeline
        $sources = [
            ['stock_movement', 'stock_movements', 'moved_at', fn ($q) => $q],
            ['goods_receipt', 'goods_receipts', 'received_at', fn ($q) => $q],
            ['invoice', 'invoices', 'issued_at', fn ($q) => $q->whereNotNull('issued_at')],
            ['payment', 'payments', 'received_at', fn ($q) => $q],
            ['refund', 'refunds', 'refunded_at', fn ($q) => $q],
            ['commission_payout', 'commission_payouts', 'created_at', fn ($q) => $q->where('status', '<>', 'draft')],
            ['cashier_shift', 'cashier_shifts', 'closed_at', fn ($q) => $q->where('status', 'closed')],
            ['party_payment', 'accounting_party_payments', 'created_at', fn ($q) => $q],
        ];

        $total = 0;
        foreach ($sources as [$type, $table, $dateColumn, $filter]) {
            $posted = 0;
            $query = $filter(DB::table($table)->where('company_id', $company->id))->when($from, fn ($q) => $q->where($dateColumn, '>=', $from))->orderBy($dateColumn)->orderBy('id');

            foreach ($query->pluck('id')->chunk(500) as $ids) {
                foreach ($ids as $id) {
                    $posted += $poster->sync($company->id, $type, (string) $id) !== null ? 1 : 0;
                }
            }

            $this->line(sprintf('%-18s %d new entries', $type, $posted));
            $total += $posted;
        }

        $this->info("Backfill finished: {$total} entries posted for {$company->name}.");

        return self::SUCCESS;
    }
}
