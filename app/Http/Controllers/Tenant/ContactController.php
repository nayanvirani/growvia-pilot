<?php

namespace App\Http\Controllers\Tenant;

use App\Channels\Channels;
use App\Contacts\Contacts;
use App\Contacts\Returning;
use App\Guard\Rules;
use App\Http\Controllers\Controller;
use App\Jobs\SendContacts;
use App\Models\Basket;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\GroupMailPerson;
use App\Models\Order;
use App\Reports\Metrics;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContactController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function index(Request $request)
    {
        return [
            'page' => Contact::filtered($this->filters($request))->latest('id')->paginate(30, ['id', 'email', 'name', 'country', 'status', 'orders', 'sent_at']),
            'counts' => Metrics::counts(Contact::class, ['total' => '1 = 1', 'subscribed' => "status = 'subscribed'", 'unsubscribed' => "status = 'unsubscribed'", 'repeat_buyers' => 'orders > 1']),
            'countries' => Contact::whereNotNull('country')->groupBy('country')->selectRaw('country, COUNT(*) as n')->orderByDesc('n')->orderBy('country')->limit(100)->toBase()->get(),
            'audiences' => ChannelAccount::whereIn('provider', Channels::EMAIL)->where('status', 'connected')->get()->flatMap(fn ($a) => array_map(fn ($l) => ['account_id' => $a->id, 'id' => $l['id'], 'name' => $l['name'], 'provider' => $a->provider], $a->options['publish'] ?? []))->values(),
        ];
    }

    public function template()
    {
        return Csv::download('customers.csv', ['email', 'name', 'country', 'consent', 'orders'], [['anna@example.com', 'Anna Example', 'Germany', 'yes', 2], ['ravi@example.com', 'Ravi Example', 'India', 'no', 1]]);
    }

    public function import(Request $request, Contacts $contacts)
    {
        $request->validate(['file' => 'required|file|max:10240|extensions:csv,txt,xlsx', 'allowed' => 'accepted'], ['allowed.accepted' => 'Confirm that you may store these details.']);
        $result = $contacts->import($request->file('file'));
        Audit::log('contacts.imported', null, ['saved' => $result['saved'], 'subscribed' => $result['subscribed']]);

        return $result;
    }

    /** One customer, typed in. Somebody who said no before stays that way. */
    public function save(Request $request, ?Contact $contact = null)
    {
        $new = ! $contact?->exists;
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190', Rule::unique('contacts')->where('tenant_id', $this->context->id())->ignore($contact?->id)],
            'name' => 'nullable|string|max:250', 'country' => 'nullable|string|max:80', 'orders' => 'nullable|integer|between:0,4000000', 'agreed' => 'required|boolean',
        ], ['email.unique' => 'This customer is already in your list.']);
        $was = $contact?->status;
        $status = $was === 'unsubscribed' ? $was : ($data['agreed'] ? 'subscribed' : ($was === 'subscribed' ? 'unsubscribed' : 'no_consent'));
        $values = ['email' => $data['email'], 'name' => $data['name'] ?? null, 'country' => $data['country'] ?? null, 'orders' => $data['orders'] ?? 0, 'status' => $status, 'consent_at' => $status === 'subscribed' ? ($contact?->consent_at ?? now()) : null];
        if (! $new && $contact->email !== $data['email']) {
            $values += ['sent_to' => null, 'sent_at' => null]; // The e-mail service only knows the old address.
        }
        $contact = $new ? Contact::create($values + ['source' => 'typed']) : tap($contact)->update($values);
        Audit::log($new ? 'contacts.added' : 'contacts.changed');

        return response()->json($contact, $new ? 201 : 200);
    }

    public function export(Request $request)
    {
        $people = Contact::filtered($this->filters($request));
        Audit::log('contacts.exported', null, ['customers' => (clone $people)->count()]);
        $words = ['subscribed' => 'yes', 'unsubscribed' => 'no', 'no_consent' => ''];

        return Csv::download('customers.csv', ['email', 'name', 'country', 'consent', 'orders'], $people->lazyById(500)->map(fn ($c) => [$c->email, $c->name, $c->country, $words[$c->status], $c->orders]));
    }

    private function filters(Request $request): array
    {
        return $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:subscribed,no_consent,unsubscribed', 'country' => 'nullable|string|max:80', 'orders' => 'nullable|in:none,once,repeat']);
    }

    /** The person said no. Imports cannot undo this. */
    public function unsubscribe(Contact $contact)
    {
        $contact->update(['status' => 'unsubscribed', 'consent_at' => null]);

        return response()->noContent();
    }

    public function destroy(Contact $contact)
    {
        // Without the fingerprint nobody can tell any more who placed the old orders.
        foreach ([Order::class, GroupMailPerson::class, Basket::class] as $model) {
            $contact->buyer && ($model === Order::class ? Order::where('buyer', $contact->buyer)->update(['buyer' => null]) : $model::where('buyer', $contact->buyer)->delete());
        }
        $contact->delete();
        Returning::forget($this->context->id());
        Audit::log('contacts.deleted');

        return response()->noContent();
    }

    /** People decide this themselves with a confirmation; the agent and automations cannot start it. */
    public function send(Request $request)
    {
        app(Rules::class)->assertRunning();
        $data = $request->validate(['account_id' => 'required|integer', 'audience' => 'required|string|max:100', 'confirmed' => 'accepted']);
        $account = ChannelAccount::whereIn('provider', Channels::EMAIL)->where('status', 'connected')->findOrFail($data['account_id']);
        $list = array_find($account->options['publish'] ?? [], fn ($l) => $l['id'] === $data['audience']) ?? throw new UserError('Choose an audience.');
        $group = array_intersect_key($this->filters($request), ['country' => 1, 'orders' => 1]);
        $count = Contact::toSend($list['id'], $group)->count();
        if (! $count) {
            throw new UserError('Everyone here who agreed is already in this audience.');
        }
        SendContacts::dispatch($account->id, $account->tenant_id, $list['id'], $list['name'], $group);

        return ['message' => 'Sending '.($count === 1 ? '1 person' : "{$count} people").'. You get a notice when it is done.'];
    }
}
