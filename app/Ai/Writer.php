<?php

namespace App\Ai;

use App\Catalog\Facts;
use App\Models\BrandProfile;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Support\Audit;

/** Turns AI answers into drafts people can review. */
class Writer
{
    public function __construct(private AiRouter $ai, private Prompts $prompts) {}

    public function listing(Product $product): ContentItem
    {
        $words = collect(ResearchProject::where('status', 'complete')->latest('id')->value('findings')['keywords'] ?? [])->pluck('words')->flatten()->all();
        $d = $this->ai->run($this->prompts->listing($product, $words))->data;

        return $this->save(['type' => 'listing', 'product_id' => $product->id, 'title' => $d['title'], 'body' => $d['description'], 'meta' => ['meta_title' => mb_substr($d['meta_title'], 0, 250), 'meta_description' => $d['meta_description'], 'keywords' => $d['keywords'], 'positioning' => $d['positioning'], 'faqs' => array_slice($d['faqs'], 0, 10)]], $d['to_confirm']);
    }

    public function content(string $type, ?string $channel, string $brief, ?Product $product = null, ?Campaign $campaign = null, ?ContentItem $parent = null): ContentItem
    {
        return $this->piece($type, $channel, $this->ai->run($this->prompts->content($type, $channel, $brief, $product, $campaign, $parent))->data, ['product_id' => $product?->id, 'campaign_id' => $campaign?->id, 'parent_id' => $parent?->id], $brief);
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

    private function piece(string $type, ?string $channel, array $d, array $links, ?string $brief): ContentItem
    {
        $channel ??= match ($type) {
            'social_caption' => 'Facebook', 'pin' => 'Pinterest', 'email' => 'E-mail', default => null
        };

        return $this->save($links + ['type' => $type, 'channel' => $channel, 'title' => $d['title'], 'body' => $d['body'], 'meta' => array_filter(['brief' => $brief, 'hashtags' => $d['hashtags'], 'image_idea' => $d['image_idea']])], $d['to_confirm']);
    }

    private function save(array $data, array $confirm): ContentItem
    {
        if ($confirm && ! empty($data['product_id'])) {
            $confirm = Facts::without($confirm, Product::find($data['product_id'])?->facts); // Asked and answered before.
        }
        $data['title'] = mb_substr($data['title'], 0, 250) ?: 'Untitled';

        return ContentItem::create($data + [
            'created_by' => Audit::userId(), 'agent_run_id' => $this->ai->agentRunId, 'prompt_version' => Prompts::version(),
            'warnings' => Prompts::warnings("{$data['title']} {$data['body']} ".json_encode($data['meta'], JSON_UNESCAPED_UNICODE), BrandProfile::first()),
            'questions' => array_map(fn ($q) => ['text' => $q, 'answer' => null], array_slice(array_values(array_filter($confirm)), 0, 5)) ?: null,
        ]);
    }
}
