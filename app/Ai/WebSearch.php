<?php

namespace App\Ai;

use App\Support\SafeHttp;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Finds public pages. A super admin chooses the source; without one the agent skips this work and says so. */
class WebSearch
{
    public function __construct(private AiRouter $ai) {}

    public static function ready(): bool
    {
        $c = config('growvia.agent');

        return match ($c['search']) {
            'ai' => true, 'brave', 'tavily' => (bool) $c['search_key'], 'searxng' => (bool) $c['search_url'], default => false,
        };
    }

    /** @return list<array{url: string, title: string}> */
    public function find(string $query, int $max = 8): array
    {
        if (! self::ready()) {
            throw new UserError('Web search is not set up.');
        }
        ['search' => $driver, 'search_key' => $key, 'search_url' => $url] = config('growvia.agent');
        if ($driver === 'ai') {
            $rows = $this->ai->search($query) ?? throw new UserError('No AI provider in your list can search the web right now.');
        } else {
            try {
                $http = Http::timeout(20)->connectTimeout(8)->acceptJson()->withoutRedirecting();
                $response = match ($driver) {
                    'brave' => $http->withHeaders(['X-Subscription-Token' => $key])->get('https://api.search.brave.com/res/v1/web/search', ['q' => $query, 'count' => min(20, $max)]),
                    'tavily' => $http->withToken($key)->post('https://api.tavily.com/search', ['query' => $query, 'max_results' => min(20, $max)]),
                    'searxng' => $http->get(rtrim($url, '/').'/search', ['q' => $query, 'format' => 'json']),
                };
            } catch (ConnectionException) {
                throw new UserError('The search service did not answer.');
            }
            if (! $response->successful()) {
                throw new UserError(match (true) {
                    $response->status() === 403 && $driver === 'searxng' => 'The search server refuses JSON answers. Turn on the json format in its settings.',
                    in_array($response->status(), [401, 403], true) => 'The search service rejected the key.',
                    in_array($response->status(), [402, 429, 432, 433], true) => 'The search service has reached its limit.',
                    default => "The search service answered with error {$response->status()}.",
                });
            }
            $rows = $response->json($driver === 'brave' ? 'web.results' : 'results') ?? [];
        }

        return collect($rows)->filter(fn ($r) => preg_match('#^https?://#', $r['url'] ?? ''))->map(fn ($r) => ['url' => $r['url'], 'title' => strip_tags($r['title'] ?? $r['url'])])->unique('url')->take($max)->values()->all();
    }

    /**
     * Searches and reads what it finds: one page per website, never the shop's own. Nothing found is no error.
     *
     * @param  list<string>  $queries
     * @param  list<string>  $urls  Chosen pages. Then nothing is searched
     * @return list<array{url: string, title: string, description: string, text: string}>
     */
    public function pages(array $queries, array $urls = [], int $most = 5): array
    {
        if (! $urls && self::ready()) {
            foreach (array_slice(array_filter($queries), 0, 3) as $query) {
                foreach (rescue(fn () => $this->find($query, 5), [], false) as $hit) {
                    $urls[parse_url($hit['url'], PHP_URL_HOST)] ??= $hit['url'];
                }
            }
            unset($urls[parse_url((string) app(TenantContext::class)->tenant()->shop_url, PHP_URL_HOST) ?: '-']);
        }
        $pages = [];
        foreach (array_slice(array_values($urls), 0, $most + 3) as $url) {
            $page = count($pages) < $most ? rescue(fn () => SafeHttp::page($url), report: false) : null;
            if ($page && mb_strlen($page['text']) > 200) {
                $pages[] = array_intersect_key($page, ['url' => 1, 'title' => 1, 'description' => 1, 'text' => 1]);
            }
        }

        return $pages;
    }
}
