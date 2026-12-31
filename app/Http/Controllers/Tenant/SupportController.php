<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Feedback;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\SupportRequest;
use App\Models\Workflow;
use App\Platform\Opinions;
use App\Platform\Support;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Help: requests to the platform, and search over everything in the workspace. */
class SupportController extends Controller
{
    /** Where search looks: model, columns, address, and what the reader sees below the name. */
    private const PLACES = [
        'Products' => [Product::class, ['title', 'sku'], '/products/', 'sku'],
        'Texts' => [ContentItem::class, ['title'], '/studio/', 'channel'],
        'Companies' => [Lead::class, ['company', 'website'], '/leads/', 'country'],
        'Campaigns' => [Campaign::class, ['name'], '/campaigns/', null],
        'Research' => [ResearchProject::class, ['title'], '/research/', 'country'],
        'Automations' => [Workflow::class, ['name'], '/automations/', null],
    ];

    public function __construct(private TenantContext $context) {}

    public function index(Request $request)
    {
        $manages = $this->context->can('workspace.manage');

        return [
            // Payments are for owners and admins. Everyone else sees what they asked themselves.
            'requests' => SupportRequest::with('plan:id,name', 'user:id,name')->when(! $manages, fn ($q) => $q->where('user_id', $request->user()->id))->latest('id')->limit(20)->get(),
            'plans' => $manages ? Plan::where('active', true)->orderBy('sort')->get(['id', 'name', 'price_inr']) : [],
            'support_email' => $this->context->tenant()->brand()['support_email'] ?? config('growvia.support_email'),
            'today' => now($this->context->tenant()->timezone)->toDateString(),
        ];
    }

    public function store(Request $request, Support $support)
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(SupportRequest::KINDS)]])['kind'];
        abort_if($kind !== 'question' && ! $this->context->can('workspace.manage'), 403, 'Only owners and admins can ask about the plan and payments.');
        $plan = ['required', Rule::exists('plans', 'id')->where('active', true)];
        $data = $request->validate(match ($kind) {
            'payment' => [
                'plan_id' => $plan, 'months' => 'required|integer|between:1,36', 'amount' => 'required|numeric|gt:0|max:999999999', 'currency' => 'required|string|size:3|uppercase',
                'method' => ['required', Rule::in(array_diff(Payment::METHODS, ['complimentary']))], 'reference' => 'required|string|max:120', 'paid_on' => 'required|date|before_or_equal:+1 day', 'message' => 'nullable|string|max:3000',
            ],
            'plan' => ['plan_id' => $plan, 'message' => 'nullable|string|max:3000'],
            'credits' => ['credits' => 'required|integer|between:1,10000000', 'message' => 'nullable|string|max:3000'],
            'question' => ['message' => 'required|string|max:3000'],
        });

        return response()->json($support->open($request->user(), ['kind' => $kind] + $data), 201);
    }

    /** Anyone in the workspace may say what they think. Client workspaces talk to their agency instead. */
    public function feedback(Request $request)
    {
        abort_if($this->context->tenant()->parent_id !== null, 403, 'Your agency manages this workspace. Tell them directly.');
        $data = $request->validate(['score' => 'required|integer|between:1,5', 'hours_saved' => 'nullable|integer|between:0,168', 'would_pay' => ['nullable', Rule::in(Opinions::PAY)], 'missing' => 'nullable|string|max:3000']);
        Feedback::create($data + ['user_id' => $request->user()->id]);
        $request->user()->update(['feedback_at' => now()]);

        return response()->noContent(201);
    }

    public function feedbackLater(Request $request)
    {
        $request->user()->update(['feedback_at' => now()]);

        return response()->noContent();
    }

    public function search(Request $request)
    {
        $words = trim($request->validate(['q' => 'required|string|min:2|max:80'])['q']);
        $match = fn (array $columns) => fn ($q) => array_map(fn ($c) => $q->orWhereLike($c, "%{$words}%"), $columns);
        $found = [];
        foreach (self::PLACES as $group => [$model, $columns, $path, $below]) {
            foreach ($model::where($match($columns))->latest('id')->limit(5)->get(['id', $columns[0], ...array_filter([$below])]) as $row) {
                $found[] = ['group' => $group, 'title' => $row->{$columns[0]}, 'text' => $below ? $row->{$below} : null, 'to' => $path.$row->id];
            }
        }
        // Customers are personal data, so only roles that may open their page find them here.
        if ($this->context->can('content.write')) {
            foreach (Contact::where($match(['email', 'name']))->latest('id')->limit(5)->get(['id', 'email', 'name']) as $c) {
                $found[] = ['group' => 'Customers', 'title' => $c->name ?: $c->email, 'text' => $c->name ? $c->email : null, 'to' => '/customers?search='.rawurlencode($c->email)];
            }
        }

        return $found;
    }
}
