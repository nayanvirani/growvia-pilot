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
        return ['score_reasons' => 'array', 'tags' => 'array', 'crm' => 'array', 'value' => 'float', 'stage_at' => 'datetime'];
    }

    public function icp(): BelongsTo
    {
        return $this->belongsTo(Icp::class);
    }

    /** The person in the team who takes care of it. */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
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
