<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One file from a marketplace and what came out of it. The file itself is not kept. */
class ReportUpload extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['columns' => 'array', 'from' => 'date:Y-m-d', 'to' => 'date:Y-m-d'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
