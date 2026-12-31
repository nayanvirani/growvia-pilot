<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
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
        return ['payload' => 'array', 'original' => 'array', 'undone_at' => 'datetime', 'reviewed_at' => 'datetime', 'executed_at' => 'datetime'];
    }

    public function getCanUndoAttribute(): bool
    {
        $a = $this->attributes; // Lists that load only a few columns have no undo.

        return ($a['action_type'] ?? '') === 'publish_product' && ($a['status'] ?? '') === 'executed' && empty($a['undone_at']) && ! empty($a['original']) && $a['original'] !== 'null';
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
