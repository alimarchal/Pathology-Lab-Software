<?php

namespace App\Models\Accounting;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Sub-ledger party: points at the patient / corporate client / supplier / referrer; carries no personal data itself. */
class Party extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'accounting_parties';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];
}
