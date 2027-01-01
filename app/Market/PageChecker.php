<?php

namespace App\Market;

use App\Jobs\CheckPages;
use App\Models\CompetitorChange;
use App\Models\PageCheck;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\SafeHttp;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use DOMXPath;

/** Reads the own shop like a search engine does and lists what keeps its pages from being found or chosen. */
class PageChecker
{
    public const MOST = 80;

    /** Problem => how bad it is, its name, and what to do. */
    public const PROBLEMS = [
        'error' => ['now', 'The page does not open', 'Open the page yourself. If the product is gone, send visitors to a similar one.'],
        'hidden' => ['now', 'The page tells Google not to show it', 'Look for a setting like “Hide from search engines” in your shop or theme, and turn it off for this page.'],
        'blocked' => ['now', 'Programs may not read the page', 'Your robots.txt file blocks it. Ask the person who looks after your shop to allow it.'],
        'elsewhere' => ['now', 'The page names another page as the original', 'Google may show only the other one. Check the “canonical” setting of this page.'],
        'no_title' => ['now', 'No title', 'Write a title of 20 to 65 characters with the product name.'],
        'same_title' => ['improve', 'Several pages have the same title', 'Give each page its own title.'],
        'short_title' => ['improve', 'The title is very short', 'Add what it is and for whom, up to 65 characters.'],
        'long_title' => ['improve', 'The title is too long', 'Google cuts titles after about 65 characters. Put the important words first.'],
        'no_description' => ['improve', 'No description for Google', 'Write one or two sentences, up to 155 characters.'],
        'no_heading' => ['improve', 'No main heading', 'Each page needs one large heading. Usually the theme adds it.'],
        'no_alt' => ['improve', 'Pictures without a text', 'Describe each picture in a few words. Google and people who cannot see it need that.'],
        'no_product_data' => ['improve', 'No product data for Google', 'Google shows price and stock only when the page carries product data. Most themes have a setting for it.'],
        'slow' => ['improve', 'The page answers slowly', 'It took longer than 2 seconds until the page began to arrive. Visitors leave. Remove apps or plugins you do not need, or ask your hosting company.'],
        'heavy' => ['improve', 'The page loads many files', 'More than 60 scripts, style files and pictures without delayed loading. Remove apps you do not use, and let the theme load pictures later.'],
        'no_links' => ['improve', 'No other page links to it', 'Visitors and Google find it only by search. Link to it from a category or from a product that fits.'],
        'not_in_map' => ['improve', 'Missing in the sitemap', 'Your shop normally adds pages by itself. Check that the product is active and visible.'],
    ];

    /** Problems a new listing text solves. */
    private const TEXTS = ['no_title', 'same_title', 'short_title', 'long_title', 'no_description'];

    public function __construct(private TenantContext $context) {}

    public function start(): void
    {
        $tenant = $this->context->tenant();
        $state = $tenant->page_check ?? [];
        if (($state['status'] ?? '') === 'running' && now()->subMinutes(15)->lt($state['touched_at'])) {
            throw new UserError('The check is already running.');
        }
        $base = $this->base($tenant) ?? throw new UserError('I do not know your shop address yet. Connect your shop, or enter it when you start the AI agent.');
        $tenant->update(['page_check' => ['status' => 'running', 'base' => $base, 'started_at' => now()->toIso8601String(), 'touched_at' => now()->toIso8601String(), 'queue' => null, 'before' => $state['result'] ?? null, 'result' => $state['result'] ?? null]]);
        CheckPages::dispatch(0, $tenant->id)->afterCommit();
    }

    private function base(Tenant $tenant): ?string
    {
        $url = $tenant->shop_url ?: Product::whereNotNull('url')->value('url') ?: Store::whereIn('platform', ['shopify', 'woocommerce'])->where('status', 'connected')->value('domain');
        $p = $url ? parse_url(preg_match('#^https?://#i', $url) ? $url : "https://{$url}") : null;

        return isset($p['host']) ? strtolower($p['scheme']).'://'.strtolower($p['host']) : null;
    }

    /** Checks pages until the time is over. @return bool Whether there is more to do */
    public function work(callable $timeUp): bool
    {
        $tenant = $this->context->tenant();
        $state = $tenant->page_check;
        if (($state['status'] ?? '') !== 'running') {
            return false;
        }
        $robots = Robots::of($state['base']);
        if ($state['queue'] === null) {
            [$map, $complete] = $this->sitemap($state['base'], $robots);
            $host = $this->host($state['base']);
            $urls = [$state['base'].'/' => null];
            foreach (Product::where('status', 'active')->whereNotNull('url')->orderBy('score')->limit(self::MOST)->pluck('id', 'url') as $url => $id) {
                if ($this->host($url) === $host) {
                    $urls[$url] = $id;
                }
            }
            foreach ($map as $url) {
                if (count($urls) >= self::MOST) {
                    break;
                }
                $urls += $this->host($url) === $host && ! array_any(array_keys($urls), fn ($u) => $this->same($u, $url)) ? [$url => null] : [];
            }
            PageCheck::query()->delete();
            $state = ['queue' => array_map(fn ($url, $id) => [$url, $id, $complete && ! array_any($map, fn ($m) => $this->same($m, $url))], array_keys($urls), $urls), 'total' => count($urls), 'found' => count($map), 'linked' => [], 'whole' => $complete && count($urls) < self::MOST] + $state;
            $tenant->update(['page_check' => $state]);
        }
        while ($state['queue']) {
            [$url, $id, $unlisted] = array_shift($state['queue']);
            [$title, $problems, $links] = $robots->allows($url) ? $this->page($url, $id !== null) : [null, ['blocked' => 1], []];
            $state['linked'] = array_values(array_unique([...$state['linked'] ?? [], ...$links]));
            if ($unlisted && ! isset($problems['error'])) {
                $problems['not_in_map'] = 1;
            }
            PageCheck::create(['url' => $url, 'product_id' => Product::whereKey($id)->value('id'), 'title' => $title, 'problems' => $problems]);
            $state['touched_at'] = now()->toIso8601String();
            $tenant->update(['page_check' => $state]);
            if ($state['queue'] && $timeUp()) {
                return true;
            }
        }
        $this->twins();
        $this->alone($state);
        $pages = PageCheck::get(['problems']);
        $now = fn ($p) => array_any(array_keys($p->problems), fn ($k) => self::PROBLEMS[$k][0] === 'now');
        $result = ['pages' => $pages->count(), 'ok' => $pages->filter(fn ($p) => ! $p->problems)->count(), 'now' => $pages->filter($now)->count(), 'improve' => $pages->filter(fn ($p) => $p->problems && ! $now($p))->count(), 'at' => now()->toIso8601String()];
        $tenant->update(['page_check' => ['status' => 'done', 'queue' => [], 'linked' => []] + ['result' => $result] + $state]);
        Audit::alert($result['now'] ? "Google check: {$result['now']} ".($result['now'] === 1 ? 'page needs' : 'pages need').' a repair.' : 'Google check: no page needs an urgent repair.', $result['now'] ? 'warning' : 'info', '/research/google');

        return false;
    }

    public function interrupted(): void
    {
        $tenant = $this->context->tenant();
        if (($tenant->page_check['status'] ?? '') === 'running') {
            $tenant->update(['page_check' => ['status' => 'failed'] + $tenant->page_check]);
        }
    }

    private function host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    private function same(string $a, string $b): bool
    {
        $plain = fn ($u) => $this->host($u).rtrim(rawurldecode((string) parse_url($u, PHP_URL_PATH)), '/');

        return $plain($a) === $plain($b);
    }

    /** @return array{0: list<string>, 1: bool} The pages, and whether all of it was read */
    private function sitemap(string $base, Robots $robots): array
    {
        $open = $robots->sitemaps ?: ["{$base}/sitemap.xml"];
        $pages = [];
        $read = 0;
        $complete = true;
        while ($open && $read < 8 && count($pages) < 5000) {
            $map = array_shift($open);
            $read++;
            $xml = $this->host($map) === $this->host($base) ? rescue(function () use ($map) {
                [, $r] = SafeHttp::get($map, 'application/xml', 8_000_000);

                return $r->successful() ? $r->body() : null;
            }, null, false) : null;
            if ($xml === null) {
                $complete = false;

                continue;
            }
            preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)#i', $xml, $m);
            $links = array_map(fn ($l) => html_entity_decode($l, ENT_QUOTES | ENT_XML1), $m[1]);
            stripos($xml, '<sitemapindex') !== false ? $open = [...$open, ...$links] : $pages = [...$pages, ...$links];
        }

        return [array_values(array_unique($pages)), $complete && ! $open && $pages !== []];
    }

    /** @return array{0: ?string, 1: array<string, int>, 2: list<string>} The title, problem => how often, and short names of the own pages it links to */
    private function page(string $url, bool $product): array
    {
        try {
            [$final, $r] = SafeHttp::get($url);
        } catch (UserError) {
            return [null, ['error' => 1], []];
        }
        if (! $r->successful()) {
            return [null, ['error' => 1], []];
        }
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$r->body(), LIBXML_NONET | LIBXML_NOERROR);
        $x = new DOMXPath($dom);
        $text = fn (string $path) => trim(preg_replace('/\s+/u', ' ', (string) $x->evaluate("string({$path})")));
        $lower = "translate(@name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')";
        $title = $text('//head/title') ?: $text('//title[not(ancestor::*[local-name()="svg"])]');
        $length = mb_strlen($title);
        $robots = mb_strtolower($text("//meta[{$lower}='robots']/@content").' '.$text("//meta[{$lower}='googlebot']/@content").' '.$r->header('X-Robots-Tag'));
        $original = $text("//link[@rel='canonical']/@href");
        $pictures = $x->query('//img[@src and not(@role="presentation") and not(@aria-hidden="true")]');
        $silent = count(array_filter(iterator_to_array($pictures), fn ($i) => ! $i->hasAttribute('alt')));

        $links = [];
        foreach ($x->query('//a[@href]') as $a) {
            $to = SafeHttp::absolute($final, trim($a->getAttribute('href')));
            if ($this->host($to) === $this->host($final) && ! $this->same($to, $final)) {
                $links[$this->short($to)] = true;
            }
        }
        $files = $x->query('//script[@src] | //link[@rel="stylesheet"] | //img[@src and not(@loading="lazy")]')->length;
        $wait = (float) ($r->handlerStats()['starttransfer_time'] ?? 0);

        return [mb_substr($title, 0, 300) ?: null, array_filter([
            'hidden' => (int) (bool) preg_match('/\b(noindex|none)\b/', $robots), 'elsewhere' => (int) ($original !== '' && ! $this->same(SafeHttp::absolute($final, $original), $final)),
            'no_title' => (int) ($length === 0), 'short_title' => (int) ($length > 0 && $length < 15), 'long_title' => (int) ($length > 70), 'no_description' => (int) ($text("//meta[{$lower}='description']/@content") === ''),
            'no_heading' => (int) ($x->query('//h1')->length === 0), 'no_alt' => $silent, 'no_product_data' => (int) ($product && ! preg_match('/"@type"\s*:\s*(\[[^\]]*)?"Product/', $r->body()) && stripos($r->body(), 'schema.org/Product') === false),
            'slow' => (int) ($wait > 2), 'heavy' => $files > 60 ? $files : 0,
        ]), array_map(strval(...), array_keys($links))];
    }

    /** Enough to recognise a page again, and short enough to remember thousands. */
    private function short(string $url): string
    {
        return substr(md5($this->host($url).rtrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/')), 0, 12);
    }

    /** Only said when every page of the shop was read. Otherwise the link may be on a page nobody looked at. Pages kept away from Google need none. */
    private function alone(array $state): void
    {
        if (! ($state['whole'] ?? false)) {
            return;
        }
        $linked = array_flip($state['linked'] ?? []);
        foreach (PageCheck::get() as $p) {
            if (! $this->same($p->url, $state['base'].'/') && ! isset($linked[$this->short($p->url)]) && ! array_intersect_key($p->problems, ['error' => 1, 'blocked' => 1, 'hidden' => 1])) {
                $p->update(['problems' => $p->problems + ['no_links' => 1]]);
            }
        }
    }

    /** Pages that share a title. */
    private function twins(): void
    {
        foreach (PageCheck::whereNotNull('title')->get()->groupBy(fn ($p) => mb_strtolower($p->title))->filter(fn ($g) => $g->count() > 1) as $group) {
            $group->each(fn ($p) => $p->update(['problems' => $p->problems + ['same_title' => 1]]));
        }
    }

    public function overview(): array
    {
        $tenant = $this->context->tenant();
        $state = $tenant->page_check ?? [];
        $groups = [];
        foreach (($state['status'] ?? '') === 'running' ? [] : PageCheck::orderBy('id')->get() as $p) {
            foreach ($p->problems as $key => $n) {
                $groups[$key]['pages'][] = ['url' => $p->url, 'title' => $p->title, 'product_id' => $p->product_id, 'n' => $n];
            }
        }
        $list = [];
        foreach (self::PROBLEMS as $key => [$level, $name, $todo]) {
            if (isset($groups[$key])) {
                $ids = in_array($key, self::TEXTS, true) ? array_values(array_unique(array_filter(array_column($groups[$key]['pages'], 'product_id')))) : [];
                $list[] = ['key' => $key, 'level' => $level, 'name' => $name, 'todo' => $todo, 'count' => count($groups[$key]['pages']), 'pages' => array_slice($groups[$key]['pages'], 0, 25), 'products' => array_slice($ids, 0, 25)];
            }
        }

        return [
            'address' => $state['base'] ?? $this->base($tenant), 'status' => $state['status'] ?? null, 'done' => ($state['total'] ?? 0) - count($state['queue'] ?? []), 'total' => $state['total'] ?? null,
            'result' => $state['result'] ?? null, 'before' => $state['before'] ?? null, 'most' => self::MOST, 'problems' => $list,
            'articles' => CompetitorChange::with('competitor:id,name')->where('kind', 'article')->latest('id')->limit(5)->get(),
        ];
    }
}
