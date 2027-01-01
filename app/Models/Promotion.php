<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** An offer for some days. */
class Promotion extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['products' => 'array', 'prices' => 'array', 'percent' => 'float', 'ads' => 'float', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }
}
