<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What people typed before they pressed an ad, in the last 30 days. */
class AdWord extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['spend' => 'float', 'results' => 'float'];
    }
}
