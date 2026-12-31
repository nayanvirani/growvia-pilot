<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class AgentRun extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['input' => 'array', 'steps' => 'array', 'state' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
