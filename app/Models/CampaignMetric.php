<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CampaignMetric extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['figures' => 'array'];
    }
}
