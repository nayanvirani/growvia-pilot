<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\AdminLog;
use App\Platform\TwoFactor;
use Illuminate\Http\Request;

/** Used by both sign-ins: $request->user() is whoever the route's guard signed in. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactor $twoFactor) {}

    public function start(Request $request)
    {
        $this->password($request);

        return $this->twoFactor->start($request->user());
    }

    public function confirm(Request $request)
    {
        $codes = $this->twoFactor->confirm($request->user(), $request->validate(['code' => 'required|string|max:10'])['code']);
        $this->record($request, 'two_factor.enabled');

        return ['recovery_codes' => $codes];
    }

    public function disable(Request $request)
    {
        $this->password($request);
        abort_if($request->user() instanceof Admin && config('growvia.admin_2fa'), 422, 'Two-step sign-in is required for super admins.');
        $this->twoFactor->disable($request->user());
        $this->record($request, 'two_factor.disabled');

        return response()->noContent();
    }

    private function password(Request $request): void
    {
        $request->validate(['password' => 'required|current_password:'.($request->user() instanceof Admin ? 'admin' : 'web')]);
    }

    private function record(Request $request, string $action): void
    {
        if ($request->user() instanceof Admin) {
            AdminLog::record($action, $request->user()->email);
        }
    }
}
