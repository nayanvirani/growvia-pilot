<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Money the owner expects to come in or go out. */
class CashEntry extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['amount' => 'float', 'day' => 'date:Y-m-d'];
    }
}
