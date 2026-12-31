<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lead extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['score_reasons' => 'array'];
    }

    public function icp(): BelongsTo
    {
        return $this->belongsTo(Icp::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(LeadEvent::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(LeadSource::class);
    }
}
