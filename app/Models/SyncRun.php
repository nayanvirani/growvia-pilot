<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncRun extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['initial' => 'boolean', 'since' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
