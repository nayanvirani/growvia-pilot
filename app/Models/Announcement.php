<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** News from the people who run the platform. Client workspaces never see it: their agency speaks to them. */
class Announcement extends Model
{
    protected function casts(): array
    {
        return ['plan_ids' => 'array', 'ends_on' => 'date:Y-m-d', 'email' => 'boolean', 'withdrawn_at' => 'datetime'];
    }

    public function readers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'announcement_reads');
    }

    /** What this workspace may see today, in its own time zone. */
    public static function visibleTo(Tenant $tenant): Builder
    {
        return self::query()->when($tenant->parent_id, fn ($q) => $q->whereRaw('1 = 0'))
            ->whereNull('withdrawn_at')->whereDate('ends_on', '>=', now($tenant->timezone)->toDateString())
            ->where(fn ($q) => $q->whereNull('plan_ids')->orWhereJsonContains('plan_ids', $tenant->plan_id));
    }

    /** Workspaces it is meant for. */
    public static function audience(?array $planIds): Builder
    {
        return Tenant::where('status', 'active')->whereNull('parent_id')->when($planIds, fn ($q) => $q->whereIn('plan_id', $planIds));
    }
}
