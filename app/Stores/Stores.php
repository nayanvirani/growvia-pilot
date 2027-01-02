<?php

namespace App\Stores;

use App\Billing\PlanLimits;
use App\Catalog\Catalog;
use App\Jobs\SyncStore;
use App\Models\CampaignMetric;
use App\Models\Integration;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncRun;
use App\Platform\Providers;
use App\Platform\Trouble;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Connecting, checking, syncing and disconnecting shops. */
class Stores
{
    public function __construct(private PlanLimits $limits) {}

    public function connector(string $platform): Connector
    {
        return match ($platform) {
            'shopify' => app(ShopifyConnector::class),
            'woocommerce' => app(WooCommerceConnector::class),
            'etsy' => app(EtsyConnector::class),
            'alibaba' => app(AlibabaConnector::class),
            'amazon' => app(AmazonConnector::class),
            'flipkart' => app(FlipkartConnector::class),
            'ebay' => app(EbayConnector::class),
            default => throw new ConnectorException('This shop is not connected live.', 'validation'),
        };
    }

    /** Creates a store, or reconnects the existing one so its products keep their history. */
    public function connect(string $platform, string $name, string $domain, array $integration, string $currency = 'INR'): Store
    {
        $existing = Store::where('platform', $platform)->where('domain', $domain)->first()
            ?? Store::where('platform', $platform)->where('mode', 'file')->where('status', 'connected')->first(); // Known from reports until now. Its history stays.
        $save = fn () => DB::transaction(function () use ($existing, $platform, $name, $domain, $integration, $currency) {
            $store = $existing ?? new Store(['platform' => $platform, 'domain' => $domain]);
            $store->fill(['mode' => 'live', 'domain' => $domain, 'name' => $name, 'currency' => $currency, 'status' => 'connected'])->save();
            $row = Integration::firstOrNew(['store_id' => $store->id]);
            $row->uuid ??= (string) Str::uuid();
            $row->fill($integration + ['health' => 'unknown', 'last_error' => null] + Trouble::FINE)->save();

            return $store->setRelation('integration', $row->setRelation('store', $store));
        });
        $store = $existing && $existing->status !== 'disconnected' ? $save() : $this->limits->within('stores', $save);
        Audit::log('store.connected', $name, ['platform' => $platform]);

        return $store;
    }

    /** First sync plus live updates. A webhook problem is reported but does not undo the connection. */
    public function start(Store $store): void
    {
        $store->integration->update(['health' => 'healthy', 'checked_at' => now()]);
        $this->sync($store);
        $base = config('growvia.webhook_base_url');
        $connector = $this->connector($store->platform);
        if (! $base || ! in_array('webhooks', $connector->capabilities(), true)) {
            return;
        }
        try {
            $connector->registerWebhooks($store->integration, rtrim($base, '/')."/webhooks/{$store->platform}/{$store->integration->uuid}");
        } catch (ConnectorException $e) {
            Audit::alert("Live updates are not on for {$store->name}: {$e->getMessage()} The hourly sync still runs.", 'error', '/connect');
        }
    }

    /**
     * Queues a sync of what changed, for every readable resource that is not already syncing.
     *
     * @return list<SyncRun>
     */
    public function sync(Store $store): array
    {
        if (! $store->live() || ! Providers::ready($store->platform)) {
            return [];
        }
        $can = $this->connector($store->platform)->capabilities();
        $runs = [];
        foreach (['products' => 'product_read', 'orders' => 'order_read'] as $resource => $capability) {
            if (! in_array($capability, $can, true)) {
                continue;
            }
            $active = $store->syncRuns()->where('resource', $resource)->whereIn('status', ['queued', 'running', 'retrying'])->where('updated_at', '>', now()->subHours(2))->first(); // An older one was lost.
            if (! $active) {
                $last = $store->syncRuns()->where('resource', $resource)->where('status', 'succeeded')->latest('id')->first();
                // Overlaps a little, so records changed during the previous run are not missed.
                $active = SyncRun::create(['store_id' => $store->id, 'resource' => $resource, 'initial' => $last === null, 'since' => $last?->started_at?->subMinutes(5)]);
                SyncStore::dispatch($active->id, $store->tenant_id)->afterCommit();
            }
            $runs[] = $active;
        }

        return $runs;
    }

    public function check(Store $store): bool
    {
        try {
            Providers::assertReady($store->platform);
            $this->connector($store->platform)->testConnection($store->integration);
        } catch (ConnectorException $e) {
            $this->failed($store, $e);

            return false;
        }
        $store->integration->update(['health' => 'healthy', 'last_error' => null, 'checked_at' => now()]);

        return true;
    }

    public function failed(Store $store, ConnectorException $e): void
    {
        $revoked = $e->type === 'revoked';
        $store->integration->update(['health' => $revoked ? 'revoked' : 'error', 'last_error' => $e->getMessage(), 'checked_at' => now()]);
        if ($revoked) {
            $store->update(['status' => 'needs_reconnect']);
            Trouble::tell($store->integration, "{$store->name} needs to be connected again.", "/connect/{$store->platform}");
        } else {
            Trouble::began($store->integration);
        }
    }

    /** Writes an approved change to the shop, then to our copy. */
    public function publish(Product $product, array $changes): void
    {
        $changes = array_filter($changes, fn ($v) => $v !== null && $v !== '');
        $this->writable($product)->publishProduct($product->store->integration, $product, $changes);
        $this->remember($product, $changes);
    }

    /** What the shop shows right now, with its formatting. Null when the platform cannot tell. */
    public function original(Product $product): ?array
    {
        return $this->writable($product)->readListing($product->store->integration, $product);
    }

    /** The same text as visitors see it. Only WordPress replaces short codes like [gallery] with content. */
    public function shown(Product $product, array $original): array
    {
        $connector = $this->writable($product);

        return $connector instanceof WooCommerceConnector && preg_match('/\[[a-z][\w-]*/i', $original['description'])
            ? ['description' => $connector->shownDescription($product->store->integration, $product)] + $original : $original;
    }

    /** The price the shop asks right now. */
    public function price(Product $product, ?string $variant = null): float
    {
        $shop = $this->priced($product, $variant);

        return $variant === null ? $shop->readPrice($product->store->integration, $product) : $shop->readVariantPrice($product->store->integration, $product, $variant);
    }

    public function setPrice(Product $product, float $price, ?string $variant = null): void
    {
        $shop = $this->priced($product, $variant);
        $price = number_format($price, 2, '.', '');
        $variant === null ? $shop->writePrice($product->store->integration, $product, $price) : $shop->writeVariantPrice($product->store->integration, $product, $variant, $price);
    }

    private function priced(Product $product, ?string $variant): PriceWriter
    {
        $connector = $this->writable($product);

        return $connector instanceof ($variant === null ? PriceWriter::class : VariantPrices::class) ? $connector : throw new ConnectorException('Prices of this shop cannot be changed from here.', 'validation');
    }

    /** Puts back a text that was read with original(). */
    public function restore(Product $product, array $listing): void
    {
        $this->writable($product)->restoreListing($product->store->integration, $product, $listing);
        $this->remember($product, array_map(self::plain(...), $listing));
    }

    /** The words of a text without its formatting. */
    public static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</(p|li|div|h\d|tr|td|ul|ol)>#i', "$0\n", $html)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace(['/[^\S\n]+/u', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $text));
    }

    private function writable(Product $product): Connector
    {
        $store = $product->store;
        if (! $store->live() || ! $store->integration) {
            throw new ConnectorException('The shop is not connected. Connect it again first.', 'revoked');
        }
        Providers::assertReady($store->platform);

        return $this->connector($store->platform);
    }

    private function remember(Product $product, array $texts): void
    {
        $product->fill(array_intersect_key($texts, array_flip(['title', 'description', 'meta_title', 'meta_description']))); // Short points and hidden words come back with the next sync.
        $product->score = Catalog::score($product)['score'];
        $product->save();
    }

    public function disconnect(Store $store): void
    {
        if ($store->integration) {
            rescue(fn () => $this->connector($store->platform)->revoke($store->integration));
            $store->integration->delete();
        }
        CampaignMetric::where('store_id', $store->id)->delete();
        $store->update(['status' => 'disconnected']);
        Audit::log('store.disconnected', $store->name, ['platform' => $store->platform]);
    }
}
