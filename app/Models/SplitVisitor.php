<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A browser that took part in a test. Only the fingerprint of its random number is kept. */
class SplitVisitor extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['new_page' => 'boolean', 'created_at' => 'datetime'];
    }
}
