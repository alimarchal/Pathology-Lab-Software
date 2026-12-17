<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/** Public identifier for URLs/QR codes: the numeric id never leaves the server. */
trait HasUlid
{
    public static function bootHasUlid(): void
    {
        static::creating(function ($model): void {
            $model->ulid ??= (string) Str::ulid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
