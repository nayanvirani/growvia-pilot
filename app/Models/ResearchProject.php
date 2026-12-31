<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ResearchProject extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['source_urls' => 'array', 'sources' => 'array', 'findings' => 'array', 'researched_at' => 'datetime', 'changes' => 'array', 'repeat_at' => 'datetime'];
    }
}
