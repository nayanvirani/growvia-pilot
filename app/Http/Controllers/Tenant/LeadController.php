<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\Writer;
use App\Billing\LimitReached;
use App\Http\Controllers\Controller;
use App\Leads\Crm;
use App\Leads\DirectorySearch;
use App\Leads\Leads;
use App\Leads\Mailbox;
use App\Leads\Pipeline;
use App\Leads\Results;
use App\Models\ContentItem;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\LeadMail;
use App\Platform\Providers;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\Tags;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    private const STATUSES = ['new', 'qualified', 'contacted', 'replied', 'opportunity', 'won', 'lost'];

    public function __construct(private Leads $leads) {}

    public function index(Request $request, TenantContext $context)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in([...self::STATUSES, 'suppressed'])], 'icp' => 'nullable|integer', 'fit' => 'nullable|in:good,fair', 'follow_up' => 'nullable|in:due,planned', 'tag' => 'nullable|string|max:'.Tags::LONG]);
        $today = now($context->tenant()->timezone)->toDateString();
        $next = fn ($q) => $q->where('type', 'follow_up')->where('status', 'open');

        return Lead::with('sources:id,lead_id,type')->withMin(['tasks as follow_up_on' => $next], 'due_on')
            ->when($f['follow_up'] ?? null, fn ($q, $v) => $q->whereHas('tasks', fn ($w) => $next($w)->when($v === 'due', fn ($d) => $d->whereDate('due_on', '<=', $today))))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->whereLike('company', "%{$v}%"))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v), fn ($q) => $q->where('status', '!=', 'suppressed'))
            ->when($f['tag'] ?? null, fn ($q, $v) => $q->whereJsonContains('tags', $v))
            ->when($f['icp'] ?? null, fn ($q, $v) => $q->where('icp_id', $v))
            ->when($f['fit'] ?? null, fn ($q, $v) => $q->where('fit_score', '>=', $v === 'good' ? 80 : 50))
            ->orderByDesc('fit_score')->orderByDesc('id')->paginate(25, ['id', 'company', 'country', 'business_type', 'fit_score', 'status', 'tags']);
    }

    public function tags(Request $request, Lead $lead)
    {
        $lead->update(['tags' => Tags::clean($request->validate(Tags::RULES)['tags'])]);

        return $this->show($lead);
    }

    /** For the filter. */
    public function usedTags()
    {
        return Tags::used(Lead::class);
    }

    public function board(Request $request, Pipeline $pipeline)
    {
        return $pipeline->board($request->validate(['owner' => 'nullable|integer'])['owner'] ?? null);
    }

    public function weights()
    {
        $lead = Lead::with('sources', 'icp')->whereNotNull('icp_id')->where('status', '!=', 'suppressed')->orderByDesc('fit_score')->first();

        return ['weights' => $this->leads->weights(), 'usual' => Leads::WEIGHTS, 'example' => $lead?->only(['id', 'company', 'fit_score', 'score_reasons'])];
    }

    public function saveWeights(Request $request, TenantContext $context)
    {
        $data = array_map(intval(...), $request->validate(array_fill_keys(array_keys(Leads::WEIGHTS), 'required|integer|between:0,90')));
        if (array_sum($data) !== 90) {
            throw new UserError('The five numbers must be 90 together. Now they are '.array_sum($data).'.');
        }
        $context->tenant()->update(['lead_weights' => $data]);
        $this->leads->rescoreAll();
        Audit::log('leads.weights_changed', null, $data);

        return $this->weights();
    }

    public function results(Request $request, Results $results)
    {
        return $results->figures((int) ($request->validate(['days' => 'nullable|in:30,90,365'])['days'] ?? 90));
    }

    public function show(Lead $lead)
    {
        $open = Crm::open($lead);

        return ['sure' => Leads::sure($lead->loadMissing('sources')), 'mail' => LeadMail::where('lead_id', $lead->id)->latest('id')->first(['id', 'address', 'sender', 'status', 'send_at', 'sent_at', 'content_item_id']), 'mail_from' => ($box = Mailbox::account())?->external_id, 'mail_to' => $box ? Mailbox::addressOf($lead) : null, 'mail_ready' => Providers::ready(Mailbox::PROVIDER),
            'crm_ready' => app(Crm::class)->account() !== null, 'crm_waits' => $open?->status === 'pending'] + $lead->load('icp:id,name,min_order', 'sources', 'owner:id,name')->toArray() + ['message' => ContentItem::where('lead_id', $lead->id)->where('type', 'outreach')->latest('id')->first(['id', 'title', 'body', 'status', 'warnings']),
                'follow_up_on' => $lead->tasks()->where('type', 'follow_up')->where('status', 'open')->first()?->due_on->toDateString(), 'events' => $lead->events()->with('user:id,name')->latest('id')->limit(50)->get()];
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + ['source_url' => 'required|url:http,https|max:500', 'icp_id' => 'nullable|integer']);
        $icp = ! empty($data['icp_id']) ? Icp::findOrFail($data['icp_id']) : null;

        return response()->json($this->leads->add(array_diff_key($data, ['source_url' => 1, 'icp_id' => 1]), $data['source_url'], 'manual', $icp), 201);
    }

    public function update(Request $request, Lead $lead, TenantContext $context)
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(self::STATUSES)], 'icp_id' => 'sometimes|nullable|integer', 'notes' => 'nullable|string|max:5000', 'contact_channel' => 'nullable|string|max:250',
            'value' => 'sometimes|nullable|numeric|between:0,999999999999', 'currency' => 'required_with:value|nullable|string|size:3|alpha', 'owner_id' => ['sometimes', 'nullable', 'integer', Rule::exists('tenant_user', 'user_id')->where('tenant_id', $context->id())]], ['owner_id.exists' => 'This person is not in your team.']);
        if (! empty($data['icp_id'])) {
            Icp::findOrFail($data['icp_id']);
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        if ($lead->status === 'suppressed') {
            throw new UserError('This company is on your do-not-contact list.');
        }
        $status = $data['status'] ?? $lead->status;
        $moved = $status !== $lead->status;
        $lead->update(array_diff_key($data, ['status' => 1]));
        if ($lead->wasChanged(['icp_id', 'contact_channel'])) {
            $this->leads->score($lead);
        }
        if ($moved) {
            $this->leads->move($lead, $status);
            if ($lead->icp_id) {
                $this->leads->rescore($lead->icp()->first()); // Others of its kind learn from the answer.
            }
        }

        return $this->show($lead);
    }

    /** One decision for several companies at once. */
    public function many(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|max:100', 'ids.*' => 'integer', 'status' => ['required', Rule::in([...self::STATUSES, 'suppressed'])]]);
        $leads = Lead::whereIn('id', $data['ids'])->whereNotIn('status', ['suppressed', $data['status']])->get();
        foreach ($leads as $lead) {
            $data['status'] === 'suppressed' ? $this->leads->suppress($lead, null) : $this->leads->move($lead, $data['status']);
        }
        Icp::whereIn('id', $leads->pluck('icp_id')->filter()->unique())->get()->each(fn ($icp) => $this->leads->rescore($icp));

        return ['changed' => $leads->count()];
    }

    /** What a person did or heard outside the app. */
    public function event(Request $request, Lead $lead)
    {
        $data = $request->validate(['type' => 'required|in:note,call,message', 'text' => 'required_unless:type,message|nullable|string|max:1000']);
        $this->leads->note($lead, $data['type'], $data['text'] ?? null);

        return response()->json($this->show($lead), 201);
    }

    public function followUp(Request $request, Lead $lead)
    {
        $day = $request->validate(['due_on' => 'present|nullable|date_format:Y-m-d|after:yesterday|before:+2 years'])['due_on'];
        if ($lead->status === 'suppressed') {
            throw new UserError('This company is on your do-not-contact list.');
        }
        $this->leads->followUp($lead, $day);

        return $this->show($lead);
    }

    /** Asks to add or complete the company in HubSpot. */
    public function crm(Request $request, Lead $lead, Crm $crm)
    {
        $approval = $crm->request($lead, $request->user()->id);

        return ['new' => $approval !== null] + $this->show($lead->refresh());
    }

    public function check(Lead $lead)
    {
        $this->leads->enrich($lead);

        return $this->show($lead->refresh());
    }

    public function message(Request $request, Lead $lead, Writer $writer, TenantContext $context)
    {
        $data = $request->validate(['offer' => 'nullable|string|max:1000', 'follow_up' => 'boolean']);
        $offer = $data['offer'] ?? null;
        if ($lead->status === 'suppressed') {
            throw new UserError('This company is on your do-not-contact list.');
        }
        $earlier = ($data['follow_up'] ?? false) ? ContentItem::where('lead_id', $lead->id)->where('type', 'outreach')->where('status', 'approved')->latest('id')->first() ?? throw new UserError('Approve and send a first message before you write a reminder.') : null;
        $writer->outreach($lead->load('sources'), $earlier ? (string) $offer : ($offer ?: 'We sell '.lcfirst($context->tenant()->profile['products'] ?? 'our products').' and look for shops that would like to stock them.'), $earlier);

        return response()->json($this->show($lead), 201);
    }

    public function suppress(Request $request, Lead $lead)
    {
        $this->leads->suppress($lead, $request->validate(['reason' => 'nullable|string|max:250'])['reason'] ?? null);

        return response()->noContent();
    }

    public function import(Request $request)
    {
        $data = $request->validate(['file' => 'required|file|max:5120|extensions:csv,txt,xlsx', 'icp_id' => 'nullable|integer']);
        $icp = ! empty($data['icp_id']) ? Icp::findOrFail($data['icp_id']) : null;
        $saved = 0;
        $skipped = [];
        foreach (Csv::read($request->file('file'), ['company', 'source_url'], 1000) as $i => $row) {
            if ($row['company'] === '' || ! preg_match('#^https?://\S+$#i', $row['source_url'])) {
                $skipped[] = 'Row '.($i + 2).': '.($row['company'] === '' ? 'no company name' : 'the source address is missing');

                continue;
            }
            try {
                $this->leads->add(array_filter(array_map(fn ($v) => mb_substr($v, 0, 250), array_intersect_key($row, $this->rules()))), mb_substr($row['source_url'], 0, 500), 'import', $icp);
                $saved++;
            } catch (LimitReached $e) {
                $skipped[] = $e->getMessage();
                break;
            } catch (UserError $e) {
                $skipped[] = "{$row['company']}: {$e->getMessage()}";
            }
        }

        return ['saved' => $saved, 'skipped' => array_slice($skipped, 0, 50)];
    }

    public function export()
    {
        $columns = ['company', 'website', 'country', 'business_type', 'contact_channel', 'fit_score', 'status', 'value', 'currency', 'notes'];

        return Csv::download('leads.csv', [...$columns, 'tags', 'sources'], Lead::with('sources:id,lead_id,source_url')->orderBy('id')->lazy()->map(fn ($l) => [...array_map(fn ($c) => $l->{$c}, $columns), implode(', ', $l->tags ?? []), $l->sources->pluck('source_url')->implode(' ')]));
    }

    public function directory()
    {
        return ['ready' => Providers::ready('directory'), 'categories' => array_map(fn ($c) => $c[0], DirectorySearch::CATEGORIES)];
    }

    public function search(Request $request, DirectorySearch $directory)
    {
        $data = $request->validate(['category' => ['required', Rule::in(array_keys(DirectorySearch::CATEGORIES))], 'country_code' => 'required|string|regex:/^[A-Z]{2}$/', 'country' => 'required|string|max:80', 'city' => 'nullable|string|max:80']);

        return $directory->search($data['category'], $data['country_code'], $data['country'], $data['city'] ?? null);
    }

    public function save(Request $request, DirectorySearch $directory)
    {
        $data = $request->validate(['search' => 'required|string|size:40', 'ids' => 'required|array|max:100', 'ids.*' => 'string|max:60', 'icp_id' => 'nullable|integer']);
        $result = $directory->save($data['search'], $data['ids'], ! empty($data['icp_id']) ? Icp::findOrFail($data['icp_id']) : null);

        return ['saved' => count($result['saved']), 'skipped' => $result['skipped']];
    }

    public function icps()
    {
        return Icp::orderBy('name')->get();
    }

    public function saveIcp(Request $request, ?Icp $icp = null)
    {
        $list = ['nullable', 'array', 'max:30'];
        $data = $request->validate(['name' => 'required|string|max:120', 'product_category' => 'required|string|max:120', 'company_size' => 'nullable|string|max:120', 'min_order' => 'nullable|integer|min:1|max:10000000', 'use_case' => 'nullable|string|max:1000', 'keywords' => $list, 'signals' => $list, 'signals.*' => 'string|max:80', 'countries' => $list, 'business_types' => $list, 'exclusions' => $list, 'keywords.*' => 'string|max:80', 'countries.*' => 'string|max:80', 'business_types.*' => 'string|max:80', 'exclusions.*' => 'string|max:80']);
        $icp = $icp?->exists ? tap($icp)->update($data) : Icp::create($data);
        $this->leads->rescore($icp, all: true);

        return $icp;
    }

    public function deleteIcp(Icp $icp)
    {
        $icp->delete();

        return response()->noContent();
    }

    private function rules(): array
    {
        return ['company' => 'required|string|max:250', 'website' => 'nullable|string|max:250|regex:#^(https?://)?[^\s/]+\.[^\s]+$#i', 'country' => 'nullable|string|max:80', 'business_type' => 'nullable|string|max:80', 'contact_channel' => 'nullable|string|max:250', 'description' => 'nullable|string|max:2000'];
    }
}
