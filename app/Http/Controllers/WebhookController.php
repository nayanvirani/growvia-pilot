<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWebhook;
use App\Models\Integration;
use App\Models\WebhookEvent;
use App\Stores\Stores;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WebhookController extends Controller
{
    public function __invoke(string $platform, string $uuid, Request $request, Stores $stores, TenantContext $context)
    {
        // The workspace comes from the unguessable address, never from the request body.
        $integration = Integration::acrossTenants()->with('tenant')->where('uuid', $uuid)->firstOrFail();

        return $context->run($integration->tenant, function () use ($platform, $request, $stores, $integration) {
            abort_unless($integration->load('store')->store->platform === $platform, 404);
            [$delivery, $topic] = $stores->connector($platform)->verifyWebhook($integration, $request) ?? abort(401, 'Invalid signature.');
            if ($delivery !== '' && $topic !== '') {
                try {
                    // Savepoint: a duplicate must not poison an outer transaction on PostgreSQL.
                    $event = DB::transaction(fn () => WebhookEvent::create(['integration_id' => $integration->id, 'delivery_id' => $delivery, 'topic' => $topic, 'payload' => $request->json()->all()]));
                    ProcessWebhook::dispatch($event->id, $event->tenant_id);
                } catch (UniqueConstraintViolationException) {
                    // Delivered twice: acknowledge without doing the work again.
                }
            }

            return response()->json(['ok' => true]);
        });
    }
}
