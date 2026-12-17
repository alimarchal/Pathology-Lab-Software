<?php

namespace App\Models\Concerns;

use App\Support\Security\BlindIndex;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps `<field>_bidx` columns in step with encrypted attributes and offers exact-match search on them.
 *
 *     protected array $blindIndexes = ['cnic' => 'cnic_bidx', 'phone' => 'phone_bidx', 'email' => 'email_bidx'];
 *     Patient::whereBlind('phone', '0300-1234567')->get();
 *
 * The attribute is hashed in its plain form (the cast has already decrypted it when read, and still holds plain text when set).
 */
trait HasBlindIndex
{
    public static function bootHasBlindIndex(): void
    {
        static::saving(function ($model): void {
            foreach ($model->blindIndexes ?? [] as $field => $column) {
                if ($model->exists && ! $model->isDirty($field)) {
                    continue;
                }

                $model->setAttribute($column, BlindIndex::hash(static::blindIndexCompany($model), $field, $model->getAttribute($field)));
            }
        });
    }

    private static function blindIndexCompany($model): string
    {
        return (string) ($model->company_id ?? app(CurrentTenant::class)->companyId());
    }

    /** Exact-match search on an encrypted column through its blind index (tenant scope still applies). */
    public function scopeWhereBlind(Builder $query, string $field, ?string $value, ?string $companyId = null): Builder
    {
        $column = $this->blindIndexes[$field] ?? throw new \InvalidArgumentException("No blind index for [{$field}].");
        $companyId ??= app(CurrentTenant::class)->companyId();
        $hash = $companyId === null ? null : BlindIndex::hash($companyId, $field, $value);

        // a value that normalises to nothing can match nothing (never match every NULL row)
        return $hash === null ? $query->whereRaw('1 = 0') : $query->where($query->getModel()->qualifyColumn($column), $hash);
    }
}
