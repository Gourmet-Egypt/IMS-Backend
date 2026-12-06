<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// RMS tables name their key "ID", so Laravel does not see an integer primary key and binds
// every eager-loaded key as a parameter. SQL Server allows at most 2100 of them.
class BelongsToIntegerKey extends BelongsTo
{
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIntegerInRaw';
    }
}
