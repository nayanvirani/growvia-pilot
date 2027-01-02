<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminLog;
use App\Models\PlatformRule;
use App\Platform\Providers;
use App\Stores\Markets;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What each platform allows. Workspaces see the rules of the platforms they use. */
class PlatformRuleController extends Controller
{
    public function index()
    {
        return ['rules' => PlatformRule::orderBy('checked_on')->get()->map(fn ($r) => $r->toArray() + ['name' => Markets::name($r->platform), 'old' => $r->checked_on->lt(now()->subDays(180))]), 'platforms' => self::platforms(), 'today' => now()->toDateString()];
    }

    private static function platforms(): array
    {
        $keys = array_unique([...array_keys(Markets::REPORTS), ...Providers::STORES, ...Providers::CHANNELS]);

        return array_combine($keys, array_map(Markets::name(...), $keys));
    }

    public function save(Request $request, ?PlatformRule $rule = null)
    {
        $new = ! $rule?->exists;
        $d = $request->validate(['platform' => ['required', Rule::in(array_keys(self::platforms()))], 'text' => 'required|string|min:10|max:400', 'source' => ['required', 'string', 'max:500', 'url:https'], 'checked_on' => 'required|date_format:Y-m-d|before_or_equal:tomorrow|after:2020-01-01'], ['source.url' => 'Use the address of the page where the rule stands. It starts with https://.']);
        $rule = $new ? PlatformRule::create($d) : tap($rule)->update($d);
        AdminLog::record($new ? 'platform_rule.added' : 'platform_rule.changed', Markets::name($rule->platform));

        return response()->json($rule, $new ? 201 : 200);
    }

    public function destroy(PlatformRule $rule)
    {
        $rule->delete();
        AdminLog::record('platform_rule.deleted', Markets::name($rule->platform));

        return response()->noContent();
    }
}
