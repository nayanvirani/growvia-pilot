<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What the AI found in the notes of a meeting. A person says yes or no to each line. */
class Meeting extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['found' => 'array', 'held_on' => 'date:Y-m-d'];
    }
}
