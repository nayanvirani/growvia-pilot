<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    protected $primaryKey = 'group';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['values' => 'encrypted:array'];
    }
}
