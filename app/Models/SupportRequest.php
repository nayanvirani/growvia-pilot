<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something a workspace asks the platform for: a payment it made, another plan, credits, or a question. */
class SupportRequest extends Model
{
    use BelongsToTenant;

    public const KINDS = ['payment', 'plan', 'credits', 'question'];

    protected $attributes = ['status' => 'open'];

    protected $hidden = ['answered_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date:Y-m-d', 'answered_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
