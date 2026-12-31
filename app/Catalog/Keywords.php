<?php

namespace App\Catalog;

use App\Models\Keyword;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/** The words buyers use, from research or typed by the team. Nobody measured how often they are searched. */
class Keywords
{
    private const MOST = 500;

    /** What one request to the AI carries. */
    private const SENT = 40;

    public static function collect(ResearchProject $project): void
    {
        foreach ($project->findings['keywords'] ?? [] as $group) {
            self::add($group['words'] ?? [], $group['theme'] ?? null, $project->id);
        }
    }

    /** Known words stay as they are, so one that was taken out does not come back. */
    public static function add(array $words, ?string $theme = null, ?int $projectId = null): int
    {
        $words = array_unique(array_filter(array_map(fn ($w) => mb_substr(trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $w))), 0, 120), $words), fn ($w) => self::parts($w) !== []));
        $words = array_slice($words, 0, max(0, self::MOST - Keyword::count()));
        $row = ['tenant_id' => app(TenantContext::class)->id(), 'theme' => mb_substr((string) $theme, 0, 120) ?: null, 'research_project_id' => $projectId, 'created_at' => now(), 'updated_at' => now()];

        return $words ? Keyword::insertOrIgnore(array_map(fn ($w) => ['word' => $w] + $row, array_values($words))) : 0;
    }

    /** For a listing: words that fit the product come first. @return list<string> */
    public static function for(Product $product): array
    {
        return self::ranked($product)->take(self::SENT)->pluck('word')->all();
    }

    /** Words that share something with the title, but are not in the listing yet. @return list<string> */
    public static function missing(Product $product): array
    {
        $text = mb_strtolower(implode(' ', [$product->title, $product->description, $product->meta_title, $product->meta_description]));

        return self::ranked($product)->filter(fn ($k) => $k->fits > 0 && array_any(self::parts($k->word), fn ($p) => ! str_contains($text, $p)))->take(6)->pluck('word')->values()->all();
    }

    /** Adds how many active products contain every part of each word. Read in parts, so a large shop does not fill the memory. */
    public static function use(Collection $keywords): void
    {
        $parts = $keywords->map(fn ($k) => self::parts($k->word))->all();
        $n = array_fill_keys(array_keys($parts), 0);
        $products = $parts ? Product::where('status', 'active')->select(['id', 'title', 'description', 'meta_title', 'meta_description'])->toBase()->lazyById(2000) : [];
        foreach ($products as $p) {
            $text = mb_strtolower("{$p->title} {$p->description} {$p->meta_title} {$p->meta_description}");
            foreach ($parts as $i => $all) {
                foreach ($all as $part) {
                    if (! str_contains($text, $part)) {
                        continue 2;
                    }
                }
                $n[$i]++;
            }
        }
        $keywords->each(fn ($k, $i) => $k->products = $n[$i]);
    }

    private static function ranked(Product $product): Collection
    {
        $title = mb_strtolower($product->title);

        return Keyword::where('hidden', false)->latest('id')->limit(self::MOST)->get(['id', 'word'])
            ->each(fn ($k) => $k->fits = count(array_filter(self::parts($k->word), fn ($p) => str_contains($title, $p))))
            ->sortBy([['fits', 'desc'], ['id', 'desc']])->values();
    }

    /** "Buy cotton runner" is "buy", "cotton" and "runner". Very short parts say nothing. @return list<string> */
    private static function parts(string $word): array
    {
        $all = array_values(array_unique(preg_split('/[^\p{L}\p{M}\p{N}]+/u', $word, -1, PREG_SPLIT_NO_EMPTY)));

        return array_values(array_filter($all, fn ($p) => mb_strlen($p) > 2)) ?: $all;
    }
}
