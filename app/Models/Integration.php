<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Integration extends Model
{
    use BelongsToTenant;

    protected $hidden = ['credentials', 'uuid'];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'credentials' => 'encrypted:array', 'expires_at' => 'datetime', 'checked_at' => 'datetime', 'failing_since' => 'datetime'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
