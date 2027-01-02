<?php

namespace App\Workflows;

use App\Models\Approval;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use Illuminate\Support\Collection;

/** What each automation brought in 30 days, and why people said no to its work. Counted without AI. */
class Brought
{
    public const DAYS = 30;

    /** Minutes a person would need by hand. Rough on purpose, and shown as “about”. */
    private const MINUTES = ['draft_listing' => 15, 'draft_content' => 15, 'create_report' => 20, 'start_research' => 30, 'create_task' => 2, 'notify' => 1, 'pause_posts' => 5, 'update_crm' => 5, 'add_tag' => 1, 'ask_approval' => 0];

    /** So many “no” answers, and at least this share, before a better version is offered. */
    private const NO = [3, 0.25];

    /** @param Collection<int, Workflow> $workflows @return array<int, array> By workflow */
    public static function of(Collection $workflows): array
    {
        $sums = [];
        $texts = [];
        WorkflowRun::whereIn('workflow_id', $workflows->pluck('id'))->where('created_at', '>=', now()->subDays(self::DAYS))->latest('id')->limit(3000)->select(['id', 'workflow_id', 'status', 'log', 'context->content_item_id as item'])->cursor()
            ->each(function ($r) use (&$sums, &$texts) {
                $s = &$sums[$r->workflow_id];
                $s ??= ['ran' => 0, 'worked' => 0, 'asked' => 0, 'no' => 0, 'minutes' => 0, 'why' => [], 'better' => false];
                $s['ran']++;
                $s['worked'] += $r->status === 'succeeded' ? 1 : 0;
                foreach ($r->log ?? [] as $l) {
                    $s['minutes'] += $l['outcome'] === 'done' ? self::MINUTES[$l['name']] ?? 0 : 0;
                }
                if ($r->item) {
                    $texts[(int) $r->item] = $r->workflow_id;
                }
            });
        foreach (array_chunk(array_keys($texts), 1000) as $ids) {
            foreach (Approval::whereIn('content_item_id', $ids)->whereIn('status', ['approved', 'executed', 'rejected', 'failed', 'waiting'])->latest('id')->get(['id', 'content_item_id', 'status', 'note']) as $a) {
                $s = &$sums[$texts[$a->content_item_id]];
                $s['asked']++;
                if ($a->status === 'rejected') {
                    $s['no']++;
                    if ($a->note && count($s['why']) < 5) {
                        $s['why'][] = mb_substr($a->note, 0, 200);
                    }
                }
            }
        }
        unset($s);
        foreach ($workflows as $w) {
            if (isset($sums[$w->id])) {
                $s = &$sums[$w->id];
                $s['better'] = $s['no'] >= self::NO[0] && self::NO[1] <= $s['no'] / $s['asked'] && $s['why'] && self::writes($w->steps) && ! $w->draft;
                unset($s);
            }
        }

        return $sums;
    }

    public static function writes(array $steps): bool
    {
        return array_any($steps, fn ($s) => in_array($s['action'] ?? '', ['draft_listing', 'draft_content'], true) || self::writes($s['yes'] ?? []) || self::writes($s['no'] ?? []));
    }

    /** Only the words of the writing steps change. What it may do, how often and who approves stay as they are. */
    public static function with(array $steps, string $advice): array
    {
        return array_map(function ($s) use ($advice) {
            if (in_array($s['action'] ?? '', ['draft_listing', 'draft_content'], true)) {
                $old = trim(preg_replace('/\s*Learned:.*$/su', '', $s['text'] ?? ''));
                $s['text'] = mb_substr(trim(($old ?: ($s['action'] === 'draft_content' ? 'Introduce this product' : ''))." Learned: {$advice}"), 0, 1000);
            }
            foreach (['yes', 'no'] as $side) {
                if (isset($s[$side])) {
                    $s[$side] = self::with($s[$side], $advice);
                }
            }

            return $s;
        }, $steps);
    }
}
