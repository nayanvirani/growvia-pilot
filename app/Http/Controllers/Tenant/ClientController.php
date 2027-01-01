<?php

namespace App\Http\Controllers\Tenant;

use App\Billing\PlanLimits;
use App\Growth\Figures;
use App\Http\Controllers\Controller;
use App\Models\AiUsage;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Product;
use App\Reports\Sales;
use App\Support\Audit;
use App\Support\Csv;
use App\Tenancy\TenantContext;
use App\Tenancy\Workspaces;
use Illuminate\Http\Request;

/** Client workspaces of an agency, and the agency's own brand in them. */
class ClientController extends Controller
{
    public function __construct(private TenantContext $context, private PlanLimits $limits) {}

    public function index(Request $request)
    {
        $agency = $this->context->tenant();
        abort_if($agency->parent_id !== null, 404);
        $clients = $agency->clients()->withCount('users')->withExists(['users as mine' => fn ($q) => $q->whereKey($request->user()->id)])->orderBy('name')->get(['id', 'name', 'status', 'onboarded_at', 'created_at', 'credit_limit']);
        $count = fn ($query) => $query->whereIn('tenant_id', $clients->modelKeys())->groupBy('tenant_id')->selectRaw('tenant_id, COUNT(*) as n')->toBase()->pluck('n', 'tenant_id');
        $products = $count(Product::acrossTenants());
        $credits = AiUsage::acrossTenants()->whereIn('tenant_id', $clients->modelKeys())->where('created_at', '>=', now()->startOfMonth())->where('status', '!=', 'failed')
            ->groupBy('tenant_id')->selectRaw('tenant_id, SUM(credits) as n')->toBase()->pluck('n', 'tenant_id');
        $pending = $count(Approval::acrossTenants()->where('status', 'pending'));

        return [
            'clients' => $clients->map(fn ($c) => $c->only(['id', 'name', 'status', 'users_count', 'created_at', 'credit_limit']) + ['mine' => (bool) $c->mine, 'onboarded' => $c->onboarded_at !== null, 'products' => $products[$c->id] ?? 0, 'pending' => $pending[$c->id] ?? 0, 'credits' => (int) ($credits[$c->id] ?? 0)]),
            'limit' => $this->limits->limit('workspaces'), 'white_label' => $this->limits->limit('white_label') > 0,
            'branding' => ($agency->branding ?? []) + ['name' => null, 'logo_url' => null, 'support_email' => null],
        ];
    }

    /** The last 30 days of every client this person can open, side by side. */
    public function report(Request $request)
    {
        return ['days' => 30, 'clients' => $this->figures($request)];
    }

    public function exportReport(Request $request)
    {
        $rows = $this->figures($request);

        return Csv::download('clients.csv', ['client', 'currency', 'orders', 'sales', 'sales_30_days_before', 'ad_spend', 'money_given_back', 'products', 'weak_listings', 'posts_published', 'new_leads', 'waiting_for_approval'], (function () use ($rows) {
            foreach ($rows as $c) {
                foreach ($c['money'] ?: [['currency' => '', 'orders' => 0, 'sales' => 0, 'before' => null, 'ads' => null, 'back' => 0]] as $i => $m) {
                    // Figures without a currency stand in the first line only, so that a sum stays right.
                    yield [$c['name'], $m['currency'], $m['orders'], $m['sales'], $m['before'], $m['ads'], $m['back'], ...($i ? ['', '', '', '', ''] : [$c['products'], $c['weak'], $c['posts'], $c['leads'], $c['pending']])];
                }
            }
        })());
    }

    private function figures(Request $request): array
    {
        $agency = $this->context->tenant();
        abort_if($agency->parent_id !== null, 404);
        $clients = $agency->clients()->where('status', 'active')->whereHas('users', fn ($q) => $q->whereKey($request->user()->id))->orderBy('name')->limit(200)->get();

        return $clients->map(fn ($c) => $this->context->run($c, function () use ($c) {
            $sales = Sales::period(30, $c->timezone);
            $ads = collect(Figures::ads() ?? [])->keyBy(fn ($a) => $a['currency'] ?? '');
            $back = collect($sales['refunds'])->keyBy('currency');
            $sold = collect($sales['currencies'])->keyBy('currency');

            return ['id' => $c->id, 'name' => $c->name,
                'money' => $sold->keys()->concat($ads->keys())->concat($back->keys())->unique()->values()->map(fn ($k) => [
                    'currency' => (string) $k, 'orders' => $sold[$k]['orders'] ?? 0, 'sales' => $sold[$k]['total'] ?? 0, 'before' => $sales['comparable'] ? $sold[$k]['earlier'] ?? 0 : null, 'ads' => $ads[$k]['spend'] ?? null, 'back' => $back[$k]['total'] ?? 0,
                ])->all(),
                'products' => Product::where('status', 'active')->count(), 'weak' => Product::where('status', 'active')->where('score', '<', 50)->count(), 'pending' => Approval::where('status', 'pending')->count(),
                'posts' => ContentItem::where('published_at', '>=', now()->subDays(30))->count(), 'leads' => Lead::where('created_at', '>=', now()->subDays(30))->count()];
        }))->all();
    }

    public function store(Request $request, Workspaces $workspaces)
    {
        $this->ownerOnly();
        $name = $request->validate(['name' => 'required|string|max:120'])['name'];

        return response()->json(['id' => $workspaces->addClient($this->context->tenant(), $name)->id], 201);
    }

    /** For an owner of the agency who was not one when the client was added. */
    public function join(Request $request, int $client)
    {
        $this->ownerOnly();
        $tenant = $this->context->tenant()->clients()->findOrFail($client);
        $tenant->users()->syncWithoutDetaching([$request->user()->id => ['role' => 'owner']]);
        $this->context->run($tenant, fn () => Audit::log('member.joined', $request->user()->email, ['role' => 'owner']));

        return response()->noContent();
    }

    /** The clients share the AI credits of the agency. A limit keeps one of them from using them all. */
    public function limit(Request $request, int $client)
    {
        $this->ownerOnly();
        $tenant = $this->context->tenant()->clients()->findOrFail($client);
        $data = $request->validate(['credit_limit' => 'present|nullable|integer|min:0|max:1000000']);
        $tenant->update($data);
        Audit::log('client.credit_limit', $tenant->name, $data);

        return response()->noContent();
    }

    public function brand(Request $request)
    {
        $this->ownerOnly();
        abort_unless($this->limits->limit('white_label') > 0, 403, 'Your plan does not include your own brand.');
        $data = $request->validate(['name' => 'nullable|string|max:80', 'logo_url' => 'nullable|url:https|max:500', 'support_email' => 'nullable|email|max:190']);
        $this->context->tenant()->update(['branding' => array_filter($data) ?: null]);
        Audit::log('workspace.brand_changed', $data['name'] ?? null);

        return $this->index($request);
    }

    private function ownerOnly(): void
    {
        abort_if($this->context->tenant()->parent_id !== null, 404);
        abort_unless($this->context->role() === 'owner', 403, 'Only an owner can do this.');
    }
}
