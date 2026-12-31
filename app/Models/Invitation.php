<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Invitation extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    /** Usable invitations in every workspace: the secret token is what limits access. */
    public static function open(): Builder
    {
        return static::acrossTenants()->whereNull('accepted_at')->where('expires_at', '>', now());
    }
}
