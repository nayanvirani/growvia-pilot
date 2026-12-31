<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['trial_ends_at' => 'datetime', 'period_start' => 'datetime', 'period_end' => 'datetime', 'next_change_at' => 'datetime', 'reminded_for' => 'datetime', 'warned_for' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** When the workspace can no longer be changed, unless a payment is recorded. */
    public function readOnlyAt(): CarbonImmutable
    {
        return $this->period_end->toImmutable()->addDays((int) config('growvia.billing.grace_days'));
    }

    /** True while nobody has looked at "I have paid" yet. */
    public static function claimed(): bool
    {
        return SupportRequest::where('status', 'open')->where('kind', 'payment')->exists();
    }

    /** What the pages of a workspace say about its plan. */
    public function notice(): array
    {
        $soon = $this->period_end->lte(now()->addDays((int) config('growvia.billing.reminder_days')));
        // A renewal that is already recorded needs no warning.
        $ending = in_array($this->status, ['past_due', 'expired'], true) || ($soon && ! Payment::whereNull('voided_at')->whereDate('cycle_end', '>', $this->period_end->toDateString())->exists());

        return $this->only(['status', 'period_end']) + ['read_only_at' => $this->readOnlyAt(), 'trial' => $this->payment_id === null, 'ending' => $ending, 'claimed' => $ending && self::claimed()];
    }

    /** Overdue workspaces keep working during the grace period. */
    public function usable(): bool
    {
        return $this->status !== 'expired';
    }
}
