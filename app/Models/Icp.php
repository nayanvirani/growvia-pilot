<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Icp extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['keywords' => 'array', 'signals' => 'array', 'countries' => 'array', 'business_types' => 'array', 'exclusions' => 'array'];
    }
}
