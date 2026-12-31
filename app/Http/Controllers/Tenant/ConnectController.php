<?php

namespace App\Http\Controllers\Tenant;

use App\Approvals\Approvals;
use App\Billing\PlanLimits;
use App\Catalog\Catalog;
use App\Channels\Channels;
use App\Http\Controllers\Controller;
use App\Jobs\SyncChannel;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\Integration;
use App\Models\Store;
use App\Models\SyncRun;
use App\Platform\Permissions;
use App\Platform\Providers;
use App\Stores\Stores;
use App\Stores\WooCommerceConnector;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\UserError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The Integrations pages: stores, marketing accounts and product files. */
class ConnectController extends Controller
{
    public function index()
    {
        return [
            'providers' => Providers::all(),
            'stores' => Store::with('integration:id,store_id,health,last_error,checked_at,scopes')->withCount('products')->where('status', '!=', 'disconnected')->orderBy('name')->get()
                ->each(fn ($s) => $s->setAttribute('allowed', Permissions::of($s->platform, $s->integration?->scopes))),
            'channels' => ChannelAccount::orderBy('name')->get(['id', 'provider', 'name', 'status', 'options', 'selected', 'last_error', 'synced_at', 'scopes'])
                ->each(fn ($c) => $c->setAttribute('allowed', Permissions::of($c->provider, $c->scopes))->makeHidden('scopes')),
            'history' => SyncRun::with('store:id,name')->latest('id')->limit(15)->get(['id', 'store_id', 'resource', 'status', 'processed', 'error', 'created_at', 'finished_at']),
            'waiting' => Approval::where('status', 'waiting')->groupBy('needs')->selectRaw('needs, COUNT(*) as n')->toBase()->pluck('n', 'needs'),
        ];
    }

    public function woocommerce(Request $request, Stores $stores, WooCommerceConnector $woo)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'url' => 'required|url:https|max:255', 'consumer_key' => 'required|string|starts_with:ck_|max:120', 'consumer_secret' => 'required|string|starts_with:cs_|max:120', 'currency' => 'nullable|string|size:3|uppercase']);
        Providers::assertReady('woocommerce');
        $domain = rtrim($data['url'], '/');
        $before = Store::with('integration')->where('platform', 'woocommerce')->where('domain', $domain)->first();
        $credentials = ['consumer_key' => $data['consumer_key'], 'consumer_secret' => $data['consumer_secret'], 'webhook_secret' => $before?->integration?->credentials['webhook_secret'] ?? Str::random(48)];
        // Tested before saving, so wrong keys never leave a broken store behind.
        $probe = (new Integration(['credentials' => $credentials]))->setRelation('store', new Store(['platform' => 'woocommerce', 'domain' => $domain]));
        $woo->testConnection($probe);
        $store = $stores->connect('woocommerce', $data['name'], $domain, ['credentials' => $credentials, 'scopes' => ['products', 'orders']], $data['currency'] ?? 'INR');
        $stores->start($store);

        return response()->json($store->only(['id', 'name']), 201);
    }

    public function csv(Request $request, Catalog $catalog, PlanLimits $limits)
    {
        $data = $request->validate(['file' => 'required|file|max:10240|mimes:csv,txt', 'name' => 'required|string|max:120', 'currency' => 'nullable|string|size:3|uppercase', 'check' => 'boolean']);
        $good = $bad = [];
        foreach (Csv::read($request->file('file'), ['title']) as $i => $row) {
            $price = str_replace([',', ' '], '', $row['price'] ?? '');
            $problem = match (true) {
                $row['title'] === '' => 'No title', mb_strlen($row['title']) > 250 => 'The title is too long',
                $price !== '' && (! is_numeric($price) || $price < 0 || $price >= 1e12) => 'The price is not a number', default => null,
            };
            if ($problem) {
                $bad[] = ['row' => $i + 2, 'title' => mb_substr($row['title'], 0, 80), 'problem' => $problem];

                continue;
            }
            $id = mb_substr(($row['sku'] ?? '') ?: Str::slug($row['title']), 0, 250);
            $link = fn (string $u) => preg_match('#^https?://#i', $u);
            // Empty cells leave what is already known as it is. A repeated code means the last row counts.
            $good[$id] = array_filter([
                'external_id' => $id, 'sku' => $row['sku'] ?? '', 'title' => $row['title'], 'description' => $row['description'] ?? '', 'meta_title' => $row['meta_title'] ?? '', 'meta_description' => $row['meta_description'] ?? '', 'price' => $price,
                'stock' => is_numeric($row['stock'] ?? '') ? (string) (int) $row['stock'] : '', 'url' => $link($row['url'] ?? '') ? $row['url'] : '', 'images' => array_values(array_filter(array_map('trim', explode('|', $row['image'] ?? $row['images'] ?? '')), $link)),
            ], fn ($v) => $v !== '' && $v !== []);
        }
        if ($data['check'] ?? false) {
            return ['ready' => count($good), 'problems' => array_slice($bad, 0, 50), 'sample' => array_column(array_slice($good, 0, 5), 'title')];
        }
        if (! $good) {
            throw new UserError('No row in this file can be imported.');
        }
        $store = Store::where('platform', 'csv')->where('name', $data['name'])->where('status', 'connected')->first()
            ?? $limits->within('stores', fn () => Store::create(['platform' => 'csv', 'name' => $data['name'], 'currency' => $data['currency'] ?? 'INR', 'status' => 'connected']));
        DB::transaction(function () use ($catalog, $store, $good) {
            foreach (array_chunk(array_values($good), 200) as $chunk) {
                $catalog->saveProducts($store, $chunk, quiet: true);
            }
            $store->update(['last_synced_at' => now()]);
        });
        Audit::log('products.imported', $store->name, ['products' => count($good)]);

        return ['saved' => count($good), 'problems' => array_slice($bad, 0, 50)];
    }

    public function template()
    {
        return Csv::download('products-template.csv', ['sku', 'title', 'description', 'price', 'stock', 'image', 'url'], [['RUN-01', 'Block print cotton table runner', 'Hand block printed cotton, 40 x 180 cm', '899', '24', 'https://example.com/runner.jpg', 'https://example.com/runner']]);
    }

    public function checkStore(Store $store, Stores $stores)
    {
        $store->integration ?? throw new UserError('This is a file, not a live connection.');

        return ['ok' => $stores->check($store), 'error' => $store->integration->last_error];
    }

    public function syncStore(Store $store, Stores $stores)
    {
        if (! $store->live()) {
            throw new UserError('Connect the store first.');
        }

        return response()->json($stores->sync($store), 202);
    }

    public function disconnectStore(Store $store, Stores $stores)
    {
        $stores->disconnect($store);

        return response()->noContent();
    }

    /** Choosing where to publish also sends out what was approved and waiting for this account. */
    public function choose(Request $request, ChannelAccount $account, Approvals $approvals)
    {
        $data = $request->validate(['selected' => 'required|array:publish,ads,analytics', 'selected.*' => 'nullable|string|max:190']);
        foreach (array_filter($data['selected']) as $kind => $id) {
            if (! in_array($id, array_column($account->options[$kind] ?? [], 'id'), true)) {
                throw new UserError('That choice is not available. Press Refresh first.');
            }
        }
        $account->update(['selected' => $data['selected'] + ($account->selected ?? [])]);
        SyncChannel::dispatch($account->id, $account->tenant_id);

        return ['released' => empty($data['selected']['publish']) ? 0 : $approvals->release($account->provider)];
    }

    public function refreshChannel(ChannelAccount $account, Channels $channels)
    {
        $channels->refresh($account);
        SyncChannel::dispatch($account->id, $account->tenant_id);

        return $account->refresh()->only(['id', 'status', 'options', 'selected', 'last_error']);
    }

    public function disconnectChannel(ChannelAccount $account)
    {
        $account->delete();
        Audit::log('channel.disconnected', $account->name);

        return response()->noContent();
    }
}
