<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What a selling or advertising platform allows, as a super admin read it. */
class PlatformRule extends Model
{
    protected function casts(): array
    {
        return ['checked_on' => 'date:Y-m-d'];
    }
}
