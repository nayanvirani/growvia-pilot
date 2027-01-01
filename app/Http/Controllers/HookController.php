<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Workflow;
use App\Platform\Features;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Another system starts an automation. It can only tell a few plain facts, never what should be done. */
class HookController extends Controller
{
    public function __invoke(int $workflow, string $secret, Request $request, TenantContext $context, WorkflowEngine $engine)
    {
        // The workspace comes from the unguessable address, never from the request body.
        $found = Workflow::acrossTenants()->with('tenant')->where('trigger', 'hook')->find($workflow);
        abort_unless($found?->hook && hash_equals($found->hook, $secret), 404);

        return $context->run($found->tenant, function () use ($found, $request, $engine) {
            abort_unless($found->status === 'active' && $found->tenant->status === 'active' && Features::on('hooks', $found->tenant), 409, 'This automation is paused.');
            $sent = array_filter($request->all(), fn ($v) => is_string($v) || is_int($v) || is_float($v));
            $told = array_map(fn ($v) => mb_substr(mb_scrub((string) $v), 0, 200), array_intersect_key($sent, array_flip(WorkflowEngine::TOLD)));
            $product = isset($sent['sku']) ? Product::where('sku', mb_substr((string) $sent['sku'], 0, 250))->first() : null;
            $key = isset($sent['id']) ? 'hook:'.hash('sha256', (string) $sent['id']) : 'hook:'.Str::uuid();
            $run = $engine->start($found, WorkflowEngine::about($product) + $told, $key);

            return response()->json(['started' => (bool) $run], $run ? 202 : 200);
        });
    }
}
