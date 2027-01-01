<?php

namespace App\Http\Controllers\Tenant;

use App\Guard\Rules;
use App\Http\Controllers\Controller;
use App\Jobs\WatchCompetitor;
use App\Market\Competitors;
use App\Market\PageChecker;
use App\Models\Competitor;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Http\Request;

/** Other shops, and how the own pages look to a search engine. */
class MarketController extends Controller
{
    public function competitors(Competitors $shops)
    {
        return $shops->overview();
    }

    public function add(Request $request, Competitors $shops, Rules $guard)
    {
        $this->allowed($guard);
        $shop = $shops->add($request->validate(['address' => 'required|string|max:255'])['address']);
        WatchCompetitor::dispatch($shop->id, $shop->tenant_id)->afterCommit();

        return response()->json($shops->overview(), 201);
    }

    public function look(Competitors $shops, Rules $guard)
    {
        $this->allowed($guard);
        // A shop that was read a moment ago has nothing new, and its server should not be bothered.
        foreach (Competitor::where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subHour()))->get() as $shop) {
            WatchCompetitor::dispatch($shop->id, $shop->tenant_id);
        }

        return $shops->overview();
    }

    public function remove(Competitor $competitor, Competitors $shops)
    {
        $competitor->delete();
        Audit::log('competitor.removed', $competitor->host);

        return $shops->overview();
    }

    public function pages(PageChecker $pages)
    {
        return $pages->overview();
    }

    public function check(PageChecker $pages, Rules $guard)
    {
        $this->allowed($guard);
        $pages->start();

        return response()->json($pages->overview(), 201);
    }

    private function allowed(Rules $guard): void
    {
        $guard->assertRunning();
        if ($guard->may('research') === 'never') {
            throw new UserError('Your rules say that the AI may not do research.');
        }
    }
}
