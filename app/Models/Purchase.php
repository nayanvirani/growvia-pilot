<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Something the owner ordered at a supplier. */
class Purchase extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['ordered_on' => 'date:Y-m-d', 'promised_on' => 'date:Y-m-d', 'came_on' => 'date:Y-m-d'];
    }
}
