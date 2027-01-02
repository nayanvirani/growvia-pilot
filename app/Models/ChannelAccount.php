<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ChannelAccount extends Model
{
    use BelongsToTenant;

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'expires_at' => 'datetime', 'options' => 'array', 'origins' => 'array', 'selected' => 'array', 'scopes' => 'array', 'funnel' => 'array', 'advice' => 'array', 'reports' => 'array', 'synced_at' => 'datetime'];
    }
}
