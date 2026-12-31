<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Alert extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
