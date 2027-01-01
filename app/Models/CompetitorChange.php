<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompetitorChange extends Model
{
    use BelongsToTenant;

    public function competitor(): BelongsTo
    {
        return $this->belongsTo(Competitor::class);
    }
}
