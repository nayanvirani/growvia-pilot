<?php

namespace App\Http\Middleware;

use App\Platform\SignIn;
use Closure;
use Illuminate\Http\Request;

/** Runs after auth:admin. Re-checks the account on every request. */
class SuperAdmin
{
    public function __construct(private SignIn $signIn) {}

    public function handle(Request $request, Closure $next)
    {
        $admin = $request->user('admin');
        if (! $admin?->active || $this->passwordChanged($request, $admin->password)) {
            $this->signIn->out($request, 'admin');
            abort(401, 'Sign in again.');
        }
        if (config('growvia.admin_2fa') && ! $admin->hasTwoFactor() && ! $request->is('api/admin/me', 'api/admin/logout', 'api/admin/two-factor*')) {
            abort(403, 'Turn on two-step sign-in first.');
        }

        return $next($request);
    }

    /** Ends other sessions once the password changes. */
    private function passwordChanged(Request $request, string $hash): bool
    {
        $mark = hash('sha256', $hash);
        $seen = $request->session()->get('admin.password');
        if ($seen === null) {
            $request->session()->put('admin.password', $mark);
        }

        return $seen !== null && ! hash_equals($seen, $mark);
    }
}
