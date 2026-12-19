<?php

namespace App\Modules\Inventory;

use LogicException;

/** Ledger rows are insert-only; the database triggers are the second line of defence (spec §6.9). */
trait AppendOnly
{
    protected static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException(static::class.' is append-only'));
        static::deleting(fn () => throw new LogicException(static::class.' is append-only'));
    }
}
