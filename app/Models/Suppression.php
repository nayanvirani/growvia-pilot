<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Suppression extends Model
{
    use BelongsToTenant;
}
