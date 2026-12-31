<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['metrics' => 'array', 'summary' => 'array', 'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d'];
    }
}
