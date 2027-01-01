<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product inside a set, and how many of it. */
class SetPart extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    public function part(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'part_id');
    }
}
