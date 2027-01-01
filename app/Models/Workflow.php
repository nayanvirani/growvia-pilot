<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workflow extends Model
{
    use BelongsToTenant;

    /** The secret part of its address must not end up in lists or exports. */
    protected $hidden = ['hook'];

    protected function casts(): array
    {
        return ['trigger_config' => 'array', 'steps' => 'array', 'draft' => 'array', 'hook' => 'encrypted', 'next_run_at' => 'datetime'];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
