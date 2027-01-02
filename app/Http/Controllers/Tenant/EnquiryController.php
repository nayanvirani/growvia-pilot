<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Jobs\ReadEnquiries;
use App\Leads\Enquiries;
use App\Leads\IndiaMart;
use App\Models\ChannelAccount;
use App\Models\Enquiry;
use App\Platform\Providers;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Enquiries from buyers: the list, the answers and where they come from. */
class EnquiryController extends Controller
{
    public function __construct(private Enquiries $enquiries, private TenantContext $context) {}

    public function index(Request $request)
    {
        $show = $request->validate(['show' => 'nullable|in:new,answered,lead,closed'])['show'] ?? 'new';
        $page = Enquiry::where('status', $show)->when($show === 'new', fn ($q) => $q->orderByDesc('score'))->orderByDesc('received_at')->orderByDesc('id')->paginate(25);
        $account = ChannelAccount::where('provider', IndiaMart::PROVIDER)->first();

        return [
            'page' => $page->through(fn ($e) => $this->row($e)),
            'counts' => Enquiry::groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status'),
            'indiamart' => ['ready' => Providers::ready(IndiaMart::PROVIDER), 'status' => $account?->status, 'synced_at' => $account?->synced_at],
            'form' => $this->context->tenant()->form_key !== null, 'speed' => $this->enquiries->speed(),
        ];
    }

    private function row(Enquiry $e): array
    {
        return $e->only(['id', 'source', 'kind', 'company', 'name', 'city', 'country', 'product', 'text', 'score', 'status', 'received_at']) + ['label' => Enquiries::label($e)];
    }

    public function show(Enquiry $enquiry)
    {
        // An address or a number is stored encrypted, so earlier enquiries are found by the company.
        $earlier = $enquiry->company ? Enquiry::where('company', $enquiry->company)->where('received_at', '<', $enquiry->received_at)->whereKeyNot($enquiry->id)->count() : null;

        return $this->row($enquiry) + $enquiry->only(['email', 'phone', 'reasons', 'answer', 'to_check', 'answered_at', 'lead_id']) + ['earlier' => $earlier, 'too_few' => Enquiries::tooFew($enquiry)];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['company' => 'nullable|required_without:name|string|max:190', 'name' => 'nullable|string|max:120', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|string|max:40', 'city' => 'nullable|string|max:120', 'country' => 'nullable|string|max:80', 'text' => 'required|string|max:5000']);
        $id = (string) Str::uuid();
        $this->enquiries->save('hand', [$data + ['external_id' => $id, 'kind' => 'asked', 'received_at' => now()]], tell: false);

        return response()->json(Enquiry::where('external_id', $id)->firstOrFail()->only(['id']), 201);
    }

    public function update(Request $request, Enquiry $enquiry)
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['new', 'answered', 'closed'])], 'answer' => 'sometimes|nullable|string|max:5000']);
        if (isset($data['status'])) {
            $data['status'] = $data['status'] === 'new' && $enquiry->lead_id ? 'lead' : $data['status'];
            $data['answered_at'] = $data['status'] === 'answered' ? now() : ($data['status'] === 'new' ? null : $enquiry->answered_at);
        }
        $enquiry->update($data);

        return $this->show($enquiry);
    }

    public function answer(Enquiry $enquiry)
    {
        return $this->show($this->enquiries->answer($enquiry));
    }

    public function lead(Enquiry $enquiry)
    {
        return ['lead_id' => $this->enquiries->toLead($enquiry)->id];
    }

    public function destroy(Enquiry $enquiry)
    {
        $enquiry->delete();

        return response()->noContent();
    }

    public function connect(Request $request, IndiaMart $indiamart)
    {
        $key = trim($request->validate(['key' => 'required|string|max:200'])['key']);
        Providers::assertReady(IndiaMart::PROVIDER);
        // IndiaMART blocks a key for 15 minutes when it is used too often.
        if (! Cache::add('indiamart:'.hash('sha256', $key), 1, now()->addMinutes(IndiaMart::REST_MINUTES))) {
            throw new UserError('This key was tried less than five minutes ago. IndiaMART wants a short break between two readings.');
        }

        return $indiamart->connect($key);
    }

    public function read()
    {
        $account = ChannelAccount::where('provider', IndiaMart::PROVIDER)->where('status', 'connected')->firstOrFail();
        if ($account->synced_at?->gt(now()->subMinutes(IndiaMart::REST_MINUTES))) {
            throw new UserError('The enquiries were read less than five minutes ago. IndiaMART wants a short break between two readings.');
        }
        ReadEnquiries::dispatch($account->id, $account->tenant_id);

        return response()->noContent();
    }

    /** The address the own contact form sends to. */
    public function form()
    {
        $key = $this->context->tenant()->form_key;

        return ['url' => $key ? url("/webhooks/enquiry/{$key}") : null];
    }

    /** A new address. The old one stops working at once. */
    public function newForm()
    {
        $this->context->tenant()->update(['form_key' => Str::random(40)]);
        Audit::log('enquiries.form', 'Contact form');

        return $this->form();
    }

    public function noForm()
    {
        $this->context->tenant()->update(['form_key' => null]);

        return response()->noContent();
    }
}
