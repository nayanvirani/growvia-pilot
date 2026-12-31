<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Extra AI credits, paid by hand like a plan. They are used after the monthly credits and do not run out of date. */
class CreditTopup extends Model
{
    use BelongsToTenant;

    /** The private note is for super admins. A workspace must not see it, not even in its data export. */
    protected $hidden = ['note', 'recorded_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date:Y-m-d', 'voided_at' => 'datetime'];
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'recorded_by');
    }
}
