<?php

namespace App\Platform;

use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Models\TextRating;
use App\Studio\Ratings;

/** Whether customers use what the AI writes. Only counts: no text and no remark of a customer is shown. */
class TextQuality
{
    public function figures(int $days = 30): array
    {
        $since = now()->subDays($days);
        $used = "status IN ('approved', 'scheduled', 'published')";
        $edited = ContentVersion::acrossTenants()->whereColumn('content_item_id', 'content_items.id')->where('reason', 'edit')->selectRaw('1')->toBase();
        $texts = ContentItem::acrossTenants()->whereNotNull('prompt_version')->where('created_at', '>=', $since)
            ->select(['type', 'status'])->selectRaw('CASE WHEN EXISTS ('.$edited->toSql().') THEN 1 ELSE 0 END as edited', $edited->getBindings());
        $rows = ContentItem::acrossTenants()->fromSub($texts->toBase(), 'content_items')->groupBy('type')
            ->selectRaw("type, COUNT(*) as written, SUM(CASE WHEN {$used} THEN 1 ELSE 0 END) as used, SUM(CASE WHEN {$used} AND edited = 0 THEN 1 ELSE 0 END) as unchanged, SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected")
            ->toBase()->get()->keyBy('type');
        $ratings = TextRating::acrossTenants()->where('created_at', '>=', $since);
        $votes = (clone $ratings)->groupBy('type')->selectRaw('type, SUM(CASE WHEN good THEN 1 ELSE 0 END) as good, COUNT(*) as n')->toBase()->get()->keyBy('type');
        $reasons = array_fill_keys(array_keys(Ratings::REASONS), 0);
        foreach ((clone $ratings)->where('good', false)->whereNotNull('reasons')->select(['id', 'reasons'])->lazyById(500) as $r) {
            foreach (array_intersect($r->reasons, array_keys($reasons)) as $key) {
                $reasons[$key]++;
            }
        }
        arsort($reasons);
        $types = $rows->map(fn ($r, $type) => ['type' => $type] + array_map('intval', array_diff_key((array) $r, ['type' => 1])) + ['good' => (int) ($votes[$type]->good ?? 0), 'bad' => (int) (($votes[$type]->n ?? 0) - ($votes[$type]->good ?? 0))])
            ->sortByDesc('written')->values();

        return [
            'days' => $days, 'types' => $types->all(),
            'total' => array_map(fn ($k) => (int) $types->sum($k), ['written' => 'written', 'used' => 'used', 'unchanged' => 'unchanged', 'rejected' => 'rejected']) + ['good' => (int) $votes->sum('good'), 'bad' => (int) ($votes->sum('n') - $votes->sum('good'))],
            'reasons' => array_map(fn ($k, $n) => ['reason' => $k, 'n' => $n], array_keys($reasons), $reasons),
        ];
    }
}
