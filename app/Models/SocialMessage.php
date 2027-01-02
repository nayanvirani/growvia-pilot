<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A comment below a post, or the open question of a conversation. */
class SocialMessage extends Model
{
    use BelongsToTenant;

    protected $hidden = ['person'];

    protected function casts(): array
    {
        return ['person' => 'encrypted', 'text' => 'encrypted', 'received_at' => 'datetime', 'answered_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id');
    }

    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class);
    }
}
