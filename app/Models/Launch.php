<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A new product from the idea to its first 30 days. */
class Launch extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['input' => 'array', 'result' => 'array', 'steps' => 'array', 'looked' => 'array', 'start_on' => 'date:Y-m-d'];
    }
}
