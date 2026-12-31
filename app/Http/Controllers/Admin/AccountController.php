<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AdminLog;
use App\Models\User;
use App\Platform\SignIn;
use App\Platform\TwoFactor;
use App\Support\UserError;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AccountController extends Controller
{
    public function login(Request $request, SignIn $signIn)
    {
        $admin = $signIn->password($request, 'admin');

        return $admin ? $this->entered($request, $admin) : ['two_factor' => true];
    }

    public function code(Request $request, SignIn $signIn)
    {
        return $this->entered($request, $signIn->code($request, 'admin'));
    }

    public function logout(Request $request, SignIn $signIn)
    {
        $signIn->out($request, 'admin');

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return $this->profile($request->user('admin'));
    }

    public function password(Request $request)
    {
        $data = $request->validate(['current' => 'required|current_password:admin', 'password' => ['required', $this->strong()]]);
        $admin = $request->user('admin');
        $admin->update(['password' => $data['password']]);
        $request->session()->put('admin.password', hash('sha256', $admin->password));
        AdminLog::record('admin.password_changed', $admin->email);

        return response()->noContent();
    }

    public function admins()
    {
        return Admin::orderBy('name')->get()->map(fn ($a) => $a->only(['id', 'name', 'email', 'active', 'last_login_at']) + ['two_factor' => $a->hasTwoFactor()]);
    }

    public function saveAdmin(Request $request, ?Admin $admin = null)
    {
        $new = ! $admin?->exists;
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => ['required', 'email', 'max:190', Rule::unique('admins')->ignore($admin?->id)],
            'password' => [$new ? 'required' : 'nullable', $this->strong()], 'active' => 'boolean', 'your_password' => 'required|current_password:admin',
        ]);
        if (! $new && $admin->is($request->user('admin')) && ! ($data['active'] ?? true)) {
            throw new UserError('You cannot switch off your own account.');
        }
        $changes = array_filter(collect($data)->except('your_password')->all(), fn ($v) => $v !== null);
        $admin = $new ? Admin::create($changes) : tap($admin)->update($changes);
        if (isset($changes['password']) && $admin->is($request->user('admin'))) {
            $request->session()->put('admin.password', hash('sha256', $admin->password));
        }
        AdminLog::record($new ? 'admin.created' : 'admin.updated', $admin->email, ['active' => $admin->active ?? true]);

        return $this->admins();
    }

    public function users(Request $request)
    {
        $search = $request->validate(['search' => 'nullable|string|max:100'])['search'] ?? null;

        return User::with('tenants:id,name')->when($search, fn ($q) => $q->where(fn ($w) => $w->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")))
            ->latest('id')->paginate(25)->through(fn ($u) => $u->only(['id', 'name', 'email', 'created_at']) + [
                'verified' => $u->hasVerifiedEmail(), 'two_factor' => $u->hasTwoFactor(), 'workspaces' => $u->tenants->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'role' => $t->pivot->role]),
            ]);
    }

    /** For someone who lost both the phone and the recovery codes. Check who is asking first. */
    public function resetTwoFactor(User $user, TwoFactor $twoFactor)
    {
        $twoFactor->disable($user);
        AdminLog::record('user.two_factor_reset', $user->email);

        return response()->noContent();
    }

    private function entered(Request $request, Admin $admin): array
    {
        $admin->update(['last_login_at' => now()]);
        $request->session()->put('admin.password', hash('sha256', $admin->password));
        AdminLog::create(['admin_id' => $admin->id, 'action' => 'admin.signed_in', 'target' => $admin->email]);

        return $this->profile($admin);
    }

    private function profile(Admin $admin): array
    {
        return $admin->only(['id', 'name', 'email']) + ['two_factor' => $admin->hasTwoFactor(), 'two_factor_required' => (bool) config('growvia.admin_2fa')];
    }

    private function strong(): Password
    {
        return Password::min(10)->letters()->numbers();
    }
}
