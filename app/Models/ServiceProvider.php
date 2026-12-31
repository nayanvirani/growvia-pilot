<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** An AI or e-mail provider. The position decides who is tried first. A removed one stays without its key, for the cost history. */
class ServiceProvider extends Model
{
    use SoftDeletes;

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
