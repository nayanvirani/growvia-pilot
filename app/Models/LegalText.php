<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One published version of the terms of service or the privacy policy. */
class LegalText extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['ask_again' => 'boolean', 'published_at' => 'datetime'];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
