<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One e-mail that went to a group of customers. */
class GroupMail extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['automatic' => 'boolean'];
    }
}
