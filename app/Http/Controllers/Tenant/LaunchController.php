<?php

namespace App\Http\Controllers\Tenant;

use App\Growth\AdStart;
use App\Growth\Countries;
use App\Growth\Launches;
use App\Growth\Suppliers;
use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Models\Document;
use App\Models\Idea;
use App\Models\Launch;
use App\Models\Purchase;
use App\Models\Task;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Suppliers side by side, plans for new products, and countries to sell in. */
class LaunchController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function suppliers()
    {
        return Suppliers::show($this->context->tenant());
    }

    /** What an offer says besides the price. A person enters it, because papers write it in too many ways. */
    public function terms(Request $request, Document $document)
    {
        abort_if($document->kind !== 'offer', 404);
        $d = $request->validate(['pieces' => 'nullable|integer|between:1,10000000', 'days' => 'nullable|integer|between:0,730', 'proof' => 'nullable|in:seen,paper,missing']);
        $document->update(['terms' => array_filter($d, fn ($v) => $v !== null) ?: null]);

        return response()->noContent();
    }

    public function purchase(Request $request, ?Purchase $purchase = null)
    {
        $new = ! $purchase?->exists;
        $need = $new ? 'required' : 'sometimes';
        $d = $request->validate(['supplier' => [$need, 'string', 'max:150'], 'what' => [$need, 'string', 'max:200'], 'ordered_on' => [$need, 'date', 'before_or_equal:tomorrow'], 'promised_on' => 'sometimes|nullable|date', 'came_on' => 'sometimes|nullable|date|before_or_equal:tomorrow']);
        $from = $d['ordered_on'] ?? $purchase?->ordered_on?->toDateString();
        foreach (['promised_on', 'came_on'] as $day) {
            abort_if(isset($d[$day]) && $d[$day] < $from, 422, 'This day is before the day of the order.');
        }
        abort_if($new && Purchase::count() >= 2000, 422, 'There are 2,000 orders in the list. Delete old ones first.');
        $purchase = $new ? Purchase::create($d) : tap($purchase)->update($d);
        Audit::log('purchase.saved', $purchase->what);

        return response()->json(['id' => $purchase->id], $new ? 201 : 200);
    }

    public function forgetPurchase(Purchase $purchase)
    {
        $purchase->delete();
        Audit::log('purchase.deleted', $purchase->what);

        return response()->noContent();
    }

    public function launches()
    {
        return Launch::latest('id')->limit(Launches::MOST)->get()->map(fn ($l) => $l->only(['id', 'name', 'status', 'currency', 'looked']) + ['start_on' => $l->start_on->toDateString(), 'money' => $l->result['money'], 'goal' => Launches::goal($l)]);
    }

    public function launch(Launch $launch)
    {
        return Launches::one($launch);
    }

    public function saveLaunch(Request $request, ?Launch $launch = null)
    {
        $d = $request->validate(['name' => 'required|string|min:3|max:150', 'price' => 'required|numeric|between:0.01,99999999', 'cost' => 'required|numeric|between:0,99999999', 'pieces' => 'required|integer|between:1,1000000', 'ads' => 'nullable|numeric|between:0,99999999', 'expect' => 'nullable|integer|between:1,1000000', 'start_on' => 'required|date|after:today|before:+2 years', 'idea_id' => 'nullable|integer']);
        $idea = isset($d['idea_id']) ? Idea::findOrFail($d['idea_id']) : null;
        unset($d['idea_id']);

        return ['id' => Launches::save($d, $this->context->tenant(), $idea, $launch?->exists ? $launch : null)->id];
    }

    public function beginLaunch(Launch $launch)
    {
        Launches::begin($launch);

        return response()->noContent();
    }

    /** The product in the shop that came out of the plan. */
    public function launched(Request $request, Launch $launch)
    {
        $launch->update($request->validate(['product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $this->context->id())]]));

        return response()->noContent();
    }

    public function forgetLaunch(Launch $launch)
    {
        Task::whereIn('id', array_filter(array_column($launch->steps, 'task_id')))->where('status', '!=', 'done')->delete();
        $launch->delete();
        Audit::log('launch.deleted', $launch->name);

        return response()->noContent();
    }

    public function countries()
    {
        return Countries::show($this->context->tenant());
    }

    public function country(Request $request, string $code)
    {
        abort_unless(isset(AdStart::COUNTRIES[$code]), 404);
        $d = $request->validate(['delivery' => 'nullable|numeric|between:0,99999999', 'days' => 'nullable|integer|between:0,365', 'duty' => 'nullable|numeric|between:0,500', 'dearer' => 'nullable|integer|between:-90,900', 'papers' => 'nullable|in:clear,open,hard', 'note' => 'nullable|string|max:500', 'source' => 'nullable|url:https,http|max:300']);
        Country::updateOrCreate(['code' => $code], $d + ['looked_on' => now($this->context->tenant()->timezone)->toDateString()]);

        return response()->noContent();
    }

    public function forgetCountry(string $code)
    {
        Country::where('code', $code)->firstOrFail()->delete();

        return response()->noContent();
    }
}
