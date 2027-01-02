<?php

namespace App\Jobs;

use App\Approvals\Approvals;
use App\Catalog\Catalog;
use App\Growth\Reviews;
use App\Models\SyncRun;
use App\Platform\Features;
use App\Platform\Trouble;
use App\Stores\ConnectorException;
use App\Stores\Pause;
use App\Stores\ReadsReviews;
use App\Stores\ShopifyConnector;
use App\Stores\Stores;

/** Pages through one resource, saving the cursor after every page so a retry resumes where it stopped. */
class SyncStore extends TenantJob
{
    public int $tries = 6;

    public function __construct(int $recordId, int $tenantId)
    {
        parent::__construct($recordId, $tenantId);
        $this->onQueue('slow'); // Approved posts and e-mails go first.
    }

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
        if ($until = Pause::until($store->platform)) {
            $run->fill(['status' => 'retrying', 'error_type' => 'retryable', 'error' => 'It does not answer anybody right now. We try again by ourselves.'])->touch();
            self::dispatch($run->id, $this->tenantId)->delay(Pause::wait($until));

            return;
        }
        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now()]);
        $stores = app(Stores::class);
        $connector = $stores->connector($store->platform);
        $catalog = app(Catalog::class);
        [$fetch, $save] = $run->resource === 'products' ? [$connector->fetchProducts(...), $catalog->saveProducts(...)] : [$connector->fetchOrders(...), $catalog->saveOrders(...)];
        [$started, $before] = [now(), $run->processed];
        try {
            do {
                if ($run->created_at < now()->subDay()) {
                    throw new ConnectorException('Loading this shop took more than a day, so it was stopped.', 'validation');
                }
                $page = $fetch($store->integration, $run->cursor, $run->since);
                $save($store, $page->items, $run->initial);
                $run->update(['cursor' => $page->nextCursor, 'processed' => $run->processed + count($page->items)]);
                if ($page->nextCursor !== null && $this->timeUp($started)) {
                    self::dispatch($run->id, $this->tenantId);

                    return;
                }
            } while ($page->nextCursor !== null);
        } catch (ConnectorException $e) {
            if ($e->type === 'rate_limit' && $run->processed > $before) {
                // It works, only slowly. Going on later must not use up the tries.
                self::dispatch($run->id, $this->tenantId)->delay(max($e->retryAfter, 30));

                return;
            }
            $stores->failed($store, $e);
            $e->type === 'retryable' && Pause::failed($store->platform, $this->tenantId);
            $retry = $e->shouldRetry() && $this->attempts() < $this->tries;
            $run->update(['status' => $retry ? 'retrying' : 'failed', 'error_type' => $e->type, 'error' => $e->getMessage(), 'finished_at' => $retry ? null : now()]);
            $retry ? $this->release(Pause::spread(max($e->retryAfter, 15 * 2 ** $this->attempts()))) : Trouble::tell($store->integration, "{$store->name} could not be updated: {$e->getMessage()}", "/connect/{$store->platform}");

            return;
        }
        $run->update(['status' => 'succeeded', 'error' => null, 'error_type' => null, 'finished_at' => now()]);
        Pause::worked($store->platform);
        $store->update(['last_synced_at' => now()]);
        // Products can work while orders are refused. The shop is fine only when both are.
        $other = SyncRun::where('store_id', $store->id)->where('resource', '!=', $run->resource)->whereIn('status', ['succeeded', 'failed', 'retrying'])->latest('id')->value('status');
        if (in_array($other, [null, 'succeeded'], true)) {
            $store->integration->update(['health' => 'healthy', 'last_error' => null, 'checked_at' => now()]);
            Trouble::over($store->integration, $store->name, "/connect/{$store->platform}");
        }
        if ($run->resource === 'orders' && $connector instanceof ShopifyConnector) {
            rescue(fn () => $catalog->saveBaskets($store, $connector->fetchBaskets($store->integration)));
        }
        if ($run->resource === 'products') {
            // The public copy of the shop is replaced, then approved changes that waited for it can go out.
            if ($run->initial) {
                $catalog->adopt($store);
            }
            app(Approvals::class)->release('store');
            if ($connector instanceof ReadsReviews && Features::on('reviews', $store->tenant)) {
                rescue(fn () => Reviews::keep($store, $connector->fetchReviews($store->integration)));
            }
        }
    }

    protected function interrupted(): void
    {
        SyncRun::whereKey($this->recordId)->update(['status' => 'failed', 'error_type' => 'internal', 'error' => 'Something went wrong on our side. The next sync tries again.', 'finished_at' => now()]);
    }
}
