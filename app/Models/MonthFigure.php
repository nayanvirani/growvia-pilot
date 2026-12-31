<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class MonthFigure extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['typed' => 'array', 'counted' => 'array'];
    }
}
