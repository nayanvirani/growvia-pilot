<?php

namespace App\Jobs;

use App\Catalog\Catalog;
use App\Models\Store;
use App\Models\WebhookEvent;
use App\Stores\Stores;
use App\Support\Audit;

class ProcessWebhook extends TenantJob
{
    public int $tries = 3;

    public int $backoff = 30;

    protected function process(): void
    {
        $event = WebhookEvent::with('integration.store')->find($this->recordId);
        if (! $event || $event->status === 'processed') {
            return;
        }
        $store = $event->integration->store->setRelation('integration', $event->integration);
        $stores = app(Stores::class);
        $parsed = $stores->connector($store->platform)->parseWebhook($event->topic, $event->payload ?? []);
        // Payloads can carry buyer details, so they are dropped once handled.
        match ($parsed['resource'] ?? null) {
            'products' => app(Catalog::class)->saveProducts($store, [$parsed['item']]),
            'orders' => app(Catalog::class)->saveOrders($store, [$parsed['item']]),
            'resync' => $stores->sync($store),
            'uninstalled' => $this->uninstalled($store),
            default => null,
        };
        WebhookEvent::whereKey($event->id)->update(['status' => 'processed', 'payload' => null]);
    }

    private function uninstalled(Store $store): void
    {
        $store->update(['status' => 'disconnected']);
        $store->integration->delete();
        Audit::alert("{$store->name} removed the app.", 'error', '/connect');
    }
}
