<?php

namespace App\Listeners\Accounting;

use App\Events\Accounting\AccountingSourceChanged;
use App\Services\Accounting\AutoPoster;

/** Runs synchronously inside the source transaction: if posting fails, the billing/stock event rolls back with it. */
class PostSourceChange
{
    public function __construct(private readonly AutoPoster $poster) {}

    public function handle(AccountingSourceChanged $event): void
    {
        $this->poster->sync($event->companyId, $event->type, $event->id);
    }
}
