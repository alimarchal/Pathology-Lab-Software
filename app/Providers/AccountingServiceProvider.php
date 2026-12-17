<?php

namespace App\Providers;

use App\Events\Accounting\AccountingSourceChanged;
use App\Listeners\Accounting\ObserveSourceModels;
use App\Listeners\Accounting\PostSourceChange;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\AutoPoster;
use App\Services\Accounting\ChartSeeder;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\PartyService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Double-entry accounting (addendum section 22): voucher number types, the auto-posting listeners and the services that hold per-request caches. */
class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: caches (account roles, parties, voucher types) never outlive a request or a queue job
        foreach ([AccountRoles::class, PartyService::class, ChartSeeder::class, JournalService::class, AutoPoster::class] as $class) {
            $this->app->scoped($class);
        }
    }

    public function boot(): void
    {
        // Voucher numbers use the same locked number_sequences table as invoices and receipts: one counter per company + branch + type + year.
        $types = [];
        foreach ((array) config('accounting.voucher_prefixes', []) as $code => $prefix) {
            $types['voucher_'.strtolower($code)] = ['prefix' => $prefix, 'padding' => 6, 'yearly' => true, 'scope' => 'branch'];
        }
        config(['numbering.types' => array_merge((array) config('numbering.types', []), $types)]);

        Event::listen(AccountingSourceChanged::class, PostSourceChange::class);
        ObserveSourceModels::register();
    }
}
