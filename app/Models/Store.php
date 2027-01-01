<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    use BelongsToTenant;

    protected $attributes = ['mode' => 'live'];

    protected static function booted(): void
    {
        static::creating(function (self $store) {
            if (in_array($store->platform, ['csv', 'web'], true)) {
                $store->mode = 'file';
            }
        });
    }

    protected function casts(): array
    {
        return ['last_synced_at' => 'datetime'];
    }

    public function integration(): HasOne
    {
        return $this->hasOne(Integration::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function syncRuns(): HasMany
    {
        return $this->hasMany(SyncRun::class);
    }

    /** Whether changes can be written back to the shop. */
    public function live(): bool
    {
        return $this->mode === 'live' && $this->status === 'connected';
    }
}
