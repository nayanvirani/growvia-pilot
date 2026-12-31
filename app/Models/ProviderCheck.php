<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderCheck extends Model
{
    protected function casts(): array
    {
        return ['results' => 'array'];
    }
}
