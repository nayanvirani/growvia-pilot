<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use App\Platform\ProviderPool;
use App\Platform\SignIn;
use App\Tenancy\Workspaces;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/** Workspace users: registering, signing in, invitations and passwords. */
class AccountController extends Controller
{
    /** What the sign-in pages need to know before anyone is signed in. */
    public function options()
    {
        return ['name' => config('app.name'), 'registration_open' => (bool) config('growvia.registration_open'), 'trial_days' => (int) config('growvia.billing.trial_days')];
    }

    public function register(Request $request, Workspaces $workspaces)
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => 'required|email|max:190|unique:users', 'password' => ['required', PasswordRule::defaults()],
            'workspace' => 'required_without:invitation|nullable|string|max:120', 'invitation' => 'nullable|string|max:100',
        ]);
        $invited = ! empty($data['invitation']);
        abort_if(! $invited && ! config('growvia.registration_open'), 403, 'New accounts are by invitation only.');
        $user = DB::transaction(function () use ($data, $invited, $workspaces) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $invited ? $workspaces->accept($user, $data['invitation']) : $workspaces->create($user, $data['workspace']);

            return $user;
        });
        // Until a super admin adds an e-mail provider nobody could receive the link, so the step is left out.
        // An invited person has already shown that the address is theirs.
        if ($invited || (config('mail.default') === 'growvia' && ! (new ProviderPool('mail'))->configured())) {
            $user->markEmailAsVerified();
        } else {
            $user->sendEmailVerificationNotification();
        }
        Auth::login($user);
        $request->session()->regenerate();

        return $this->profile($user);
    }

    public function login(Request $request, SignIn $signIn)
    {
        $user = $signIn->password($request, 'web');

        return $user ? $this->profile($user) : ['two_factor' => true];
    }

    public function code(Request $request, SignIn $signIn)
    {
        return $this->profile($signIn->code($request, 'web'));
    }

    public function logout(Request $request, SignIn $signIn)
    {
        $signIn->out($request, 'web');

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return $this->profile($request->user());
    }

    public function forgot(Request $request)
    {
        $data = $request->validate(['email' => 'required|email']);
        Password::sendResetLink(['email' => mb_strtolower($data['email'])]);

        // Same answer either way, so the form cannot be used to test which addresses exist.
        return ['message' => 'If that address has an account, a link is on its way.'];
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['token' => 'required|string', 'email' => 'required|email', 'password' => ['required', PasswordRule::defaults()]]);
        $data['email'] = mb_strtolower($data['email']);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        });
        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }

        return ['message' => 'Password changed. Sign in with the new one.'];
    }

    public function password(Request $request)
    {
        $data = $request->validate(['current' => 'required|current_password:web', 'password' => ['required', PasswordRule::defaults()]]);
        $user = $request->user();
        $user->update(['password' => $data['password']]);
        // Every other device has to sign in again.
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();

        return response()->noContent();
    }

    public function resend(Request $request)
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return ['message' => 'Sent. Look in your inbox in a minute.'];
    }

    public function verify(Request $request, string $id, string $hash)
    {
        $user = $request->user();
        abort_unless((string) $user->id === $id && hash_equals(sha1($user->email), $hash), 403, 'This link belongs to another account. Sign in with the address that received it.');
        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return redirect('/');
    }

    public function invitation(string $token)
    {
        $i = Invitation::open()->with('tenant.parent.plan')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($i, 404, 'This invitation is no longer valid. Ask for a new one.');

        return ['email' => $i->email, 'role' => $i->role, 'workspace' => $i->tenant->name, 'brand' => $i->tenant->brand(), 'has_account' => User::where('email', $i->email)->exists()];
    }

    public function accept(Request $request, string $token, Workspaces $workspaces)
    {
        $workspaces->accept($request->user(), $token);

        return $this->profile($request->user());
    }

    private function profile(User $user): array
    {
        return [
            'user' => $user->only(['id', 'name', 'email']) + ['verified' => $user->hasVerifiedEmail(), 'two_factor' => $user->hasTwoFactor()],
            'tenants' => $user->tenants()->with('plan', 'parent.plan')->orderBy('name')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'brand' => $t->brand(), 'client' => $t->parent_id !== null, 'timezone' => $t->timezone, 'plan' => $t->plan->name, 'suspended' => $t->status !== 'active', 'role' => $t->pivot->role, 'onboarded' => $t->onboarded_at !== null, 'abilities' => config('growvia.roles')[$t->pivot->role] ?? []])->all(),
        ];
    }
}
