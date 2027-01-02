<?php

namespace App\Http\Controllers;

use App\Approvals\Approvals;
use App\Channels\AmazonAdsChannel;
use App\Channels\Channels;
use App\Jobs\SyncChannel;
use App\Platform\Providers;
use App\Stores\AmazonConnector;
use App\Stores\AmazonMarkets;
use App\Stores\ShopifyConnector;
use App\Stores\Stores;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Sign-in at a shop system or marketing channel, and the way back. */
class OAuthController extends Controller
{
    public function __construct(private Stores $stores, private Channels $channels, private TenantContext $context) {}

    public function start(Request $request, string $provider, ShopifyConnector $shopify)
    {
        Providers::assertReady($provider);
        [$state, $verifier, $shop] = [Str::random(40), Str::random(64), null];
        if ($provider === 'shopify') {
            $shop = preg_replace('#^https?://|/.*$#', '', Str::lower(trim($request->validate(['shop' => 'required|string|max:100'])['shop'])));
            $shop = str_contains($shop, '.') ? $shop : "{$shop}.myshopify.com";
            if (! ShopifyConnector::validDomain($shop)) {
                throw new UserError('Use the address that ends in .myshopify.com. You find it in Shopify under Settings, Domains.');
            }
        }
        $country = in_array($provider, ['amazon', 'amazonads'], true) ? $request->validate(['country' => ['nullable', Rule::in(array_keys(AmazonMarkets::names()))]])['country'] ?? 'IN' : null;
        Cache::put("oauth:{$state}", ['provider' => $provider, 'tenant' => $this->context->id(), 'user' => $request->user()->id, 'verifier' => $verifier, 'shop' => $shop, 'country' => $country], 900);

        return ['url' => match (true) {
            $provider === 'shopify' => $shopify->authorizeUrl($shop, $state),
            in_array($provider, Providers::STORES, true) => $this->there($this->stores->connector($provider), $country)->authorizeUrl($state, $this->back($provider), $verifier),
            default => $this->there($this->channels->channel($provider), $country)->authorizeUrl($state, $this->back($provider), $verifier),
        }];
    }

    public function callback(Request $request, string $provider, Approvals $approvals)
    {
        try {
            $this->connect($request, $provider, $approvals);
        } catch (UserError $e) {
            // Kept here and not in the address, so nobody can send a link that shows a text of their own.
            $request->session()->put('connect_problem', ['provider' => $provider, 'text' => $e->getMessage(), 'at' => now()->getTimestamp()]);

            return redirect("/connect/{$provider}?error=1");
        }
        $request->session()->forget('connect_problem');

        return redirect("/connect/{$provider}?connected=1");
    }

    private function connect(Request $request, string $provider, Approvals $approvals): void
    {
        $state = Cache::pull('oauth:'.$request->string('state')); // Single use.
        if (! $state || $state['provider'] !== $provider || $state['user'] !== $request->user()->id) {
            throw new UserError('The sign-in could not be verified. Start again.');
        }
        $code = (string) ($request->query('code') ?: $request->query('spapi_oauth_code')); // Amazon has its own word for it.
        if ($code === '') {
            throw new UserError(Providers::name($provider).' was not connected.');
        }
        $tenant = $request->user()->tenants()->with('plan')->find($state['tenant']);
        if ($tenant?->status !== 'active') {
            throw new UserError('You no longer have access to that workspace.');
        }
        $this->context->set($tenant, $tenant->pivot->role, $tenant->pivot->abilities);
        if (! $this->context->can('stores.manage')) {
            throw new UserError('Your role does not allow connecting accounts.');
        }
        Providers::assertReady($provider);
        if ($provider === 'shopify') {
            $this->shopify($request, $state['shop'], $code);
        } elseif (in_array($provider, Providers::STORES, true)) {
            $connector = $this->there($this->stores->connector($provider), $state['country'] ?? null);
            $d = $connector instanceof AmazonConnector ? $connector->connect($code, $this->back($provider), $state['verifier'], (string) $request->query('selling_partner_id')) : $connector->connect($code, $this->back($provider), $state['verifier']);
            $this->stores->start($this->stores->connect($provider, $d['name'], $d['domain'], $d['integration'], $d['currency']));
        } else {
            $account = $this->channels->connect($provider, $code, $this->back($provider), $state['verifier'], $state['country'] ?? null);
            // Posts that waited for this account go out when their place is known.
            $approvals->release($provider);
            SyncChannel::dispatch($account->id, $account->tenant_id);
        }
    }

    private function shopify(Request $request, string $shop, string $code): void
    {
        $shopify = app(ShopifyConnector::class);
        if ($request->query('shop') !== $shop || ! $shopify->validCallback($request->query())) {
            throw new UserError('Shopify\'s answer could not be verified. Start again.');
        }
        $store = $this->stores->connect('shopify', $shop, $shop, $shopify->exchangeCode($shop, $code));
        $info = $shopify->testConnection($store->integration);
        $store->update(['name' => $info['name'], 'currency' => $info['currencyCode']]);
        $this->stores->start($store);
    }

    /** Amazon has another address in each part of the world. */
    private function there(object $at, ?string $country): object
    {
        return $at instanceof AmazonConnector || $at instanceof AmazonAdsChannel ? $at->in($country) : $at;
    }

    private function back(string $provider): string
    {
        return url("/integrations/{$provider}/callback");
    }
}
