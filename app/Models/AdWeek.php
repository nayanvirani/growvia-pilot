<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** How one campaign did in one week. */
class AdWeek extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['week' => 'date:Y-m-d', 'seen' => 'float'];
    }
}
