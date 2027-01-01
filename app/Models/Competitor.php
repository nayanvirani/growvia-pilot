<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Competitor extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'checked_at' => 'datetime', 'next_at' => 'datetime'];
    }
}
