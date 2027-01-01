<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Somebody who asked for a price or a product. How to reach them is stored encrypted. */
class Enquiry extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['name' => 'encrypted', 'email' => 'encrypted', 'phone' => 'encrypted', 'reasons' => 'array', 'to_check' => 'array', 'received_at' => 'datetime', 'answered_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
