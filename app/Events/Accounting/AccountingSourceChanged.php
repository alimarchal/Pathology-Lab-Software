<?php

namespace App\Events\Accounting;

/** A source document that accounting mirrors (invoice, payment, goods receipt ...) was created or changed in the current transaction. */
final class AccountingSourceChanged
{
    public function __construct(public readonly string $companyId, public readonly string $type, public readonly string $id) {}
}
