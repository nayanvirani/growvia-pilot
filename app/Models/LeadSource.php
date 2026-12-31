<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LeadSource extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['evidence' => 'array', 'collected_at' => 'datetime'];
    }
}
