<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A basket somebody left in the shop. Only the fingerprint of the person is kept. */
class Basket extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['left_at' => 'datetime'];
    }
}
