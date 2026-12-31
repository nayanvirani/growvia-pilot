<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\Writer;
use App\Billing\LimitReached;
use App\Http\Controllers\Controller;
use App\Leads\DirectorySearch;
use App\Leads\Leads;
use App\Models\ContentItem;
use App\Models\Icp;
use App\Models\Lead;
use App\Platform\Providers;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    private const STATUSES = ['new', 'qualified', 'contacted', 'replied', 'won', 'lost'];

    public function __construct(private Leads $leads) {}

    public function index(Request $request)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in([...self::STATUSES, 'suppressed'])], 'icp' => 'nullable|integer', 'fit' => 'nullable|in:good,fair']);

        return Lead::with('sources:id,lead_id,type')
            ->when($f['search'] ?? null, fn ($q, $v) => $q->whereLike('company', "%{$v}%"))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v), fn ($q) => $q->where('status', '!=', 'suppressed'))
            ->when($f['icp'] ?? null, fn ($q, $v) => $q->where('icp_id', $v))
            ->when($f['fit'] ?? null, fn ($q, $v) => $q->where('fit_score', '>=', $v === 'good' ? 80 : 50))
            ->orderByDesc('fit_score')->orderByDesc('id')->paginate(25, ['id', 'company', 'country', 'business_type', 'fit_score', 'status']);
    }

    public function show(Lead $lead)
    {
        return $lead->load('icp:id,name', 'sources')->toArray() + ['message' => ContentItem::where('lead_id', $lead->id)->where('type', 'outreach')->latest('id')->first(['id', 'title', 'body', 'status', 'warnings'])];
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + ['source_url' => 'required|url:http,https|max:500', 'icp_id' => 'nullable|integer']);
        $icp = ! empty($data['icp_id']) ? Icp::findOrFail($data['icp_id']) : null;

        return response()->json($this->leads->add(array_diff_key($data, ['source_url' => 1, 'icp_id' => 1]), $data['source_url'], 'manual', $icp), 201);
    }

    public function update(Request $request, Lead $lead, WorkflowEngine $workflows)
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(self::STATUSES)], 'icp_id' => 'sometimes|nullable|integer', 'notes' => 'nullable|string|max:5000', 'contact_channel' => 'nullable|string|max:250']);
        if (! empty($data['icp_id'])) {
            Icp::findOrFail($data['icp_id']);
        }
        if ($lead->status === 'suppressed') {
            throw new UserError('This company is on your do-not-contact list.');
        }
        $lead->update($data);
        $moved = $lead->wasChanged('status');
        if ($lead->wasChanged('icp_id')) {
            $this->leads->score($lead);
        }
        if ($moved) {
            $this->moved($lead, $workflows);
            if ($lead->icp_id) {
                $this->leads->rescore($lead->icp()->first()); // Others of its kind learn from the answer.
            }
        }

        return $this->show($lead);
    }

    /** One decision for several companies at once. */
    public function many(Request $request, WorkflowEngine $workflows)
    {
        $data = $request->validate(['ids' => 'required|array|max:100', 'ids.*' => 'integer', 'status' => ['required', Rule::in([...self::STATUSES, 'suppressed'])]]);
        $leads = Lead::whereIn('id', $data['ids'])->whereNotIn('status', ['suppressed', $data['status']])->get();
        foreach ($leads as $lead) {
            if ($data['status'] === 'suppressed') {
                $this->leads->suppress($lead, null);
                Audit::log('lead.suppressed', $lead->company);
            } else {
                $lead->update(['status' => $data['status']]);
                $this->moved($lead, $workflows);
            }
        }
        Icp::whereIn('id', $leads->pluck('icp_id')->filter()->unique())->get()->each(fn ($icp) => $this->leads->rescore($icp));

        return ['changed' => $leads->count()];
    }

    private function moved(Lead $lead, WorkflowEngine $workflows): void
    {
        Audit::log('lead.status_changed', $lead->company, ['status' => $lead->status]);
        $workflows->fire('lead.status_changed', ['lead_id' => $lead->id, 'company' => $lead->company, 'status' => $lead->status, 'score' => $lead->fit_score], "lead:{$lead->id}:{$lead->status}:".$lead->updated_at->getTimestamp());
    }

    public function check(Lead $lead)
    {
        $this->leads->enrich($lead);

        return $this->show($lead->refresh());
    }

    public function message(Request $request, Lead $lead, Writer $writer, TenantContext $context)
    {
        $offer = $request->validate(['offer' => 'nullable|string|max:1000'])['offer'] ?? null;
        if ($lead->status === 'suppressed') {
            throw new UserError('This company is on your do-not-contact list.');
        }
        $writer->outreach($lead->load('sources'), $offer ?: 'We sell '.lcfirst($context->tenant()->profile['products'] ?? 'our products').' and look for shops that would like to stock them.');

        return response()->json($this->show($lead), 201);
    }

    public function suppress(Request $request, Lead $lead)
    {
        $this->leads->suppress($lead, $request->validate(['reason' => 'nullable|string|max:250'])['reason'] ?? null);
        Audit::log('lead.suppressed', $lead->company);

        return response()->noContent();
    }

    public function import(Request $request)
    {
        $data = $request->validate(['file' => 'required|file|max:5120|mimes:csv,txt', 'icp_id' => 'nullable|integer']);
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
        $columns = ['company', 'website', 'country', 'business_type', 'contact_channel', 'fit_score', 'status', 'notes'];

        return Csv::download('leads.csv', [...$columns, 'sources'], Lead::with('sources:id,lead_id,source_url')->orderBy('id')->lazy()->map(fn ($l) => [...array_map(fn ($c) => $l->{$c}, $columns), $l->sources->pluck('source_url')->implode(' ')]));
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
        $data = $request->validate(['name' => 'required|string|max:120', 'product_category' => 'required|string|max:120', 'company_size' => 'nullable|string|max:120', 'use_case' => 'nullable|string|max:1000', 'keywords' => $list, 'countries' => $list, 'business_types' => $list, 'exclusions' => $list, 'keywords.*' => 'string|max:80', 'countries.*' => 'string|max:80', 'business_types.*' => 'string|max:80', 'exclusions.*' => 'string|max:80']);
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
