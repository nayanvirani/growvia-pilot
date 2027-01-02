<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A product or a small market the shop could try. */
class Idea extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['cost' => 'float', 'price' => 'float'];
    }
}
