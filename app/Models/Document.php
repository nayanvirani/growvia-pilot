<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What was read from an invoice or an offer. The file itself is not kept. */
class Document extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['lines' => 'array', 'terms' => 'array', 'doubts' => 'array', 'dated_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d', 'paid_on' => 'date:Y-m-d', 'tax' => 'decimal:2', 'total' => 'decimal:2'];
    }
}
