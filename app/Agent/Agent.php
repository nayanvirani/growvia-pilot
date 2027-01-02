<?php

namespace App\Agent;

use App\Ai\AiException;
use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Billing\Billing;
use App\Catalog\MarketTexts;
use App\Guard\Rules;
use App\Guard\Stopped;
use App\Jobs\RunAgent;
use App\Leads\DirectorySearch;
use App\Models\AgentRun;
use App\Models\AiUsage;
use App\Models\Approval;
use App\Models\Icp;
use App\Models\Tenant;
use App\Notifications\AgentFinished;
use App\Platform\Features;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The master agent. It plans the steps, runs one specialist per queued job and keeps going when one of them
 * fails. Everything it makes is a draft: publishing and contacting people stays behind approvals.
 */
class Agent
{
    /** Key => title and what it does, in the order of a full setup. */
    public const SETUP = [
        'business' => ['Business', 'Reads your shop and learns what you sell'],
        'brand' => ['Brand voice', 'Learns how you speak to customers'],
        'market' => ['Market', 'Picks the best countries and buyers'],
        'keywords' => ['Keywords', 'Finds the words buyers search for'],
        'competitors' => ['Competitors', 'Finds and reads similar shops'],
        'listings' => ['Listings', 'Rewrites weak titles and descriptions'],
        'buyers' => ['Buyers', 'Finds companies that could order'],
        'content' => ['Content', 'Writes posts, e-mails and image ideas'],
        'campaigns' => ['Campaigns', 'Plans goals and tracking links'],
        'automations' => ['Automations', 'Turns on routines that fit your shop'],
        'plan' => ['First week', 'Plans what to do on your first 7 days'],
    ];

    /** What a plan made from the owner's sentence may use, with the arguments each tool reads. */
    public const TOOLS = [
        'buyers' => 'Find companies in the business directory. category: one of the directory keys, country, country_code, city: large city in the local language, count: at most 20',
        'outreach' => 'Write messages to the best matching companies already found. text: what we offer, count: at most 10',
        'research' => 'Answer a market question from public pages. text: the question, country',
        'listings' => 'Rewrite the weakest product listings. count: at most 10',
        'prices' => 'Suggest a better price for products that earn too little. count: at most 10',
        'content' => 'Write social posts. text: what they are about, count: at most 7',
        'campaigns' => 'Plan one campaign. text: its goal',
        'task' => 'Remind the owner to do something. text: the task, count: days from now',
    ];

    public const RULES = ['mode' => 'prepare', 'schedule' => 'weekly', 'max_credits' => 100, 'sources' => ['shop' => true, 'web' => true, 'directory' => true], 'work' => Rules::DEFAULTS, 'limits' => Rules::LIMITS];

    private const OPEN = ['queued', 'running', 'paused'];

    public function __construct(private TenantContext $context, private AiRouter $ai, private Prompts $prompts, private Billing $billing, private Rules $guard) {}

    public static function rules(Tenant $tenant): array
    {
        $own = $tenant->agent ?? [];
        $rules = array_replace_recursive(self::RULES, $own);
        // Chosen before there was a rule for each kind of work: then it meant posts only.
        if (! isset($own['work']) && $rules['mode'] === 'autopost') {
            $rules['work']['posts'] = 'do';
        }

        return $rules;
    }

    /** @param array{url?: ?string, about?: ?string} $input */
    public function setup(array $input): AgentRun
    {
        $keys = array_keys(self::SETUP);
        if ($this->context->tenant()->kind === 'export') { // Finding companies is what this business needs first.
            $keys = [...array_diff(array_slice($keys, 0, 4), ['buyers']), 'buyers', ...array_diff(array_slice($keys, 4), ['buyers'])];
        }
        $steps = array_map(fn ($key) => ['key' => $key, 'title' => self::SETUP[$key][0], 'about' => self::SETUP[$key][1], 'args' => [], 'status' => 'todo', 'note' => null, 'link' => null], $keys);

        return $this->start('setup', 'Set up your workspace', $steps, $input);
    }

    /** Makes a plan from one sentence. Nothing runs until the owner presses Start. */
    public function plan(string $goal): AgentRun
    {
        $this->assertOn();
        $tenant = $this->context->tenant();
        $plan = $this->ai->run($this->prompts->goal($goal, self::TOOLS, ['directory_categories' => array_map(fn ($c) => $c[0], DirectorySearch::CATEGORIES), 'profile' => $tenant->profile, 'ideal_customers' => Icp::limit(5)->pluck('name')->all(), 'target_countries' => $tenant->profile['countries'] ?? []]))->data;
        $steps = [];
        foreach (array_slice($plan['steps'], 0, (int) config('growvia.agent.max_steps')) as $s) {
            if (isset(self::TOOLS[$s['tool']])) {
                $steps[] = ['key' => $s['tool'], 'title' => mb_substr($s['title'], 0, 200), 'about' => $s['why'], 'args' => array_filter(array_diff_key($s, ['tool' => 1, 'title' => 1, 'why' => 1])), 'status' => 'todo', 'note' => null, 'link' => null];
            }
        }
        $steps = self::checked($steps);
        if (! $steps) {
            throw new UserError('I could not turn that into a plan. Try saying what you want to reach, for example "more gift shops in Germany".');
        }

        return AgentRun::create(['kind' => 'goal', 'title' => mb_substr($plan['title'] ?: $goal, 0, 250), 'goal' => $goal, 'steps' => $steps, 'state' => ['question' => $plan['question'] ?: null], 'status' => 'draft', 'max_credits' => min(40, (int) config('growvia.agent.max_credits')), 'started_by' => Audit::userId()]);
    }

    /**
     * Writes better listings for the chosen products.
     *
     * @param  list<int>  $ids
     */
    public function improve(array $ids): AgentRun
    {
        $steps = array_map(fn ($part) => ['key' => 'listings', 'title' => 'Better listings', 'about' => 'Writes a new text for '.count($part).(count($part) === 1 ? ' product' : ' products'), 'args' => ['ids' => $part], 'status' => 'todo', 'note' => null, 'link' => null], array_chunk($ids, 5));

        return $this->start('listings', 'Better listings for '.count($ids).(count($ids) === 1 ? ' product' : ' products'), $steps, []);
    }

    /** The listings of chosen products in the form of one marketplace. @param list<int> $ids */
    public function markets(array $ids, string $market): AgentRun
    {
        $name = MarketTexts::markets()[$market];

        return $this->start('texts', 'Texts for '.$name, array_map(fn ($part) => ['key' => 'channel_texts', 'title' => "Listings for {$name}", 'about' => 'Uses '.count($part).(count($part) === 1 ? ' AI credit' : ' AI credits'), 'args' => ['ids' => $part, 'market' => $market], 'status' => 'todo', 'note' => null, 'link' => null], array_chunk($ids, 5)), []);
    }

    /** One idea as several texts. @param list<string> $types */
    public function texts(array $types, string $brief, ?int $productId, ?string $language, ?int $campaignId = null): AgentRun
    {
        $args = array_filter(['brief' => $brief, 'product_id' => $productId, 'campaign_id' => $campaignId, 'language' => $language]);

        return $this->start('texts', mb_strimwidth("Texts about: {$brief}", 0, 200, '…'), array_map(fn ($type) => ['key' => 'text', 'title' => Prompts::NAMES[$type], 'about' => 'Uses '.(Prompts::CREDITS[$type] ?? 1).' AI credit'.(isset(Prompts::CREDITS[$type]) ? 's' : ''), 'args' => ['type' => $type] + $args, 'status' => 'todo', 'note' => null, 'link' => null], $types), []);
    }

    /** Work from the plan of a week. @param list<array{key: string, args: array, title: string, about: string}> $steps */
    public function tasks(string $title, array $steps): AgentRun
    {
        return $this->start('week', $title, array_map(fn ($s) => $s + ['status' => 'todo', 'note' => null, 'link' => null], $steps), []);
    }

    public function weekly(): ?AgentRun
    {
        $rules = self::rules($this->context->tenant());
        $make = fn ($key, $title, $about, $args = []) => ['key' => $key, 'title' => $title, 'about' => $about, 'args' => $args, 'status' => 'todo', 'note' => null, 'link' => null];
        $steps = $rules['mode'] === 'suggest' ? [] : [
            $make('listings', 'Listings', 'Improves the weakest listings', ['count' => 5]),
            $make('content', 'Content', 'Plans the next posts', ['count' => 3]),
            $make('buyers', 'Buyers', 'Looks for new companies', ['count' => 10]),
            ...($this->context->tenant()->pricing ? [$make('prices', 'Prices', 'Checks what stays for you and suggests better prices', ['count' => 3])] : []),
        ];
        $steps[] = $make('results', 'Results', 'Reads your numbers and picks the next actions');
        if (Features::on('plan', $this->context->tenant())) {
            $steps[] = $make('plan', 'Plan', 'Plans the tasks for this week');
        }
        $steps = array_values(array_filter($steps, fn ($s) => $this->guard->may(self::kindOf($s['key'])) !== 'never'));
        if (! $steps) {
            return null;
        }
        $steps = self::checked($steps);
        if ($this->used() >= $rules['max_credits']) {
            return null; // The owner's own monthly limit is reached.
        }

        // One kind of work that needs a yes first makes the whole plan wait for the owner.
        if (array_any($steps, fn ($s) => in_array(self::kindOf($s['key']), ['research', 'drafts'], true) && $this->guard->may(self::kindOf($s['key'])) === 'ask')) {
            $this->assertOn();
            AgentRun::where('kind', 'weekly')->where('status', 'draft')->delete();
            $run = AgentRun::create(['kind' => 'weekly', 'title' => 'New ideas for this week', 'steps' => $steps, 'state' => [], 'status' => 'draft', 'max_credits' => (int) config('growvia.agent.max_credits')]);
            Audit::alert('Your AI agent has a plan for this week. Look at it and press Start.', 'info', "/agent/plan/{$run->id}");

            return $run;
        }

        return $this->start('weekly', 'New ideas for this week', $steps, []);
    }

    /** Whoever writes something is checked by somebody else before the owner sees it. */
    private static function checked(array $steps): array
    {
        $last = array_find_key(array_reverse($steps, true), fn ($s) => in_array($s['key'], ['listings', 'content', 'outreach', 'prices'], true));
        if ($last !== null) {
            array_splice($steps, $last + 1, 0, [['key' => 'check', 'title' => 'Check the work', 'about' => 'Another agent looks for facts nobody confirmed, before it comes to you', 'args' => [], 'status' => 'todo', 'note' => null, 'link' => null]]);
        }

        return $steps;
    }

    /** Several agents look for the reason of a drop. Each one works with what the others found. */
    public function why(): AgentRun
    {
        $step = fn (string $key, string $title, string $about, array $needs = []) => ['key' => $key, 'title' => $title, 'about' => $about, 'args' => [], 'needs' => $needs, 'status' => 'todo', 'note' => null, 'link' => null];

        return $this->start('why', 'Why did sales fall?', [
            $step('why_count', 'Split the drop', 'Counts by shop and product. Uses no AI credits'),
            $step('why_shops', 'Look at similar shops', 'Reads the public pages of up to 3 shops you watch. Uses no AI credits'),
            $step('why_page', 'Look at the product page', 'Opens the page of the product that lost most without a clear reason', ['why_count']),
            $step('why_check', 'Check the reasons', 'Separates what is measured from what only fits', ['why_count']),
            $step('why_answer', 'Write the answer', 'Uses 1 AI credit', ['why_check']),
        ], []);
    }

    /** Which rule a step belongs to. Learning about the shop is always allowed: nothing works without it. */
    public static function kindOf(string $step): string
    {
        return in_array($step, ['listings', 'content', 'text', 'channel_texts', 'outreach'], true) ? 'drafts' : ($step === 'prices' ? 'prices' : 'research');
    }

    /** Starts a plan the owner has looked at. */
    public function begin(AgentRun $run, ?string $answer = null): AgentRun
    {
        if ($run->status !== 'draft') {
            throw new UserError('This plan was already started.');
        }
        $this->assertOn();
        $this->assertFree();
        $run->update(['status' => 'queued', 'state' => ['answer' => $answer] + ($run->state ?? [])]);
        $this->queue($run);

        return $run;
    }

    public function pause(AgentRun $run): void
    {
        AgentRun::whereKey($run->id)->whereIn('status', ['queued', 'running'])->update(['status' => 'paused']);
    }

    public function resume(AgentRun $run): void
    {
        $this->guard->assertRunning();
        if (AgentRun::whereKey($run->id)->where('status', 'paused')->update(['status' => 'queued'])) {
            $this->queue($run);
        }
    }

    public function stop(AgentRun $run): void
    {
        AgentRun::whereKey($run->id)->whereIn('status', [...self::OPEN, 'draft'])->update(['status' => 'stopped', 'finished_at' => now()]);
    }

    /** Runs one step again, for example after a missing account was added. */
    public function retry(AgentRun $run, int $index): void
    {
        $steps = $run->steps;
        if (in_array($run->status, self::OPEN, true) || ! in_array($steps[$index]['status'] ?? '', ['failed', 'skipped'], true)) {
            throw new UserError('This step cannot be started again right now.');
        }
        $this->assertOn();
        $this->assertFree();
        $steps[$index] = ['status' => 'todo', 'note' => null] + $steps[$index];
        // The cap counts per start, so a retry can finish its work.
        $run->update(['steps' => $steps, 'state' => ['worked' => 0] + ($run->state ?? []), 'status' => 'queued', 'finished_at' => null, 'max_credits' => $this->spent($run)['credits'] + (int) config('growvia.agent.max_credits')]);
        $this->queue($run);
    }

    /** Runs the next step. Called by the queue, one step per job, so pausing and stopping work at once. */
    public function work(AgentRun $run): void
    {
        // Resuming during a step queues a second job. It gives way here, and the first one carries on.
        $lock = Cache::lock("agent-run:{$run->id}", 330);
        if (! $lock->get()) {
            return;
        }
        try {
            $more = $this->step($run);
        } finally {
            $lock->release();
        }
        if ($more) {
            $this->queue($run);
        }
    }

    /** @return bool Whether the next step should be queued */
    private function step(AgentRun $run): bool
    {
        $run->refresh();
        if (in_array($run->status, ['queued', 'running'], true) && $this->guard->stopped()) {
            $run->update(['status' => 'queued']); // Keeps its place. The scheduler goes on after the next start.

            return false;
        }
        if ($run->status === 'queued' && ! $this->claim($run)) {
            return false; // Enough others are running. The scheduler starts it when a place is free.
        }
        if ($run->status !== 'running') {
            return false;
        }
        if (! $this->billing->current($this->context->tenant())->usable()) {
            $run->update(['status' => 'paused']);

            return false;
        }
        // A step left at "now" belongs to a worker that was stopped half way.
        $index = array_find_key($run->steps, fn ($s) => in_array($s['status'], ['todo', 'now'], true));
        if ($index === null) {
            $this->finish($run);

            return false;
        }
        if (($run->state['worked'] ?? 0) >= 60 * (int) config('growvia.agent.max_minutes')) {
            $steps = array_map(fn ($s) => in_array($s['status'], ['todo', 'now'], true) ? ['status' => 'skipped', 'note' => 'This took longer than one job may. Press Try again to go on.'] + $s : $s, $run->steps);
            $run->update(['steps' => $steps]);
            $this->finish($run);

            return false;
        }
        $missing = array_diff($run->steps[$index]['needs'] ?? [], array_column(array_filter($run->steps, fn ($s) => $s['status'] === 'done'), 'key'));
        if ($missing) {
            $this->mark($run, $index, ['status' => 'skipped', 'note' => 'It needs the result of an earlier step, and that one did not work.']);

            return true;
        }
        $began = microtime(true);
        $this->mark($run, $index, ['status' => 'now', 'started' => now()->toIso8601String()]);
        $this->ai->agentRunId = $run->id;
        $step = $run->steps[$index];
        try {
            [$note, $link] = Audit::as('AI Agent', fn () => app(Specialists::class)->run($run, $step['key'], $step['args'] ?? []));
            $result = ['status' => 'done', 'note' => $note, 'link' => $link];
        } catch (AiException $e) {
            if ($e->retryAt) {
                $this->mark($run, $index, ['status' => 'todo', 'note' => $e->getMessage()], ['resume_at' => $e->retryAt->toIso8601String()]);
                RunAgent::dispatch($run->id, $run->tenant_id)->delay($e->retryAt);

                return false;
            }
            $result = ['status' => 'failed', 'note' => $e->getMessage()];
        } catch (Stopped) {
            $this->mark($run, $index, ['status' => 'todo']);
            AgentRun::whereKey($run->id)->where('status', 'running')->update(['status' => 'queued']);

            return false;
        } catch (Skip $e) {
            $result = ['status' => 'skipped', 'note' => $e->getMessage()];
        } catch (UserError $e) {
            $result = ['status' => 'failed', 'note' => $e->getMessage()];
        } catch (\Throwable $e) {
            report($e);
            $result = ['status' => 'failed', 'note' => 'Something went wrong on our side. Press Try again.'];
        } finally {
            $this->ai->agentRunId = null;
        }
        $this->mark($run, $index, $result, ['resume_at' => null, 'worked' => (int) round(($run->state['worked'] ?? 0) + microtime(true) - $began)]);
        if (array_any($run->steps, fn ($s) => $s['status'] === 'todo') || $run->status !== 'running') {
            return in_array($run->status, ['running', 'queued'], true);
        }
        $this->finish($run);

        return false;
    }

    /** @return array{credits: int, cost: float} */
    public function spent(AgentRun $run): array
    {
        $row = AiUsage::where('agent_run_id', $run->id)->where('status', '!=', 'failed')->selectRaw('COALESCE(SUM(credits), 0) as credits, COALESCE(SUM(cost), 0) as cost')->toBase()->first();

        return ['credits' => (int) $row->credits, 'cost' => (float) $row->cost];
    }

    /** Credits the agent used this month, all runs together. */
    public function used(): int
    {
        return (int) AiUsage::whereNotNull('agent_run_id')->where('created_at', '>=', now()->startOfMonth())->where('status', '!=', 'failed')->sum('credits');
    }

    /** When the regular run is due next, or null when the owner only wants it on request. */
    public static function nextAt(Tenant $tenant): ?CarbonImmutable
    {
        $now = CarbonImmutable::now($tenant->timezone);
        $at = match (self::rules($tenant)['schedule']) {
            'daily' => $now->addDay()->setTime(7, 0), 'weekly' => $now->next(CarbonImmutable::MONDAY)->setTime(7, 0), default => null,
        };

        return $at?->utc();
    }

    private function start(string $kind, string $title, array $steps, array $input): AgentRun
    {
        $this->assertOn();
        $run = DB::transaction(function () use ($kind, $title, $steps, $input) {
            Tenant::whereKey($this->context->id())->lockForUpdate()->first(['id']);
            $this->assertFree();

            return AgentRun::create(['kind' => $kind, 'title' => $title, 'input' => $input, 'steps' => $steps, 'state' => [], 'status' => 'queued', 'max_credits' => (int) config('growvia.agent.max_credits'), 'started_by' => Audit::userId()]);
        });
        $this->queue($run);

        return $run;
    }

    private function assertOn(): void
    {
        if (! config('growvia.agent.enabled')) {
            throw new UserError('The AI agent is switched off by your provider.');
        }
        $this->guard->assertRunning();
    }

    private function assertFree(): void
    {
        if (AgentRun::whereIn('status', self::OPEN)->exists()) {
            throw new UserError('The agent is already working. Wait until it is done, or stop it first.');
        }
    }

    private function claim(AgentRun $run): bool
    {
        try {
            return Cache::lock('agent-claim', 15)->block(5, function () use ($run) {
                $busy = AgentRun::acrossTenants()->where('status', 'running')->where('id', '!=', $run->id)->count();
                if ($busy >= max(1, (int) config('growvia.agent.max_parallel'))) {
                    return false;
                }
                $claimed = AgentRun::whereKey($run->id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => $run->started_at ?? now()]);
                $run->refresh();

                return (bool) $claimed;
            });
        } catch (LockTimeoutException) {
            return false; // Stays queued, and the scheduler tries again.
        }
    }

    private function queue(AgentRun $run): void
    {
        RunAgent::dispatch($run->id, $run->tenant_id)->afterCommit();
    }

    /** Reads the row again first: specialists save their findings in "state" while they work. */
    private function mark(AgentRun $run, int $index, array $change, array $state = []): void
    {
        $run->refresh();
        $steps = $run->steps;
        $steps[$index] = $change + $steps[$index];
        $run->update(['steps' => $steps, 'state' => $state + ($run->state ?? [])]);
    }

    private function finish(AgentRun $run): void
    {
        if (! AgentRun::whereKey($run->id)->where('status', 'running')->update(['status' => 'done', 'finished_at' => now()])) {
            return;
        }
        $tenant = $this->context->tenant();
        if ($run->kind === 'setup') {
            $tenant->update(['onboarded_at' => $tenant->onboarded_at ?? now(), 'agent_next_at' => self::nextAt($tenant)]);
        }
        $waiting = Approval::where('status', 'pending')->count();
        Audit::alert($waiting ? "Your AI agent is done. {$waiting} things are ready for you to check." : 'Your AI agent is done.', 'info', $run->kind === 'setup' ? "/start/result/{$run->id}" : '/agent');
        $done = array_values(array_filter($run->steps, fn ($s) => $s['status'] === 'done'));
        $people = $tenant->managers()->get();
        rescue(fn () => $people->each->notify((new AgentFinished($tenant->name, $run->title, array_map(fn ($s) => "{$s['title']}: {$s['note']}", $done), $waiting))->brandedFor($tenant)));
        // Give the free place to the one waiting longest.
        if ($next = AgentRun::acrossTenants()->where('status', 'queued')->oldest('id')->first(['id', 'tenant_id'])) {
            RunAgent::dispatch($next->id, $next->tenant_id);
        }
    }
}
