<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

class RequireAbility
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next, string $ability)
    {
        abort_unless($this->context->can($ability), 403, 'Your role does not allow this action.');

        return $next($request);
    }
}
