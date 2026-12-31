<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class TextRating extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['good' => 'boolean', 'learn' => 'boolean', 'reasons' => 'array'];
    }
}
