<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Notifications\InvoiceDue;
use App\Notifications\ShiftReminder;
use App\Notifications\StockAlert;
use App\Services\Lab\LabNotifier;
use App\Support\Lab\LabSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class NotifyRemindersCommand extends Command
{
    protected $signature = 'lab:notify-reminders';

    protected $description = 'Notify about overdue invoices, long-open cashier shifts, low stock and expiring batches (once per subject per day).';

    public function handle(CurrentTenant $tenant, LabNotifier $notifier): int
    {
        $companies = $tenant->withoutTenancy(fn () => Company::query()->pluck('id'));
        $sent = 0;
        foreach ($companies as $companyId) {
            $sent += (int) $tenant->runAs($companyId, null, fn () => $this->company($companyId, $notifier));
        }
        $this->info("Sent {$sent} notifications.");

        return self::SUCCESS;
    }

    private function company(string $companyId, LabNotifier $notifier): int
    {
        $sent = 0;

        foreach (DB::table('invoices')->forCompany($companyId)->whereIn('status', ['issued', 'partially_paid'])->whereNotNull('due_date')->where('due_date', '<', now()->toDateString())->whereRaw('balance > 0')->limit(500)->get(['id', 'invoice_no', 'branch_id', 'balance']) as $i) {
            if ($this->already(InvoiceDue::event(), 'invoice_id', $i->id)) {
                continue;
            }
            $sent += $notifier->toPermission('invoices.view', new InvoiceDue($i->id, $i->invoice_no, (string) $i->balance), $i->branch_id);
        }

        $max = (int) LabSettings::get('shift.max_open_hours', 14);
        foreach (DB::table('cashier_shifts')->forCompany($companyId)->where('status', 'open')->where('opened_at', '<', now()->subHours($max))->get(['id', 'user_id', 'opened_at']) as $s) {
            if ($this->already(ShiftReminder::event(), 'shift_id', $s->id)) {
                continue;
            }
            $sent += $notifier->toUsers(User::query()->whereKey($s->user_id)->get(), new ShiftReminder($s->id, (string) $s->opened_at));
        }

        $low = DB::table('items as i')->forCompany($companyId)->leftJoin('stock_batches as b', fn ($j) => $j->on('b.item_id', '=', 'i.id')->where('b.is_quarantined', false))
            ->whereNull('i.deleted_at')->where('i.is_active', true)->where('i.reorder_level', '>', 0)->groupBy('i.id', 'i.name', 'i.reorder_level')
            ->havingRaw('COALESCE(SUM(b.quantity_on_hand), 0) <= i.reorder_level')->limit(200)->get(['i.id', 'i.name']);
        foreach ($low as $item) {
            if (! $this->already(StockAlert::event(), 'item_id', $item->id)) {
                $sent += $notifier->toPermission('items.view', new StockAlert($item->id, $item->name, 'low_stock'));
            }
        }

        $expiring = DB::table('stock_batches as b')->forCompany($companyId)->join('items as i', 'i.id', '=', 'b.item_id')->where('b.quantity_on_hand', '>', 0)->where('i.track_expiry', true)
            ->whereNotNull('b.expiry_date')->where('b.expiry_date', '<=', now()->addDays(30)->toDateString())->distinct()->limit(200)->get(['i.id', 'i.name']);
        foreach ($expiring as $item) {
            if (! $this->already(StockAlert::event(), 'item_id', $item->id.'|exp')) {
                $sent += $notifier->toPermission('items.view', new StockAlert($item->id, $item->name, 'expiring'));
            }
        }

        return $sent;
    }

    /** One reminder per subject per day: look for today's stored notification of the same event about the same subject. */
    private function already(string $event, string $key, string $subject): bool
    {
        $subject = explode('|', $subject)[0];

        return DB::table('notifications')->forCompany()->whereRaw("data::jsonb ->> 'event' = ?", [$event])->whereRaw('data::jsonb ->> ? = ?', [$key, $subject])->where('created_at', '>=', now()->startOfDay())->exists();
    }
}
