<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A customer of the shop. Never sent to an AI. */
class Contact extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['consent_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
