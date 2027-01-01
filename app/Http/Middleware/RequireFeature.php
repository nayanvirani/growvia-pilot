<?php

namespace App\Http\Middleware;

use App\Platform\Features;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

class RequireFeature
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next, string $key)
    {
        abort_unless(Features::on($key, $this->context->tenant()), 403, Features::LIST[$key][0].' is not part of your plan right now.');

        return $next($request);
    }
}
