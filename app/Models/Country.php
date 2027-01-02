<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What somebody found out about selling in a country. */
class Country extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['delivery' => 'float', 'duty' => 'float', 'looked_on' => 'date:Y-m-d'];
    }
}
