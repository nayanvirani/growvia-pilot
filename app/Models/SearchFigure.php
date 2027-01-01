<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** How one search word, or one page of the shop, did in Google search in 28 days. */
class SearchFigure extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['position' => 'float', 'read_at' => 'datetime'];
    }
}
