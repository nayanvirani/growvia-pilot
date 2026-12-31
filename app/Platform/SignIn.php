<?php

namespace App\Platform;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Password step, then the code step when two-step sign-in is on. The guard is "web" (workspaces) or "admin". */
class SignIn
{
    public function __construct(private TwoFactor $twoFactor) {}

    /** Returns the account when signed in, or null when a code is still needed. */
    public function password(Request $request, string $guard): User|Admin|null
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string', 'remember' => 'boolean']);
        $credentials = ['email' => mb_strtolower($data['email']), 'password' => $data['password']] + ($guard === 'admin' ? ['active' => true] : []);
        $auth = Auth::guard($guard);
        if (! $auth->validate($credentials)) {
            throw ValidationException::withMessages(['email' => 'The e-mail or password is wrong.']);
        }
        $account = $auth->getLastAttempted();
        $remember = $guard === 'web' && ($data['remember'] ?? false);
        if ($account->hasTwoFactor()) {
            $request->session()->regenerate();
            $request->session()->put("two-factor.{$guard}", ['id' => $account->id, 'remember' => $remember, 'until' => now()->addMinutes(10)->getTimestamp()]);

            return null;
        }

        return $this->complete($request, $guard, $account, $remember);
    }

    public function code(Request $request, string $guard): User|Admin
    {
        $code = $request->validate(['code' => 'required|string|max:20'])['code'];
        $pending = $request->session()->get("two-factor.{$guard}");
        if (! $pending || $pending['until'] < now()->getTimestamp()) {
            throw ValidationException::withMessages(['code' => 'This sign-in took too long. Start again with your password.']);
        }
        // Counted per account, so signing in again does not give more guesses.
        $key = "two-factor:{$guard}:{$pending['id']}";
        if (RateLimiter::tooManyAttempts($key, 8)) {
            throw ValidationException::withMessages(['code' => 'Too many wrong codes. Try again in 15 minutes.']);
        }
        $account = Auth::guard($guard)->getProvider()->retrieveById($pending['id']);
        if (! $account || ! $this->twoFactor->verify($account, $code)) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }
        RateLimiter::clear($key);
        $request->session()->forget("two-factor.{$guard}");

        return $this->complete($request, $guard, $account, $pending['remember']);
    }

    public function out(Request $request, string $guard): void
    {
        Auth::guard($guard)->logout();
        $request->session()->forget(["password_hash_{$guard}", "{$guard}.password"]);
        // One browser can hold both sign-ins; leaving one must not end the other.
        Auth::guard($guard === 'web' ? 'admin' : 'web')->check() ? $request->session()->regenerate() : $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function complete(Request $request, string $guard, User|Admin $account, bool $remember): User|Admin
    {
        Auth::guard($guard)->login($account, $remember);
        $request->session()->regenerate();

        return $account;
    }
}
