<?php

namespace App\Growth;

use App\Catalog\Keywords;
use App\Models\ChannelAccount;
use App\Models\Keyword;
use App\Models\SearchFigure;
use App\Platform\Features;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** What people typed into Google before they saw the shop, from Search Console. */
class SearchWords
{
    /** Shown often, but not yet near the top: a better text can bring visitors soon. */
    private const NEAR = [4, 20];

    private const OFTEN = 30;

    /** How many good words are added to the list for the AI at once. */
    private const LEARN = 25;

    public function __construct(private TenantContext $context) {}

    /** @param array{word: list<array>, page: list<array>} $read */
    public function save(ChannelAccount $account, array $read): void
    {
        $now = now();
        $rows = [];
        foreach ($read as $kind => $list) {
            foreach ($list as $r) {
                $rows[] = ['tenant_id' => $account->tenant_id, 'channel_account_id' => $account->id, 'kind' => $kind, 'name' => mb_substr($r['name'], 0, 500), 'clicks' => $r['clicks'], 'views' => $r['views'], 'position' => round(min(99999, $r['position']), 1),
                    'clicks_before' => $r['clicks_before'] ?? null, 'position_before' => isset($r['position_before']) ? round(min(99999, $r['position_before']), 1) : null, 'read_at' => $now];
            }
        }
        DB::transaction(function () use ($account, $rows) {
            SearchFigure::where('channel_account_id', $account->id)->delete();
            foreach (array_chunk($rows, 300) as $part) {
                SearchFigure::insert($part);
            }
        });
        // Real words of real people are the best ones for texts. Hidden ones stay hidden.
        Keywords::add(self::chances()->limit(self::LEARN)->pluck('name')->all(), 'From Google search');
    }

    private static function chances()
    {
        return SearchFigure::where('kind', 'word')->whereBetween('position', self::NEAR)->where('views', '>=', self::OFTEN)->orderByDesc('views')->orderBy('id');
    }

    public function overview(array $f): array
    {
        $account = ChannelAccount::where('provider', 'google')->where('status', 'connected')->orderBy('id')->get()->first(fn ($a) => ! empty($a->selected['search']));
        $kind = ($f['show'] ?? '') === 'pages' ? 'page' : 'word';
        $sum = SearchFigure::where('kind', 'page')->selectRaw('SUM(clicks) as clicks, SUM(views) as views, SUM(clicks_before) as clicks_before')->toBase()->first();
        $query = ($f['show'] ?? '') === 'chances' ? self::chances() : SearchFigure::where('kind', $kind)->orderByDesc('clicks')->orderByDesc('views')->orderBy('id');
        $page = $query->when($f['search'] ?? null, fn ($q, $v) => $q->whereLike('name', "%{$v}%"))->paginate(25, ['id', 'name', 'clicks', 'views', 'position', 'clicks_before', 'position_before']);
        $known = $kind === 'word' ? Keyword::whereIn('word', $page->getCollection()->map(fn ($r) => mb_strtolower($r->name)))->pluck('hidden', 'word') : collect();
        $page->through(fn ($r) => $r->toArray() + ['known' => $known->has(mb_strtolower($r->name))]);

        return [
            'connected' => $account !== null, 'possible' => (bool) config('growvia.google.search'), 'site' => $account?->selected['search'], 'read_at' => SearchFigure::latest('read_at')->value('read_at'),
            'clicks' => (int) $sum->clicks, 'views' => (int) $sum->views, 'clicks_before' => $sum->clicks_before === null ? null : (int) $sum->clicks_before, 'chances' => self::chances()->count(), 'page' => $page,
        ];
    }

    /** For the keyword list: how often each word was seen in Google. */
    public static function addTo($keywords): void
    {
        $seen = Features::on('search', app(TenantContext::class)->tenant()) ? SearchFigure::where('kind', 'word')->whereIn('name', $keywords->pluck('word'))->get(['name', 'views', 'position'])->keyBy('name') : collect();
        $keywords->each(fn ($k) => $k->google = isset($seen[$k->word]) ? $seen[$k->word]->only(['views', 'position']) : null);
    }
}
