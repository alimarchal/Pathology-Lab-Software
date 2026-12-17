<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Global reference data (JV, SV, RV ...). */
class VoucherType extends Model
{
    use HasUuids;

    protected $table = 'accounting_voucher_types';

    public $timestamps = false;

    protected $guarded = ['id'];
}
