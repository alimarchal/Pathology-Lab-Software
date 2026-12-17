<?php

namespace App\Models\Concerns;

use LogicException;

/** Ledger-style tables: rows may be inserted, never changed or removed through Eloquent. */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException(static::class.' is append-only.'));
        static::deleting(fn () => throw new LogicException(static::class.' is append-only.'));
    }
}
