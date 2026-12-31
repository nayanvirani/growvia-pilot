<?php

namespace App\Models;

use App\Platform\HasTwoFactor;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** Runs the platform. Kept apart from workspace users: separate table, guard and sign-in page. */
class Admin extends Authenticatable
{
    use HasTwoFactor, Notifiable;

    protected $attributes = ['active' => true];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'last_login_at' => 'datetime'];
    }
}
