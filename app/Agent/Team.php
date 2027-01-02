<?php

namespace App\Agent;

use App\Guard\Rules;
use App\Models\AgentRun;
use App\Models\AiUsage;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\CampaignMetric;
use App\Models\Competitor;
use App\Models\Lead;
use App\Models\PageReview;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\Tenant;
use App\Models\WeekPlan;
use App\Platform\Features;
use Carbon\CarbonImmutable;

/** Shows the specialists of the agent as a team: what each one does, costs and waits for. */
class Team
{
    /** steps: of an agent run. tasks: as they are counted in AiUsage. waits: approvals that come from this one. */
    private const MEMBERS = [
        'strategist' => ['Business manager', 'Plans your week, campaigns and reports, and sums up what the others found', ['plan', 'results', 'campaigns', 'automations', 'task', 'why_answer'], ['why', 'week_plan', 'goal', 'weekly_report', 'briefing', 'meeting', 'better', 'campaigns', 'experiments', 'automation'], [], '/week'],
        'figures' => ['Figures agent', 'Counts sales, stock and returns every morning. Uses no AI', ['why_count'], [], [], '/problems'],
        'researcher' => ['Market researcher', 'Learns your shop, finds countries, buyer words and similar shops', ['business', 'brand', 'market', 'keywords', 'competitors', 'research'], ['understand', 'research', 'search', 'facts'], [], '/research'],
        'watcher' => ['Competitor watcher', 'Tells you what similar shops change', ['why_shops'], [], [], '/research/shops'],
        'google' => ['Google specialist', 'Checks titles, descriptions and whether pages can be found', [], [], [], '/research/google'],
        'buyers' => ['Buyer finder', 'Finds companies that could order and writes to them', ['buyers', 'outreach'], ['outreach'], ['send_outreach', 'update_crm'], '/leads'],
        'products' => ['Product specialist', 'Better listings and prices', ['listings', 'prices'], ['listing'], ['publish_product', 'change_price', 'restore_product'], '/products'],
        'pages' => ['Shop page specialist', 'Finds out why visitors do not buy', ['why_page'], [], [], '/products/pages'],
        'ads' => ['Ads analyst', 'Watches what your ads cost and bring, and stops waste after you agree', [], ['ad_texts'], ['change_ad', 'start_ad'], '/campaigns/ads'],
        'writer' => ['Writer', 'Posts, e-mails, pictures and translations', ['content', 'text', 'channel_texts'], ['content', 'content_plan', 'translate', 'picture', 'pictures', 'image', 'film'], ['publish_channel', 'approve_content'], '/studio'],
        'checker' => ['Risk manager', 'Checks what the others made, and your rules and limits, before you see it', ['check', 'why_check'], [], [], '/agent/rules'],
        'adviser' => ['Adviser', 'Answers questions about your figures', [], ['question'], [], '/ask'],
    ];

    public function __construct(private Rules $guard) {}

    /** Who does a step of a run. */
    public static function who(string $step): string
    {
        return (array_find(self::MEMBERS, fn ($m) => in_array($step, $m[2], true)) ?? self::MEMBERS['strategist'])[0];
    }

    public function show(Tenant $tenant): array
    {
        $runs = AgentRun::whereIn('status', ['queued', 'running', 'paused'])->get(['id', 'status', 'steps']);
        $credits = AiUsage::where('created_at', '>=', now()->startOfMonth())->where('status', '!=', 'failed')->groupBy('task')->selectRaw('task, SUM(credits) as n')->toBase()->pluck('n', 'task');
        $waiting = Approval::open()->groupBy('action_type')->selectRaw('action_type, COUNT(*) as n')->toBase()->pluck('n', 'action_type');
        $stopped = $this->guard->stopped();
        $off = fn (string $key) => match ($key) {
            'strategist' => ! Features::on('plan', $tenant) && ! config('growvia.agent.enabled'), 'adviser' => ! Features::on('ask', $tenant), 'watcher' => ! Features::on('watch', $tenant) || $this->guard->may('research') === 'never', 'pages' => ! Features::on('review', $tenant), 'ads' => ! Features::on('ads', $tenant), 'google' => ! Features::on('pages', $tenant) || $this->guard->may('research') === 'never',
            'products', 'writer' => ! config('growvia.agent.enabled') || $this->guard->may('drafts') === 'never', default => ! config('growvia.agent.enabled') || $this->guard->may('research') === 'never',
        };
        $members = [];
        foreach (self::MEMBERS as $key => [$name, $about, $steps, $tasks, $types, $link]) {
            $busy = $line = null;
            foreach ($runs as $run) {
                $busy ??= array_find($run->steps, fn ($s) => $s['status'] === 'now' && in_array($s['key'], $steps, true));
                $line ??= array_find($run->steps, fn ($s) => $s['status'] === 'todo' && in_array($s['key'], $steps, true));
            }
            $check = (int) $waiting->only($types)->sum();
            [$state, $now] = match (true) {
                $off($key) => ['off', 'Switched off by your rules or your plan'],
                $stopped => ['stopped', 'Everything is stopped'],
                $key === 'google' && ($tenant->page_check['status'] ?? '') === 'running' => ['working', 'Reads your shop pages'],
                (bool) $busy => ['working', $busy['title']],
                $check > 0 => ['needs', $check === 1 ? '1 thing waits for you' : "{$check} things wait for you"],
                (bool) $line => ['waiting', "Next: {$line['title']}"],
                default => ['ready', $this->last($key, $tenant)],
            };
            $members[] = ['key' => $key, 'name' => $name, 'about' => $about, 'state' => $state, 'now' => $now, 'credits' => (int) $credits->only($tasks)->sum(), 'link' => $state === 'needs' ? '/approvals' : $link];
        }
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay()->utc();

        return ['members' => $members, 'today' => AuditLog::where('actor_name', 'AI Agent')->where('created_at', '>=', $today)->latest('id')->limit(15)->get(['id', 'action', 'target', 'created_at'])];
    }

    private function last(string $key, Tenant $tenant): string
    {
        return match ($key) {
            'strategist' => ($p = WeekPlan::latest('starts_on')->first(['starts_on', 'tasks'])) ? count($p->tasks).' tasks in the plan from '.$p->starts_on->format('j M') : 'No plan yet',
            'researcher' => ($n = ResearchProject::where('status', 'complete')->count()) ? "{$n} ".($n === 1 ? 'question' : 'questions').' answered' : 'Ready for a question',
            'watcher' => ($n = Competitor::count()) ? "{$n} ".($n === 1 ? 'shop' : 'shops').', next look on Monday' : 'No shop to watch yet',
            'google' => isset($tenant->page_check['result']) ? "{$tenant->page_check['result']['ok']} of {$tenant->page_check['result']['pages']} pages without problems" : 'Not checked yet',
            'pages' => ($n = PageReview::count()) ? "{$n} ".($n === 1 ? 'page' : 'pages').' checked' : 'Not checked yet',
            'ads' => ($n = CampaignMetric::ads()->count()) ? "{$n} ".($n === 1 ? 'campaign' : 'campaigns').' watched' : 'No ad account connected',
            'buyers' => Lead::where('status', '!=', 'suppressed')->count().' companies, '.Lead::where('status', '!=', 'suppressed')->where('fit_score', '>=', 60)->count().' fit well',
            'products' => Product::where('score', '<', 80)->count().' listings can be better',
            default => 'Ready',
        };
    }
}
