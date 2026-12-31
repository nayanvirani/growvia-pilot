<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['trial_ends_at' => 'datetime', 'period_start' => 'datetime', 'period_end' => 'datetime', 'next_change_at' => 'datetime', 'reminded_for' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** Overdue workspaces keep working during the grace period. */
    public function usable(): bool
    {
        return $this->status !== 'expired';
    }
}
