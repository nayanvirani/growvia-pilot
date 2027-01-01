<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class WeekPlan extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'first' => 'boolean', 'tasks' => 'array', 'source' => 'array', 'approved_at' => 'datetime'];
    }
}
