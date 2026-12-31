<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What super admins remember about a customer. No workspace screen or export ever reads this. */
class WorkspaceNote extends Model
{
    protected function casts(): array
    {
        return ['remind_on' => 'date:Y-m-d'];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
