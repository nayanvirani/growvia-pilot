<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\AdminLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class MakeAdmin extends Command
{
    protected $signature = 'growvia:admin {email} {--name=} {--reset-two-factor : Also turn off two-step sign-in}';

    protected $description = 'Create a super admin, or set a new password for an existing one';

    public function handle(): int
    {
        $email = mb_strtolower($this->argument('email'));
        $admin = Admin::firstOrNew(['email' => $email]);
        $password = (string) $this->secret('Password (at least 10 characters with letters and numbers)');
        $check = Validator::make(['email' => $email, 'password' => $password], ['email' => 'email|max:190', 'password' => Password::min(10)->letters()->numbers()]);
        if ($check->fails()) {
            $this->error($check->errors()->first());

            return self::FAILURE;
        }
        $admin->fill(['name' => $this->option('name') ?: ($admin->name ?? 'Super admin'), 'password' => $password, 'active' => true]);
        if ($this->option('reset-two-factor')) {
            $admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null]);
        }
        $admin->save();
        AdminLog::record('admin.set_from_command_line', $email);
        $this->info('Ready. Sign in at '.url('/admin/login'));

        return self::SUCCESS;
    }
}
