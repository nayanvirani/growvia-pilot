<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\Writer;
use App\Contacts\AutoMails;
use App\Contacts\GroupMails;
use App\Contacts\MailHealth;
use App\Contacts\Returning;
use App\Http\Controllers\Controller;
use App\Jobs\SyncStore;
use App\Models\ChannelAccount;
use App\Models\Store;
use App\Models\SyncRun;
use App\Platform\Providers;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Who comes back, e-mails to one group, and e-mails that go out by themselves. */
class ReturningController extends Controller
{
    public function __construct(private TenantContext $context) {}

    /** Whether the e-mails of Mailchimp and Klaviyo arrive. */
    public function arrive()
    {
        return ['connected' => ChannelAccount::whereIn('provider', ['mailchimp', 'klaviyo'])->where('status', 'connected')->exists(), 'mail' => MailHealth::show()];
    }

    public function index(Returning $returning, GroupMails $mails)
    {
        $stores = Store::with('integration:id,store_id,scopes')->where('status', 'connected')->where('mode', 'live')->whereIn('platform', Providers::STORES)->get(['id', 'name', 'platform']);

        return $returning->overview($this->context->id()) + [
            'mails' => $mails->results(),
            'shops' => $stores->map(fn ($s) => $s->only(['id', 'name', 'platform']) + ['knows' => match ($s->platform) {
                'woocommerce' => 'yes', 'shopify' => ! config('growvia.shopify.customers') ? 'provider' : (in_array('read_customers', $s->integration->scopes ?? [], true) ? 'yes' : 'allow'), default => 'never',
            }]),
            'reading' => SyncRun::where('resource', 'orders')->whereIn('status', ['queued', 'running', 'retrying'])->where('updated_at', '>', now()->subHours(2))->exists(),
        ];
    }

    /** A draft for one group. Nothing about a single customer is given to the AI. */
    public function prepare(Request $request, Writer $writer)
    {
        $group = $request->validate(['group' => ['required', Rule::in(array_keys(Returning::GROUPS))]])['group'];
        $item = $writer->content('email', null, AutoMails::brief($group));
        $item->update(['meta' => ['group' => $group] + ($item->meta ?? []) + array_filter(['link' => $this->context->tenant()->shop_url])]);

        return response()->json($item->only(['id']), 201);
    }

    /** Reads every order again, so older ones get to know their buyer too. */
    public function orders()
    {
        $started = 0;
        foreach (Store::where('status', 'connected')->whereIn('platform', ['shopify', 'woocommerce'])->get() as $store) {
            if ($store->syncRuns()->where('resource', 'orders')->whereIn('status', ['queued', 'running', 'retrying'])->where('updated_at', '>', now()->subHours(2))->exists()) {
                continue;
            }
            $run = SyncRun::create(['store_id' => $store->id, 'resource' => 'orders', 'initial' => true]);
            SyncStore::dispatch($run->id, $store->tenant_id);
            $started++;
        }
        if (! $started) {
            throw new UserError('Your orders are being read already, or no shop is connected that tells who ordered.');
        }
        Returning::forget($this->context->id());

        return response()->noContent();
    }

    public function automatic(AutoMails $mails)
    {
        return $mails->all();
    }

    public function write(string $kind, AutoMails $mails, Writer $writer)
    {
        return response()->json($mails->write($kind, $writer)->only(['id']), 201);
    }

    public function save(Request $request, string $kind, AutoMails $mails)
    {
        $data = $request->validate(['active' => 'required|boolean', 'days' => 'required|integer|between:0,720']);
        $mails->save($kind, $data['active'], $data['days']);

        return $mails->all();
    }
}
