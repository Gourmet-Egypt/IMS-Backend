<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Eager loading binds every parent key as a parameter, and SQL Server allows at most 2100.
// Entry IDs are integers, so inline them instead.
class HasManyIntegerKey extends HasMany
{
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIntegerInRaw';
    }
}
