<?php

namespace App\Jobs;

use App\Approvals\Approvals;
use App\Catalog\Catalog;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Stores\ConnectorException;
use App\Stores\Stores;
use App\Support\Audit;
use App\Tenancy\TenantContext;

/** Pages through one resource, saving the cursor after every page so a retry resumes where it stopped. */
class SyncStore extends TenantJob
{
    public int $tries = 6;

    protected function process(): void
    {
        $run = SyncRun::with('store.integration')->find($this->recordId);
        if (! $run || in_array($run->status, ['succeeded', 'failed'], true)) {
            return;
        }
        $store = $run->store;
        if (! $store->live() || ! $store->integration) {
            $run->update(['status' => 'failed', 'error_type' => 'revoked', 'error' => 'The store is not connected.', 'finished_at' => now()]);

            return;
        }
        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now()]);
        $stores = app(Stores::class);
        $connector = $stores->connector($store->platform);
        $catalog = app(Catalog::class);
        [$fetch, $save] = $run->resource === 'products' ? [$connector->fetchProducts(...), $catalog->saveProducts(...)] : [$connector->fetchOrders(...), $catalog->saveOrders(...)];
        try {
            do {
                $page = $fetch($store->integration, $run->cursor, $run->since);
                $save($store, $page->items, $run->initial);
                $run->update(['cursor' => $page->nextCursor, 'processed' => $run->processed + count($page->items)]);
            } while ($page->nextCursor !== null);
        } catch (ConnectorException $e) {
            $stores->failed($store, $e);
            $retry = $e->shouldRetry() && $this->attempts() < $this->tries;
            $run->update(['status' => $retry ? 'retrying' : 'failed', 'error_type' => $e->type, 'error' => $e->getMessage(), 'finished_at' => $retry ? null : now()]);
            $retry ? $this->release(max($e->retryAfter, 15 * 2 ** $this->attempts())) : Audit::alert("{$store->name} could not be updated: {$e->getMessage()}", 'error', "/connect/{$store->platform}");

            return;
        }
        $run->update(['status' => 'succeeded', 'error' => null, 'error_type' => null, 'finished_at' => now()]);
        $store->update(['last_synced_at' => now()]);
        $store->integration->update(['health' => 'healthy', 'last_error' => null, 'checked_at' => now()]);
        if ($run->initial && $run->resource === 'products') {
            // The public copy of the shop is replaced, then approved changes that waited for it can go out.
            $catalog->adopt($store);
            app(Approvals::class)->release('store');
        }
    }

    public function failed(?\Throwable $e): void
    {
        if ($tenant = Tenant::find($this->tenantId)) {
            app(TenantContext::class)->run($tenant, fn () => SyncRun::whereKey($this->recordId)->update(['status' => 'failed', 'error_type' => 'internal', 'error' => 'Something went wrong on our side. The next sync tries again.', 'finished_at' => now()]));
        }
    }
}
