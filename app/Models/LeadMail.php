<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One approved message to a company that goes out from the workspace's own mailbox. */
class LeadMail extends Model
{
    use BelongsToTenant;

    /** It reached the other side, as far as we know. */
    public const OUT = ['sent', 'answered', 'unsure'];

    protected function casts(): array
    {
        return ['send_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
