<?php

namespace App\Http\Controllers\Tenant;

use App\Guard\Stop;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** The button that stops everything. Owners and admins stop, only owners start again. */
class GuardController extends Controller
{
    public function __construct(private Stop $stop, private TenantContext $context) {}

    public function show()
    {
        return $this->stop->overview();
    }

    public function stop(Request $request)
    {
        $this->stop->stop($request->user()->name);

        return $this->stop->overview();
    }

    public function start()
    {
        abort_unless($this->context->role() === 'owner', 403, 'Only an owner can start everything again.');
        $this->stop->start();

        return $this->stop->overview();
    }
}
