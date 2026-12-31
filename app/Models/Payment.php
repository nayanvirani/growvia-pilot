<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use BelongsToTenant;

    public const METHODS = ['upi', 'bank_transfer', 'cash', 'cheque', 'card', 'other', 'complimentary'];

    /** The private note is for super admins. A workspace must not see it, not even in its data export. */
    protected $hidden = ['note', 'recorded_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date:Y-m-d', 'cycle_start' => 'date:Y-m-d', 'cycle_end' => 'date:Y-m-d', 'voided_at' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'recorded_by');
    }
}
