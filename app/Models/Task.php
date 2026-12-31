<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d'];
    }
}
