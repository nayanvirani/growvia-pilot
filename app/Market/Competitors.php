<?php

namespace App\Market;

use App\Agent\ShopReader;
use App\Models\Competitor;
use App\Models\CompetitorChange;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Looks at the public pages of other shops once a week and compares them with the last look. Counting, no AI. */
class Competitors
{
    public const MOST = 10;

    /** From this many products on, the public list is cut off, so a missing one says nothing. */
    private const FULL = 100;

    public function __construct(private TenantContext $context, private ShopReader $reader) {}

    public function add(string $address): Competitor
    {
        $url = preg_match('#^https?://#i', $address) ? $address : "https://{$address}";
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        if ($host === '' || ! str_contains($host, '.')) {
            throw new UserError('Enter the address of the shop, for example shop.com');
        }
        if ($host === preg_replace('/^www\./', '', (string) parse_url((string) $this->context->tenant()->shop_url, PHP_URL_HOST))) {
            throw new UserError('This is your own shop.');
        }
        if (Competitor::where('host', $host)->exists()) {
            throw new UserError('You already watch this shop.');
        }
        if (Competitor::count() >= self::MOST) {
            throw new UserError('You can watch up to '.self::MOST.' shops. Remove one first.');
        }
        $one = Competitor::create(['name' => mb_substr($host, 0, 120), 'host' => $host, 'url' => mb_substr(strtolower((string) parse_url($url, PHP_URL_SCHEME)).'://'.parse_url($url, PHP_URL_HOST), 0, 255), 'next_at' => now()])->refresh();
        Audit::log('competitor.added', $host);

        return $one;
    }

    /** Early on Monday, so the news is there when the week is planned. */
    public function nextMonday(): CarbonImmutable
    {
        return CarbonImmutable::now($this->context->tenant()->timezone)->next(CarbonImmutable::MONDAY)->setTime(5, 0)->utc();
    }

    /** @return int How many changes were found */
    public function look(Competitor $c): int
    {
        $c->update(['next_at' => $this->nextMonday()]); // First, so a failure is not repeated every minute.
        try {
            $robots = Robots::of($c->url);
            if (! $robots->allows("{$c->url}/")) {
                throw new UserError('This shop does not want to be read by programs.');
            }
            $shop = $this->reader->read($c->url, $robots->allows(...));
        } catch (UserError $e) {
            $c->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300), 'checked_at' => now()]);

            return 0;
        }
        $home = $shop['pages'][0];
        $now = ['products' => [], 'articles' => []];
        foreach (array_slice($shop['products'], 0, 250) as $p) {
            $now['products'][$p['url'] ?? $p['external_id']] = [mb_substr($p['title'], 0, 200), is_numeric($p['price']) ? round((float) $p['price'], 2) : null];
        }
        foreach ($shop['links'] as $link) {
            if (preg_match('#/(blogs?|news|journal|stories|guides?)/(?:[^/?]+/)*([a-z0-9-]{8,})/?$#i', $link, $m)) {
                $now['articles'][$link] = ucfirst(str_replace('-', ' ', $m[2]));
            }
        }
        preg_match('/[^.!|]{0,40}\bfree (?:shipping|delivery)\b[^.!|]{0,60}/iu', $home['text'], $m);
        $delivery = isset($m[0]) ? mb_substr(trim($m[0]), 0, 200) : null;
        preg_match('/[^.!|]{0,50}(?:\d{1,2}\s?% off|\bbuy \w+,? get \w+|\bsale ends\b|\bsale until\b)[^.!|]{0,60}/iu', $home['text'], $m);
        $offer = isset($m[0]) ? mb_substr(trim($m[0]), 0, 200) : null;
        $says = mb_substr(trim((string) ($home['description'] ?: $home['title'])), 0, 300) ?: null;
        $changes = $c->snapshot ? $this->compare($c, $now, $shop['currency'], $delivery, $offer) : [];
        foreach ($changes as $change) {
            CompetitorChange::create($change + ['competitor_id' => $c->id]);
        }
        CompetitorChange::where('created_at', '<', now()->subDays(180))->delete();
        $c->update(['name' => $c->name === $c->host && $home['title'] !== '' ? mb_substr(trim(preg_split('/\s[|–—-]\s/u', $home['title'])[0]), 0, 120) : $c->name, 'status' => 'ok', 'error' => null, 'delivery' => $delivery, 'offer' => $offer, 'says' => $says, 'currency' => $shop['currency'], 'products' => count($now['products']), 'snapshot' => $now, 'checked_at' => now()]);

        return count($changes);
    }

    /** @return list<array{kind: string, title: string, compare: ?string, url: ?string}> */
    private function compare(Competitor $c, array $now, string $currency, ?string $delivery, ?string $offer): array
    {
        $old = $c->snapshot;
        $own = Product::where('status', 'active')->whereNotNull('price')->where('currency', $currency)->limit(1000)->get(['title', 'price']);
        $found = [];
        $add = function (string $kind, string $title, ?string $url, ?string $compare = null) use (&$found) {
            $found[] = ['kind' => $kind, 'title' => mb_substr($title, 0, 300), 'compare' => $compare ? mb_substr($compare, 0, 300) : null, 'url' => $url];
        };
        $prices = [];
        foreach ($c->currency === $currency ? array_intersect_key($now['products'], $old['products']) : [] as $url => [$title, $price]) {
            $before = $old['products'][$url][1];
            if ($price > 0 && $before > 0 && abs($price - $before) >= 0.01 * $before) {
                $prices[] = [abs($price - $before) / $before, $title, $url, $price, $before];
            }
        }
        rsort($prices);
        foreach (array_slice($prices, 0, 5) as [, $title, $url, $price, $before]) {
            $mine = $this->similar($title, $own);
            $add('price', ($price < $before ? 'Lowered' : 'Raised')." “{$title}” from {$currency} ".$this->number($before).' to '.$this->number($price), $url, $mine ? "You ask {$currency} ".$this->number((float) $mine->price)." for “{$mine->title}”." : null);
        }
        if (count($prices) > 5) {
            $add('price', 'Changed '.(count($prices) - 5).' more prices', $c->url);
        }
        // An empty list means that it could not be read, not that everything is gone.
        if ($old['products'] && $now['products']) {
            $new = array_diff_key($now['products'], $old['products']);
            if ($new && count($old['products']) < self::FULL) {
                $add('new', 'Added '.count($new).(count($new) === 1 ? ' product: ' : ' products, such as ').'“'.reset($new)[0].'”', array_key_first($new));
            }
            $gone = array_diff_key($old['products'], $now['products']);
            if ($gone && count($now['products']) < self::FULL) {
                $add('gone', 'No longer shows '.count($gone).(count($gone) === 1 ? ' product: ' : ' products, such as ').'“'.reset($gone)[0].'”', $c->url);
            }
        }
        if ($delivery !== $c->delivery && $delivery) {
            $add('delivery', "Now says about delivery: “{$delivery}”", $c->url);
        }
        if ($offer && $offer !== $c->offer) {
            $add('offer', "Has an offer: “{$offer}”", $c->url, 'Look at what stays for you before you do the same.');
        }
        foreach (array_slice(array_diff_key($now['articles'], $old['articles']), 0, 3) as $url => $title) {
            $add('article', "Wrote about: {$title}", $url);
        }

        return $found;
    }

    /** Lowest, middle and highest price of a shop, next to the middle one of the own shop. Null when too few prices were read. */
    private static function band(Competitor $c, ?float $own): ?array
    {
        $prices = collect($c->snapshot['products'] ?? [])->pluck(1)->filter(fn ($p) => $p > 0);

        return $prices->count() < 5 ? null : ['low' => $prices->min(), 'middle' => round((float) $prices->median(), 2), 'high' => $prices->max(), 'prices' => $prices->count(), 'own' => $own];
    }

    private function number(float $n): string
    {
        return number_format($n, fmod($n, 1.0) ? 2 : 0);
    }

    /** The own product that shares most words of the name, and at least two. */
    private function similar(string $title, $own): ?Product
    {
        $words = fn (string $t) => array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t)), fn ($w) => mb_strlen($w) > 2));
        $theirs = $words($title);
        [$best, $most] = [null, 1];
        foreach ($own as $p) {
            $same = count(array_intersect($theirs, $words($p->title)));
            if ($same > $most) {
                [$best, $most] = [$p, $same];
            }
        }

        return $best;
    }

    public function overview(): array
    {
        $shops = Competitor::orderBy('name')->get(['id', 'name', 'host', 'url', 'status', 'error', 'delivery', 'offer', 'currency', 'products', 'checked_at', 'next_at', 'snapshot']);
        $own = Product::where('status', 'active')->where('price', '>', 0)->limit(2000)->get(['price', 'currency'])->groupBy('currency')->map(fn ($g) => $g->count() >= 3 ? round((float) $g->median('price'), 2) : null);
        $shops->each(fn ($s) => $s->setAttribute('band', self::band($s, $own[$s->currency] ?? null))->makeHidden('snapshot'));
        $seen = $shops->pluck('host')->all();
        $known = [];
        foreach (ResearchProject::where('status', 'complete')->latest('id')->limit(5)->pluck('sources') as $sources) {
            foreach ($sources ?? [] as $s) {
                $host = preg_replace('/^www\./', '', (string) parse_url($s['url'], PHP_URL_HOST));
                if ($host && ! in_array($host, $seen, true)) {
                    $known[$host] ??= $s['title'] ?: $host;
                }
            }
        }

        return [
            'shops' => $shops, 'most' => self::MOST, 'changes' => CompetitorChange::with('competitor:id,name')->where('created_at', '>=', now()->subDays(60))->latest('id')->limit(40)->get(),
            'found' => array_map(fn ($host, $title) => compact('host', 'title'), array_slice(array_keys($known), 0, 6), array_slice(array_values($known), 0, 6)), 'own' => Product::where('status', 'active')->count(),
        ];
    }
}
