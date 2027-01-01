<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class BrandProfile extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['approved_claims' => 'array', 'banned_phrases' => 'array', 'words' => 'array', 'colors' => 'array'];
    }
}
