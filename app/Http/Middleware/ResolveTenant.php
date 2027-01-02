<?php

namespace App\Http\Middleware;

use App\Billing\Billing;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

class ResolveTenant
{
    public function __construct(private TenantContext $context, private Billing $billing) {}

    public function handle(Request $request, Closure $next)
    {
        // Membership is read on every request, so removing someone takes effect at once.
        $tenant = $request->user()->tenants()->with('plan', 'parent.plan')->find((int) $request->header('X-Tenant-Id', $request->query('workspace')));
        abort_unless($tenant, 403, 'You do not have access to this workspace.');
        abort_unless($tenant->status === 'active', 403, 'This workspace is suspended. Contact support.');
        $this->context->set($tenant, $tenant->pivot->role, $tenant->pivot->abilities);
        $readOnly = ! $request->isMethodSafe() && ! $this->billing->current($tenant)->usable();
        abort_if($readOnly && ! $request->is('api/alerts/read', 'api/news/*/read', 'api/workspace', 'api/requests', 'api/guard/stop'), 402, $tenant->parent_id ? 'This workspace is read-only right now. Contact the agency that manages it.' : 'Your plan has ended and the workspace is read-only. See Settings, Plan and usage, to renew it.');

        return $next($request);
    }
}
