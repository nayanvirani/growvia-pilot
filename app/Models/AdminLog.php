<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminLog extends Model
{
    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    public static function record(string $action, ?string $target = null, array $metadata = []): void
    {
        self::create(['admin_id' => auth('admin')->id(), 'action' => $action, 'target' => $target, 'metadata' => $metadata ?: null]);
    }
}
