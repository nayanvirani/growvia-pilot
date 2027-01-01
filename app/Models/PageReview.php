<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PageReview extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['findings' => 'array', 'checked_at' => 'datetime'];
    }
}
