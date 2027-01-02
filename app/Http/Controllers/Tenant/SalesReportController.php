<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\ReportUpload;
use App\Models\Store;
use App\Platform\Levels;
use App\Platform\Providers;
use App\Stores\Markets;
use App\Stores\Reports;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Marketplaces: what each one allows, and the reports a seller uploads. */
class SalesReportController extends Controller
{
    public function index(Levels $levels)
    {
        $stores = Store::where('status', '!=', 'disconnected')->where('platform', '!=', 'web')->orderBy('name')->get(['id', 'platform', 'name', 'mode', 'status']);
        $markets = collect(Markets::REPORTS)->map(fn ($m, $key) => ['key' => $key, 'name' => $m[0], 'panel' => $m[1], 'group' => $m[2], 'currency' => $m[3], 'stores' => $stores->where('platform', $key)->values()->all()])->values();

        $mine = $levels->show();

        return [
            'levels' => $mine, 'rules' => Levels::rules(array_unique(array_column($mine, 'key'))),
            'markets' => $markets,
            'actions' => Markets::ACTIONS,
            'kinds' => array_map(fn ($k) => ['name' => $k['name'], 'fields' => array_map(fn ($f) => ['name' => $f[0], 'needed' => $f[1] === 1, 'one_of' => is_string($f[1]) ? $f[1] : null], $k['fields'])], Reports::KINDS),
            // Used channels first, then examples of what the others allow.
            'allowed' => $stores->unique(fn ($s) => "{$s->platform}{$s->mode}")->where('platform', '!=', 'csv')->map(fn ($s) => ['name' => Markets::name($s->platform), 'live' => $s->mode === 'live', 'yours' => true, 'can' => Markets::can($s->platform, $s->mode === 'live')])->values()
                ->concat(collect(Providers::STORES)->filter(fn ($p) => ! isset(Markets::REPORTS[$p]) || Providers::ready($p))->diff($stores->where('mode', 'live')->pluck('platform'))->map(fn ($p) => ['name' => Markets::name($p), 'live' => true, 'yours' => false, 'can' => Markets::can($p, true)])->values())
                ->when(! $stores->where('mode', 'file')->where('platform', '!=', 'csv')->count(), fn ($c) => $c->push(['name' => 'Report upload', 'live' => false, 'yours' => false, 'can' => Markets::can('other', false)])),
            'uploads' => ReportUpload::with('store:id,name,platform')->latest('id')->limit(30)->get(['id', 'store_id', 'kind', 'file', 'saved', 'left_out', 'from', 'to', 'created_at']),
        ];
    }

    /** Step 1: what is in the file. */
    public function open(Request $request, Reports $reports)
    {
        $data = $this->file($request);

        return $reports->open($request->file('file'), $data['platform'], $data['kind']);
    }

    /** Step 2 looks at every row, step 3 saves the good ones. */
    public function save(Request $request, Reports $reports, TenantContext $context)
    {
        $data = $this->file($request) + $request->validate([
            'name' => 'required|string|max:120', 'currency' => 'required|string|size:3|uppercase', 'match' => 'required|array|max:20', 'match.*' => 'nullable|integer|min:0|max:500', 'check' => 'boolean',
            'from' => 'nullable|date_format:Y-m-d|before_or_equal:tomorrow', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from|before_or_equal:tomorrow',
        ]);
        set_time_limit(120);
        $checked = $reports->check($request->file('file'), $data['kind'], array_map(fn ($v) => $v === null ? null : (int) $v, $data['match']), $data['currency'], $context->tenant()->timezone);
        $out = ['ready' => count($checked['rows']), 'problem_count' => count($checked['problems']), 'problems' => array_slice($checked['problems'], 0, 50), 'from' => $checked['from'], 'to' => $checked['to'], 'money' => match ($data['kind']) {
            'orders' => round(array_sum(array_column($checked['rows'], 'total')), 2), 'ads' => round(array_sum(array_column($checked['rows'], 'spend')), 2), default => null,
        }];
        if ($data['check'] ?? false) {
            return $out;
        }

        return $out + ['saved' => $reports->save($data['platform'], $data['name'], $data['currency'], $data['kind'], $request->file('file')->getClientOriginalName(), $checked, ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null], $request->user()->id)->saved];
    }

    private function file(Request $request): array
    {
        return $request->validate(['file' => 'required|file|max:15360|extensions:csv,txt,tsv,xlsx', 'platform' => ['required', Rule::in(array_keys(Markets::REPORTS))], 'kind' => ['required', Rule::in(array_keys(Reports::KINDS))]], ['file.extensions' => 'Choose a CSV or Excel file (.csv, .txt or .xlsx). Save an older .xls file as .xlsx first.']);
    }
}
