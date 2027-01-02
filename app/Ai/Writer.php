<?php

namespace App\Ai;

use App\Agent\Agent;
use App\Catalog\Facts;
use App\Catalog\Keywords;
use App\Catalog\MarketTexts;
use App\Growth\Knowledge;
use App\Models\BrandProfile;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Product;
use App\Support\Audit;
use App\Tenancy\TenantContext;

/** Turns AI answers into drafts people can review. */
class Writer
{
    public function __construct(private AiRouter $ai, private Prompts $prompts) {}

    public function listing(Product $product, ?string $wish = null): ContentItem
    {
        $d = $this->ai->run($this->prompts->listing($product, Keywords::for($product), $wish))->data;
        Knowledge::wonder($product, $d['ask_owner']);

        return $this->save(['type' => 'listing', 'product_id' => $product->id, 'title' => $d['title'], 'body' => $d['description'], 'meta' => ['meta_title' => mb_substr($d['meta_title'], 0, 250), 'meta_description' => $d['meta_description'], 'keywords' => $d['keywords'], 'positioning' => $d['positioning'], 'faqs' => array_slice($d['faqs'], 0, 10)]], $d['to_confirm']);
    }

    /** For one marketplace. Limits are kept here, whatever the AI answers. */
    public function market(Product $product, string $market, ?string $language = null): ContentItem
    {
        $rules = MarketTexts::rules($market);
        $d = $this->ai->run($this->prompts->market($product, MarketTexts::markets()[$market], $rules, Keywords::for($product), $language))->data;
        $title = mb_strlen($d['title']) > $rules['title'] ? rtrim(preg_replace('/\s+\S*$/u', '', mb_substr($d['title'], 0, $rules['title'])), ' ,-') : $d['title'];

        return $this->save(['type' => 'market_listing', 'channel' => $market, 'product_id' => $product->id, 'title' => $title, 'body' => $d['description'], 'meta' => array_filter([
            'bullets' => array_slice(array_values(array_filter(array_map(trim(...), $d['bullets']))), 0, $rules['bullets']), 'search_words' => MarketTexts::words($d['search_words'], $title, $rules['words']), 'language' => $language,
        ])], $d['to_confirm']);
    }

    public function content(string $type, ?string $channel, string $brief, ?Product $product = null, ?Campaign $campaign = null, ?ContentItem $parent = null, ?string $language = null): ContentItem
    {
        $pages = $type === 'blog_post' ? $this->sources($brief, $product) : [];
        $answer = $this->ai->run($this->prompts->content($type, $channel, $brief, $product, $campaign, $parent, $language, $pages));
        $d = $answer->data;
        $more = array_filter([
            'meta_title' => mb_substr($d['meta_title'] ?? '', 0, 250), 'meta_description' => mb_substr($d['meta_description'] ?? '', 0, 500), 'faqs' => array_slice($d['faqs'] ?? [], 0, 10),
            'scenes' => self::scenes($d['scenes'] ?? []), 'sources' => array_values(array_map(fn ($s) => ['title' => mb_substr($s['title'] ?: $s['url'], 0, 250), 'url' => $s['url']], array_intersect_key($pages, array_flip($d['sources_used'] ?? [])))),
        ]);
        $item = $this->piece($type, $channel, $d, ['product_id' => $product?->id, 'campaign_id' => $campaign?->id, 'parent_id' => $parent?->id], $brief, $more);
        if ($language && $answer->model !== 'templates') { // A template only repeats the words of the brief.
            $item->update(['meta' => $item->meta + ['language' => $language]]);
        }

        return $item;
    }

    /** One idea, as a draft of its own with the picture and address of the product. */
    public function idea(string $type, string $brief, ?Product $product, ?Campaign $campaign = null, ?ContentItem $parent = null, ?string $language = null): ContentItem
    {
        $item = $this->content($type, null, $brief, $product, $campaign, $parent, $language);
        $item->update(['meta' => ($item->meta ?? []) + array_filter(['image_url' => $product?->images[0] ?? null, 'link' => $product?->url])]);

        return $item;
    }

    /** Pages a blog post may refer to. Without a web search, or when the owner does not want it, the post is written without. */
    private function sources(string $brief, ?Product $product): array
    {
        return Agent::rules(app(TenantContext::class)->tenant())['sources']['web'] ? app(WebSearch::class)->pages([trim(mb_substr($brief, 0, 200).' '.($product ? $product->title : ''))], most: 4) : [];
    }

    private static function scenes(array $scenes): array
    {
        return array_map(fn ($s) => ['seconds' => max(1, min(60, $s['seconds'])), 'picture' => mb_substr($s['picture'], 0, 500), 'words' => mb_substr($s['words'], 0, 600)], array_slice($scenes, 0, 12));
    }

    /** A listing in another language is for the owner to use: the shop keeps its own text. */
    public function translate(ContentItem $from, string $language): ContentItem
    {
        $d = $this->ai->run($this->prompts->translate($from, $language))->data;
        $old = $from->meta ?? [];
        $kept = array_diff_key(array_intersect_key($old, array_flip(['brief', 'image_idea', 'link', 'image_url', 'faqs_off', 'sources'])), str_contains($old['image_url'] ?? '', '/media/') ? ['image_url' => 1] : []);
        $new = ['meta_title' => mb_substr($d['meta_title'], 0, 250), 'meta_description' => mb_substr($d['meta_description'], 0, 500), 'hashtags' => array_slice($d['hashtags'], 0, 20), 'faqs' => array_slice($d['faqs'], 0, 10),
            'scenes' => array_map(fn ($s, $i) => ['seconds' => $old['scenes'][$i]['seconds'] ?? $s['seconds']] + $s, $s = self::scenes($d['scenes'] ?? []), array_keys($s))];
        $item = $this->save([
            'type' => $from->type === 'listing' ? 'translated_listing' : $from->type, 'channel' => $from->channel, 'product_id' => $from->product_id, 'campaign_id' => $from->campaign_id, 'parent_id' => $from->id,
            'title' => $d['title'], 'body' => $d['body'], 'meta' => array_filter(array_intersect_key($new, array_filter($old)) + $kept) + ['language' => $language],
        ], []);
        if ($wrong = self::numbers($from->title.' '.$from->body.' '.json_encode(array_intersect_key($old, $new), JSON_UNESCAPED_UNICODE), $item->title.' '.$item->body.' '.json_encode(array_intersect_key($item->meta, $new), JSON_UNESCAPED_UNICODE))) {
            $item->update(['warnings' => [...($item->warnings ?? []), ...$wrong]]);
        }
        $was = $from->title.' '.$from->body.' '.json_encode($old, JSON_UNESCAPED_UNICODE);
        $is = $item->title.' '.$item->body.' '.json_encode($item->meta, JSON_UNESCAPED_UNICODE);
        $other = array_filter(Prompts::wordsIn(BrandProfile::first(), $language, $was), fn ($word) => mb_stripos($is, $word) === false);
        if ($other) {
            $item->update(['warnings' => [...($item->warnings ?? []), ...array_map(fn ($own, $word) => "Your word list says “{$word}” for “{$own}”. It is not in this text", array_keys($other), $other)]]);
        }

        return $item;
    }

    /** Prices and sizes must survive a translation. "1,299" and "1.299" are the same number here. */
    public static function numbers(string $before, string $after): array
    {
        [$old, $new] = [self::figures($before), self::figures($after)];

        return array_slice([
            ...array_map(fn ($n) => "The number {$n} is missing in the translation", array_diff($old, $new)),
            ...array_map(fn ($n) => "The number {$n} is not in the original text", array_diff($new, $old)),
        ], 0, 5);
    }

    /** Numbers of a text that its facts do not have. @return list<string> */
    public static function invented(string $facts, string $text): array
    {
        return array_values(array_diff(self::figures($text), self::figures($facts)));
    }

    private static function figures(string $text): array
    {
        $text = strtr($text, array_combine(preg_split('//u', '०१२३४५६७८९૦૧૨૩૪૫૬૭૮૯০১২৩৪৫৬৭৮৯௦௧௨௩௪௫௬௭௮௯౦౧౨౩౪౫౬౭౮౯٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), array_map(strval(...), array_merge(...array_fill(0, 6, range(0, 9))))));
        preg_match_all('/\d+(?:[.,\x{00A0}\x{202F}]\d+)*/u', $text, $m);

        return array_values(array_unique(array_map(fn ($n) => preg_replace('/\D/', '', $n), $m[0])));
    }

    /** @return list<ContentItem> */
    public function plan(array $products, array $ideas, int $posts, int $emails): array
    {
        $ids = array_column($products, 'id');
        $items = array_slice($this->ai->run($this->prompts->contentPlan($products, $ideas, $posts, $emails))->data['items'], 0, $posts + $emails);

        return array_map(fn ($d) => $this->piece(in_array($d['type'], ['email', 'pin'], true) ? $d['type'] : 'social_caption', null, $d, ['product_id' => in_array($d['product_id'], $ids, true) ? $d['product_id'] : null], null), $items);
    }

    public function outreach(Lead $lead, string $offer, ?ContentItem $earlier = null): ContentItem
    {
        $d = $this->ai->run($earlier ? $this->prompts->reminder($lead, $offer, $earlier) : $this->prompts->outreach($lead, $offer))->data;

        return $this->save(['type' => 'outreach', 'lead_id' => $lead->id, 'title' => $d['subject'], 'body' => $d['body'], 'meta' => []], []);
    }

    private function piece(string $type, ?string $channel, array $d, array $links, ?string $brief, array $more = []): ContentItem
    {
        $channel ??= match ($type) {
            'social_caption' => 'Facebook', 'pin' => 'Pinterest', 'email' => 'E-mail', default => null
        };

        return $this->save($links + ['type' => $type, 'channel' => $channel, 'title' => $d['title'], 'body' => $d['body'], 'meta' => array_filter(['brief' => $brief, 'hashtags' => $d['hashtags'], 'image_idea' => $d['image_idea']]) + $more], $d['to_confirm']);
    }

    private function save(array $data, array $confirm): ContentItem
    {
        if ($confirm && ! empty($data['product_id'])) {
            $confirm = Facts::without($confirm, Product::find($data['product_id'])?->facts); // Asked and answered before.
        }
        $data['title'] = mb_substr($data['title'], 0, 250) ?: 'Untitled';

        $item = ContentItem::create($data + [
            'created_by' => Audit::userId(), 'agent_run_id' => $this->ai->agentRunId, 'prompt_version' => Prompts::version(),
            'warnings' => Prompts::warnings("{$data['title']} {$data['body']} ".json_encode($data['meta'], JSON_UNESCAPED_UNICODE), BrandProfile::first()),
            'questions' => array_map(fn ($q) => ['text' => $q, 'answer' => null], array_slice(array_values(array_filter($confirm)), 0, 5)) ?: null,
        ]);
        if ($alike = Alike::warning($item)) {
            $item->update(['warnings' => [...($item->warnings ?? []), $alike]]);
        }

        return $item;
    }
}
