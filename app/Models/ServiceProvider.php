<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An AI or e-mail provider. The position decides who is tried first. */
class ServiceProvider extends Model
{
    protected $hidden = ['config'];

    protected function casts(): array
    {
        return ['config' => 'encrypted:array', 'enabled' => 'boolean', 'monthly_budget' => 'float', 'resting_until' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function resting(): bool
    {
        return (bool) $this->resting_until?->isFuture();
    }
}
