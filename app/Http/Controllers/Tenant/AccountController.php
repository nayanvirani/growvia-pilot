<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\AccountDeleted;
use App\Notifications\ConfirmNewEmail;
use App\Notifications\EmailChanged;
use App\Platform\Devices;
use App\Platform\Features;
use App\Platform\Legal;
use App\Platform\ProviderPool;
use App\Platform\SignIn;
use App\Tenancy\TenantContext;
use App\Tenancy\Workspaces;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/** Workspace users: registering, signing in, invitations and passwords. */
class AccountController extends Controller
{
    /** What the sign-in pages need to know before anyone is signed in. */
    public function options()
    {
        return ['name' => config('app.name'), 'registration_open' => (bool) config('growvia.registration_open'), 'trial_days' => (int) config('growvia.billing.trial_days'), 'legal' => Legal::current()];
    }

    public function register(Request $request, Workspaces $workspaces)
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => 'required|email|max:190|unique:users', 'password' => ['required', PasswordRule::defaults()],
            'workspace' => 'required_without:invitation|nullable|string|max:120', 'invitation' => 'nullable|string|max:100', 'agree' => 'array', 'agree.*' => 'integer',
        ]);
        Legal::check($legal = Legal::current(), $data['agree'] ?? []);
        $invited = ! empty($data['invitation']);
        abort_if(! $invited && ! config('growvia.registration_open'), 403, 'New accounts are by invitation only.');
        $user = DB::transaction(function () use ($data, $invited, $workspaces, $legal) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $invited ? $workspaces->accept($user, $data['invitation']) : $workspaces->create($user, $data['workspace']);
            Legal::agree($user, $legal);

            return $user;
        });
        // Until a super admin adds an e-mail provider nobody could receive the link, so the step is left out.
        // An invited person has already shown that the address is theirs.
        if ($invited || ! $this->canSend()) {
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
            Devices::end($user);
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
        Devices::end($user, $request->session()->getId());

        return response()->noContent();
    }

    /** Name and address. A confirmed address is only replaced after the link sent to the new one was opened. */
    public function update(Request $request)
    {
        $user = $request->user();
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $changed = $request->input('email') !== mb_strtolower($user->email);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => ['required', 'email', 'max:190', Rule::unique('users')->ignore($user->id)],
            'current' => $changed ? 'required|current_password:web' : 'nullable',
        ], ['current.required' => 'Enter your password to change the address.']);
        $user->update(['name' => $data['name'], 'pending_email' => null]);
        if ($changed && $user->hasVerifiedEmail() && $this->canSend()) {
            $user->update(['pending_email' => $data['email']]);
            Notification::route('mail', $data['email'])->notify(new ConfirmNewEmail($user->id, $data['email']));
        } elseif ($changed) {
            $this->changeEmail($user, $data['email']);
            $user->hasVerifiedEmail() || $user->sendEmailVerificationNotification();
        }

        return $this->profile($user);
    }

    public function devices(Request $request)
    {
        return Devices::of($request->user(), $request);
    }

    public function signOutOthers(Request $request)
    {
        return ['ended' => Devices::signOutOthers($request->user(), $request)];
    }

    /** Leaves one workspace. The account stays. */
    public function leave(Request $request, Workspaces $workspaces, int $tenant)
    {
        $workspaces->leave($request->user(), $request->user()->tenants()->findOrFail($tenant));

        return response()->noContent();
    }

    public function destroy(Request $request, Workspaces $workspaces, SignIn $signIn)
    {
        $request->validate(['password' => 'required|current_password:web']);
        $user = $request->user();
        $workspaces->deleteUser($user);
        Notification::route('mail', $user->email)->notify(new AccountDeleted);
        $user->setRememberToken(null); // Signing out would otherwise save the person again.
        $signIn->out($request, 'web');

        return response()->noContent();
    }

    public function confirmEmail(Request $request, string $id, string $hash)
    {
        $user = $request->user();
        abort_unless((string) $user->id === $id, 403, 'This link belongs to another account. Sign in with that account first.');
        abort_unless($user->pending_email && hash_equals(sha1($user->pending_email), $hash), 403, 'This link is no longer valid. Change the address again to get a new one.');
        abort_if(User::where('email', $user->pending_email)->exists(), 409, 'Another account uses this address now.');
        $old = $user->email;
        $this->changeEmail($user, $user->pending_email);
        Notification::route('mail', $old)->notify(new EmailChanged);

        return redirect('/settings/sign-in');
    }

    private function changeEmail(User $user, string $email): void
    {
        // A reset link sent to the old address must not open the account any more.
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->update(['email' => $email, 'pending_email' => null]);
    }

    /** Without an e-mail provider nobody could receive a link. */
    private function canSend(): bool
    {
        return config('mail.default') !== 'growvia' || (new ProviderPool('mail'))->configured();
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

    /** The terms or the privacy policy changed, or were published after this account was made. */
    public function agree(Request $request)
    {
        $seen = $request->validate(['agree' => 'array', 'agree.*' => 'integer'])['agree'] ?? [];
        $missing = Legal::missing($request->user());
        Legal::check($missing, $seen);
        Legal::agree($request->user(), $missing);

        return $this->profile($request->user());
    }

    private function profile(User $user): array
    {
        return [
            'user' => $user->only(['id', 'name', 'email', 'pending_email']) + ['verified' => $user->hasVerifiedEmail(), 'two_factor' => $user->hasTwoFactor()],
            'agree' => (object) Legal::missing($user),
            'tenants' => $user->tenants()->with('plan', 'parent.plan')->orderBy('name')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'brand' => $t->brand(), 'client' => $t->parent_id !== null, 'timezone' => $t->timezone, 'plan' => $t->plan->name, 'suspended' => $t->status !== 'active', 'role' => $t->pivot->role, 'onboarded' => $t->onboarded_at !== null, 'abilities' => TenantContext::abilities($t->pivot->role, $t->pivot->abilities), 'features' => Features::of($t)])->all(),
        ];
    }
}
