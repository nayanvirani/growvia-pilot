<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/** A person in a workspace. */
class Membership extends Pivot
{
    protected $table = 'tenant_user';

    protected function casts(): array
    {
        return ['abilities' => 'array'];
    }
}
