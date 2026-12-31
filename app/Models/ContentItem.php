<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentItem extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['meta' => 'array', 'warnings' => 'array', 'questions' => 'array', 'destination' => 'array', 'scheduled_at' => 'datetime', 'due_notified_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** Facts the writer was not sure about and nobody has confirmed yet. */
    public function openQuestions(): bool
    {
        return array_any($this->questions ?? [], fn ($q) => $q['answer'] === null);
    }
}
