<?php

namespace App\Models;

use App\Jobs\SendPush;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Approval extends Model
{
    use BelongsToTenant;

    /** The shop's own text can be very long and is only needed to put it back. */
    protected $hidden = ['original'];

    protected $appends = ['can_undo'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'original' => 'array', 'proof' => 'array', 'asked_at' => 'datetime', 'undone_at' => 'datetime', 'reviewed_at' => 'datetime', 'executed_at' => 'datetime', 'later_until' => 'datetime', 'held_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::created(fn (self $a) => ($a->status ?? 'pending') === 'pending' && SendPush::about('approvals'));
    }

    public function getCanUndoAttribute(): bool
    {
        $a = $this->attributes; // Lists that load only a few columns have no undo.

        return in_array($a['action_type'] ?? '', ['publish_product', 'change_price', 'change_ad'], true) && ($a['status'] ?? '') === 'executed' && empty($a['undone_at']) && ! empty($a['original']) && $a['original'] !== 'null';
    }

    /** Waiting for a decision now. What somebody put off comes back by itself. */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'pending')->where(fn ($q) => $q->whereNull('later_until')->orWhere('later_until', '<=', now()));
    }

    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
