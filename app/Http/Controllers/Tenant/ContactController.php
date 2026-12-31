<?php

namespace App\Http\Controllers\Tenant;

use App\Contacts\Contacts;
use App\Http\Controllers\Controller;
use App\Jobs\SendContacts;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Reports\Metrics;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\UserError;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:subscribed,no_consent,unsubscribed']);

        return [
            'page' => Contact::when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('email', "%{$v}%")->orWhereLike('name', "%{$v}%")))
                ->latest('id')->paginate(30, ['id', 'email', 'name', 'country', 'status', 'orders', 'sent_at']),
            'counts' => Metrics::counts(Contact::class, ['total' => '1 = 1', 'subscribed' => "status = 'subscribed'", 'unsubscribed' => "status = 'unsubscribed'", 'repeat_buyers' => 'orders > 1']),
            'countries' => Contact::whereNotNull('country')->groupBy('country')->selectRaw('country, COUNT(*) as n')->orderByDesc('n')->orderBy('country')->limit(8)->toBase()->get(),
            'audiences' => ChannelAccount::where('provider', 'mailchimp')->where('status', 'connected')->get()->flatMap(fn ($a) => array_map(fn ($l) => ['account_id' => $a->id, 'id' => $l['id'], 'name' => $l['name']], $a->options['publish'] ?? []))->values(),
        ];
    }

    public function template()
    {
        return Csv::download('customers.csv', ['email', 'name', 'country', 'consent', 'orders'], [['anna@example.com', 'Anna Example', 'Germany', 'yes', 2], ['ravi@example.com', 'Ravi Example', 'India', 'no', 1]]);
    }

    public function import(Request $request, Contacts $contacts)
    {
        $request->validate(['file' => 'required|file|max:10240', 'allowed' => 'accepted'], ['allowed.accepted' => 'Confirm that you may store these details.']);
        $result = $contacts->import($request->file('file'));
        Audit::log('contacts.imported', null, ['saved' => $result['saved'], 'subscribed' => $result['subscribed']]);

        return $result;
    }

    /** The person said no. Imports cannot undo this. */
    public function unsubscribe(Contact $contact)
    {
        $contact->update(['status' => 'unsubscribed', 'consent_at' => null]);

        return response()->noContent();
    }

    public function destroy(Contact $contact)
    {
        $contact->delete();
        Audit::log('contacts.deleted');

        return response()->noContent();
    }

    /** People decide this themselves with a confirmation; the agent and automations cannot start it. */
    public function send(Request $request)
    {
        $data = $request->validate(['account_id' => 'required|integer', 'audience' => 'required|string|max:100', 'confirmed' => 'accepted']);
        $account = ChannelAccount::where('provider', 'mailchimp')->where('status', 'connected')->findOrFail($data['account_id']);
        $list = array_find($account->options['publish'] ?? [], fn ($l) => $l['id'] === $data['audience']) ?? throw new UserError('Choose an audience.');
        $count = Contact::where('status', 'subscribed')->where(fn ($q) => $q->whereNull('sent_to')->orWhere('sent_to', '!=', $list['id']))->count();
        if (! $count) {
            throw new UserError('Everyone who agreed is already in this audience.');
        }
        SendContacts::dispatch($account->id, $account->tenant_id, $list['id'], $list['name']);

        return ['message' => "Sending {$count} people. You get a notice when it is done."];
    }
}
