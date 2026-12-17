<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Global reference data (ASSET, LIABILITY, EQUITY, INCOME, EXPENSE): shared by every company, read-only. */
class AccountType extends Model
{
    use HasUuids;

    protected $table = 'accounting_account_types';

    public $timestamps = false;

    protected $guarded = ['id'];
}
