<?php

namespace App\Models\Party;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The people who share one phone number (company level, not branch level). The phone stays encrypted on each patient; the household
 * keeps only the keyed blind index so a phone search finds the whole family. Never unique: a shop number may serve unrelated people.
 */
class Household extends Model
{
    use BelongsToCompany, HasUuids, SoftDeletes;

    public const RELATIONS = ['self', 'spouse', 'child', 'parent', 'sibling', 'other'];

    protected $table = 'households';

    protected $guarded = ['id', 'company_id', 'phone_bidx'];

    protected $hidden = ['phone_bidx'];

    public function members(): HasMany
    {
        return $this->hasMany(Patient::class, 'household_id');
    }

    public function primaryPatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'primary_patient_id');
    }
}
