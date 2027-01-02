<?php

namespace App\Agent;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Ai\WebSearch;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Billing\LimitReached;
use App\Billing\PlanLimits;
use App\Campaigns\Experiments;
use App\Catalog\Catalog;
use App\Catalog\Keywords;
use App\Catalog\MarketTexts;
use App\Catalog\Prices;
use App\Catalog\ProductPages;
use App\Growth\Knowledge;
use App\Growth\Numbers;
use App\Growth\Planner;
use App\Guard\Rules;
use App\Leads\DirectorySearch;
use App\Leads\Leads;
use App\Market\Competitors;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\BrandProfile;
use App\Models\Campaign;
use App\Models\Competitor;
use App\Models\CompetitorChange;
use App\Models\ContentItem;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\Store;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\Workflow;
use App\Platform\Features;
use App\Platform\Providers;
use App\Reports\Metrics;
use App\Reports\Why;
use App\Stores\Markets;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** One method per step. Each returns what the owner reads and where to look: [note, link]. */
class Specialists
{
    private const GOOD = 80;

    private AgentRun $run;

    private Tenant $tenant;

    private array $rules;

    public function __construct(private TenantContext $context, private Agent $agent, private AiRouter $ai, private Prompts $prompts, private Writer $writer, private Approvals $approvals, private PlanLimits $limits, private Rules $guard) {}

    /** @return array{0: string, 1: ?string} */
    public function run(AgentRun $run, string $key, array $args): array
    {
        [$this->run, $this->tenant] = [$run, $this->context->tenant()];
        $this->rules = Agent::rules($this->tenant);

        if (! in_array($key, ['business', 'brand', 'market', 'automations', 'check', 'why_count', 'why_check', 'why_answer'], true) && $this->guard->may(Agent::kindOf($key)) === 'never') {
            throw new Skip('Your rules say that I never do this. An owner or admin can change that under “What it may do”.');
        }

        return match ($key) {
            'prices' => $this->prices($args), 'business' => $this->business(), 'brand' => $this->brand(), 'market' => $this->market(), 'keywords' => $this->keywords(), 'competitors' => $this->competitors(),
            'listings' => $this->listings($args), 'buyers' => $this->buyers($args), 'outreach' => $this->outreach($args), 'content' => $this->content($args), 'text' => $this->text($args), 'channel_texts' => $this->channelTexts($args), 'campaigns' => $this->campaigns($args),
            'automations' => $this->automations(), 'research' => $this->research($args), 'task' => $this->task($args), 'results' => $this->results(), 'plan' => $this->plan(), 'check' => $this->check(),
            'why_count' => $this->whyCount(), 'why_shops' => $this->whyShops(), 'why_page' => $this->whyPage(), 'why_check' => $this->whyCheck(), 'why_answer' => $this->whyAnswer(),
        };
    }

    private function business(): array
    {
        $url = $this->run->input['url'] ?? null;
        $about = trim((string) ($this->run->input['about'] ?? ''));
        $pages = [];
        $problem = null;
        if ($url && $this->rules['sources']['shop']) {
            try {
                $shop = app(ShopReader::class)->read($url);
                $pages = $shop['pages'];
                $this->tenant->update(['shop_url' => $shop['url']]);
                // A connected shop has the full data, so the public copy is only used without one.
                if ($shop['products'] && ! Store::where('platform', '!=', 'web')->where('status', 'connected')->exists()) {
                    $store = Store::updateOrCreate(['platform' => 'web'], ['domain' => $shop['url'], 'name' => parse_url($shop['url'], PHP_URL_HOST), 'currency' => $shop['currency'], 'status' => 'connected', 'last_synced_at' => now()]);
                    app(Catalog::class)->saveProducts($store, $shop['products'], quiet: true);
                }
            } catch (UserError $e) {
                $problem = $e->getMessage();
            }
        }
        $products = $this->sample(40);
        if (! $pages && ! $products && $about === '') {
            throw new UserError(($problem ? "I could not read the shop: {$problem} " : '').'Connect your store, upload a product file, or tell me in one sentence what you sell.');
        }
        $u = $this->ai->run($this->prompts->understand($about ?: (string) $url, $pages, $products, array_map(fn ($c) => $c[0], DirectorySearch::CATEGORIES)))->data;
        $countries = array_values(array_unique(array_filter(array_column(array_slice($u['markets'], 0, 3), 'country'))));
        $this->tenant->update(['profile' => ['business_type' => $u['business_type'], 'products' => $u['sells'], 'category' => $u['category'], 'language' => $u['language'], 'countries' => $countries] + ($this->tenant->profile ?? [])]);
        $this->remember(['understood' => $u]);
        Knowledge::suggest($u['shop_facts'] ?? [], 'Read on your shop page');
        $count = Product::count();

        return [($count ? $this->many($count, 'product').', ' : '').lcfirst(Str::limit($u['sells'], 90)).($problem && ! $count ? ' (I could not read the shop page, so I used your words)' : ''), '/settings'];
    }

    private function brand(): array
    {
        $u = $this->known();
        $brand = BrandProfile::firstOrCreate();
        // Never overwrite what a person already wrote.
        $brand->update(array_filter(['tone' => $u['tone'], 'audience' => $u['audience'], 'approved_claims' => array_slice($u['claims'], 0, 12), 'banned_phrases' => array_slice($u['avoid'], 0, 12), 'visual_guidelines' => $u['visual_style']], fn ($v, $k) => $v && ! $brand->{$k}, ARRAY_FILTER_USE_BOTH));

        return [Str::limit($brand->tone.', for '.lcfirst((string) $brand->audience), 110), '/studio/brand'];
    }

    private function market(): array
    {
        $u = $this->known();
        foreach (array_slice($u['buyers'], 0, 2) as $b) {
            Icp::firstOrCreate(['name' => mb_substr($b['name'], 0, 120)], ['product_category' => mb_substr($u['category'], 0, 120), 'keywords' => array_slice($b['keywords'], 0, 10), 'signals' => array_slice($b['signals'] ?? [], 0, 8), 'countries' => array_filter([$b['country']]), 'business_types' => array_values(array_unique(array_filter([$b['business_type'], DirectorySearch::CATEGORIES[$b['directory_category']][0] ?? null]))), 'use_case' => $b['use_case']]);
        }
        $countries = implode(' and ', array_column(array_slice($u['markets'], 0, 3), 'country'));

        return [$countries ?: 'No clear country found. Choose one in Settings.', '/leads/ideal'];
    }

    private function keywords(): array
    {
        $u = $this->known();
        $country = $u['markets'][0]['country'] ?? 'India';
        $project = ResearchProject::create(['title' => Str::limit(ucfirst($u['category'])." in {$country}", 200), 'category' => mb_substr($u['category'], 0, 200), 'country' => $country, 'question' => 'What do buyers look for, and what do similar shops leave out?', 'status' => 'running']);
        $this->remember(['research_id' => $project->id]);
        $this->investigate($project, $u['queries']);
        $groups = $project->findings['keywords'];

        return [$this->many(array_sum(array_map(fn ($g) => count($g['words']), $groups)), 'keyword').' in '.$this->many(count($groups), 'group'), "/research/{$project->id}"];
    }

    private function competitors(): array
    {
        $project = ResearchProject::find($this->run->state['research_id'] ?? 0);
        $read = count($project->sources ?? []);
        if ($read) {
            return [$this->many($read, 'page').' read', "/research/{$project->id}"];
        }
        throw new Skip($this->rules['sources']['web'] ? (WebSearch::ready() ? 'I found no pages I could read. Add addresses in Research Lab if you know some.' : 'Web search is not switched on by your provider yet. The other steps go on.') : 'You told me not to look at public web pages.');
    }

    private function listings(array $args): array
    {
        $max = min(10, max(1, (int) ($args['count'] ?? 10)));
        // Products the owner chose are written whatever their score is.
        $chosen = array_filter((array) ($args['ids'] ?? []), is_int(...));
        $products = Product::when($chosen, fn ($q) => $q->whereIn('id', $chosen), fn ($q) => $q->where('status', 'active')->where('score', '<', self::GOOD))->whereDoesntHave('store', fn ($q) => $q->where('status', 'disconnected'))
            ->whereNotIn('id', ContentItem::where('type', 'listing')->whereIn('status', ['draft', 'review', 'approved'])->whereNotNull('product_id')->select('product_id'))->orderBy('score')->limit($max)->get();
        if ($products->isEmpty()) {
            throw new Skip($chosen ? 'These products already have a new text or a draft. Finish or delete that first.' : (Product::exists() ? 'Your listings are in good shape.' : 'There are no products yet. Type in a few, connect your store or upload a file.'));
        }
        $before = $after = $done = 0;
        foreach ($products as $product) {
            if (! $this->mayGoOn($done)) {
                break;
            }
            $item = $this->writer->listing($product);
            $this->approvals->offer($item, $this->weak($product));
            $before += $product->score;
            $after += Catalog::score($product->replicate()->fill(['title' => $item->title, 'description' => $item->body, 'meta_title' => $item->meta['meta_title'], 'meta_description' => $item->meta['meta_description']]))['score'];
            $done++;
        }

        $note = $this->many($done, 'new listing').', average score '.round($before / $done).' to '.round($after / $done);
        if ($after < $before) {
            $note .= '. The old texts score higher, so compare them before you approve';
        }
        if ($chosen && $done < count($chosen)) {
            $note .= '. '.(count($chosen) - $done).' left out: '.($done < $products->count() ? 'the limit for AI credits was reached' : 'they already have a new text or a draft');
        }

        return [$note, $this->guard->may('listings') === 'never' ? '/studio' : '/approvals?show=listings'];
    }

    /** What is wrong with a listing now, in words for the reviewer. */
    private function weak(Product $product): string
    {
        $open = array_column(array_filter(Catalog::score($product)['checks'], fn ($c) => ! $c['passed']), 'label');

        return "The listing scores {$product->score} of 100.".($open ? ' Missing: '.lcfirst(implode(', ', array_slice($open, 0, 4))).'.' : '');
    }

    /** Arithmetic only: no price and no cost goes to an AI. Steps stay inside the owner's limit. */
    private function prices(array $args): array
    {
        if ($this->tenant->pricing === null) {
            throw new Skip('I do not know your fees yet. Enter them under Products, Price check.');
        }
        $rules = Prices::rules($this->tenant);
        $limit = $this->rules['limits']['price_change'];
        $done = 0;
        foreach (Prices::list($rules)->where('margin', '<', $rules['margin'])->whereHas('store', fn ($q) => $q->where('mode', 'live')->whereIn('platform', Markets::with('prices'))->where('status', 'connected'))->limit(50)->pluck('id') as $id) {
            $product = Product::with('store')->find($id);
            $check = Prices::check($product, $rules);
            // Rounded down to whole units, so the step never passes the limit.
            $new = min($check['wanted'] ?? INF, floor((float) $product->price * (1 + $limit / 100)));
            if ($new === INF || $new <= (float) $product->price) {
                continue;
            }
            try {
                $this->approvals->price($product, $new, null, "Only {$check['margin']}% stays for you now. Your goal is {$rules['margin']}%.");
            } catch (UserError) {
                continue; // It has variants, already waits, or even this price would stay below the lowest margin.
            }
            if (++$done >= min(10, max(1, (int) ($args['count'] ?? 5)))) {
                break;
            }
        }

        return $done ? [$this->many($done, 'new price').' to check', '/approvals?show=prices'] : throw new Skip('I found no price that I can improve inside your limits.');
    }

    private function buyers(array $args): array
    {
        if (! $this->rules['sources']['directory']) {
            throw new Skip('You told me not to use the business directory.');
        }
        if (! Providers::ready('directory')) {
            throw new Skip('The business directory is not switched on by your provider yet. You can import a list instead.');
        }
        $wanted = [];
        if (isset(DirectorySearch::CATEGORIES[$args['category'] ?? '']) && preg_match('/^[A-Z]{2}$/', $args['country_code'] ?? '')) {
            $wanted[] = $args;
        } else {
            foreach (($this->run->state['understood'] ?? $this->lastUnderstood())['buyers'] ?? [] as $b) {
                if (isset(DirectorySearch::CATEGORIES[$b['directory_category']]) && preg_match('/^[A-Z]{2}$/', $b['country_code'])) {
                    $wanted[] = ['category' => $b['directory_category'], 'country_code' => $b['country_code'], 'country' => $b['country'], 'city' => $b['city'], 'icp' => $b['name']];
                }
            }
        }
        if (! $wanted) {
            throw new Skip('I do not know yet which companies buy from you. Describe them under Ideal customers.');
        }
        $directory = app(DirectorySearch::class);
        $leads = app(Leads::class);
        $limit = min(20, max(1, (int) ($args['count'] ?? 20)), $this->limits->left('leads'));
        if ($limit === 0) {
            throw new Skip('Your plan has no new leads left this month.');
        }
        $ids = [];
        $checked = 0;
        foreach (array_slice($wanted, 0, 2) as $w) {
            $found = $directory->search($w['category'], $w['country_code'], $w['country'], $w['city'] ?: null);
            $checked += count($found['results']);
            $new = array_values(array_filter($found['results'], fn ($r) => ! $r['known']));
            usort($new, fn ($a, $b) => (bool) $b['website'] <=> (bool) $a['website']); // A website lets us check the fit.
            $icp = Icp::where('name', $w['icp'] ?? '')->first() ?? Icp::first();
            $ids = [...$ids, ...$directory->save($found['search'], array_column(array_slice($new, 0, $limit - count($ids)), 'id'), $icp)['saved']];
            if (count($ids) >= $limit) {
                break;
            }
        }
        if (! $ids) {
            throw new Skip("I checked {$checked} companies and found no new ones.");
        }
        foreach (Lead::whereIn('id', $ids)->whereNotNull('website')->with('icp')->limit(12)->get() as $lead) {
            rescue(fn () => $leads->enrich($lead), report: false);
        }
        $good = Lead::whereIn('id', $ids)->where('fit_score', '>=', 60)->count();
        // During a full setup the messages are written right away; in a plan they are a step of their own.
        $written = ! in_array($this->run->kind, ['goal', 'week'], true) && $good ? $this->messages(Lead::whereIn('id', $ids), '', 6) : 0;

        return [$this->many(count($ids), 'possible buyer').($good ? ", {$good} fit well" : '').($written ? ', '.$this->many($written, 'message').' written' : ''), '/leads'];
    }

    private function outreach(array $args): array
    {
        $written = $this->messages(Lead::query(), (string) ($args['text'] ?? ''), min(10, max(1, (int) ($args['count'] ?? 5))));

        return $written ? [$this->many($written, 'message').' ready to check', '/approvals?show=messages'] : throw new Skip('There are no fitting companies without a message.');
    }

    private function messages($leads, string $offer, int $max): int
    {
        $answer = $this->run->state['answer'] ?? null;
        $offer = trim(($offer ?: 'We sell '.lcfirst((string) ($this->tenant->profile['products'] ?? 'our products')).' and look for shops that would like to stock them.').($answer ? " {$answer}" : ''));
        $written = 0;
        foreach ($leads->with('sources')->whereIn('status', ['new', 'qualified'])->where('fit_score', '>=', 60)->whereNotIn('id', ContentItem::where('type', 'outreach')->whereNotNull('lead_id')->select('lead_id'))->orderByDesc('fit_score')->limit($max)->get() as $lead) {
            if (! $this->mayGoOn($written)) {
                break;
            }
            $this->approvals->offer($this->writer->outreach($lead, $offer), $lead->fit_score ? "This company fits your ideal customer with {$lead->fit_score} of 100." : null);
            $written++;
        }

        return $written;
    }

    private function content(array $args): array
    {
        $products = Product::where('status', 'active')->orderByRaw('CASE WHEN images IS NULL THEN 1 ELSE 0 END')->orderByDesc('score')->limit(20)->get(['id', 'title', 'description', 'price', 'currency', 'url', 'images']);
        $text = (string) ($args['text'] ?? '');
        if ($products->isEmpty() && $text === '' && ! ($this->tenant->profile['products'] ?? null)) {
            throw new Skip('I need products or a description of what you sell first.');
        }
        $posts = min(7, max(1, (int) ($args['count'] ?? 5)));
        $emails = $this->run->kind === 'setup' ? 2 : 0;
        $ideas = array_slice(array_column(ResearchProject::where('status', 'complete')->latest('id')->value('findings')['ideas'] ?? [], 'idea'), 0, 6);
        $brief = array_values(array_filter([$text, $this->run->state['answer'] ?? null, ...$ideas]));
        $items = $this->writer->plan($products->map(fn ($p) => ['id' => $p->id, 'title' => $p->title, 'description' => Str::limit((string) $p->description, 400), 'price' => $p->price, 'currency' => $p->currency, 'url' => $p->url] + Prompts::known($p))->all(), $brief, $posts, $emails);
        if (! $items) {
            throw new Skip('There was nothing to write about yet.');
        }
        $byId = $products->keyBy('id');
        $day = $this->nextFreeDay();
        $scheduled = [];
        foreach ($items as $item) {
            $product = $byId[$item->product_id] ?? null;
            $item->update(['scheduled_at' => $day->utc(), 'meta' => $item->meta + array_filter(['image_url' => $product?->images[0] ?? null, 'link' => $product?->url ?? $this->tenant->shop_url])]);
            $this->approvals->offer($item, $product ? "Shows {$product->title}. No other post is planned for {$day->format('j M')}." : "No other post is planned for {$day->format('j M')}.");
            $scheduled[] = $day;
            $day = $this->weekday($day->addDay());
        }
        $this->remember(['content_ids' => array_map(fn ($i) => $i->id, $items)]);
        $mails = count(array_filter($items, fn ($i) => $i->type === 'email'));

        return [implode(' and ', array_filter([$this->many(count($items) - $mails, 'post'), $mails ? $this->many($mails, 'e-mail') : null])).", from {$scheduled[0]->format('j M')} to ".end($scheduled)->format('j M'), '/studio/calendar'];
    }

    /** One text the owner asked for, out of several from the same idea. */
    private function text(array $args): array
    {
        $item = $this->writer->idea($args['type'], $args['brief'], Product::find($args['product_id'] ?? 0), Campaign::find($args['campaign_id'] ?? 0), language: $args['language'] ?? null);

        return [Str::limit($item->title, 110), "/studio/{$item->id}"];
    }

    private function channelTexts(array $args): array
    {
        $done = 0;
        foreach (Product::whereIn('id', $args['ids'])->get() as $product) {
            if (! $this->mayGoOn($done)) {
                break;
            }
            $item = $this->writer->market($product, $args['market']);
            $this->approvals->offer($item);
            $done++;
        }

        return [$this->many($done, 'listing').' for '.MarketTexts::markets()[$args['market']], '/approvals'];
    }

    private function campaigns(array $args): array
    {
        $text = (string) ($args['text'] ?? '');
        // Without products the campaign is about the business itself.
        $products = $this->sample(15) ?: array_map(fn ($sells) => ['title' => $sells], array_filter([$this->tenant->profile['products'] ?? null]));
        if (! $products && $text === '') {
            throw new Skip('I need products or a description of what you sell first.');
        }
        $plans = array_slice($this->ai->run($this->prompts->campaigns($text ? [['title' => $text], ...$products] : $products, $this->tenant->profile['countries'] ?? [], $text ? 1 : 2))->data['campaigns'], 0, 2);
        $links = $this->tenant->shop_url;
        foreach ($plans as $c) {
            $channel = in_array($c['channel'], ['Facebook', 'Pinterest', 'E-mail'], true) ? $c['channel'] : 'Facebook';
            $campaign = Campaign::firstOrCreate(['name' => mb_substr($c['name'], 0, 120)], ['channel' => $channel, 'objective' => $c['objective'], 'plan' => $c['steps'], 'status' => 'planning', 'landing_url' => $links, 'utm' => ['source' => Str::slug($channel), 'medium' => $channel === 'E-mail' ? 'email' : 'social', 'campaign' => Str::slug($c['name'])]]);
            Experiments::add($c['tests'] ?? [], $campaign);
            ContentItem::whereIn('id', $this->run->state['content_ids'] ?? [])->whereNull('campaign_id')->where('channel', $channel)->update(['campaign_id' => $campaign->id]);
        }

        return $plans ? [$this->many(count($plans), 'campaign').' with goals, tracking links and ideas to test', '/campaigns'] : throw new Skip('There was nothing to plan yet.');
    }

    private function automations(): array
    {
        $on = [];
        foreach (['new-products', 'low-stock'] as $key) {
            $t = WorkflowEngine::TEMPLATES[$key];
            if (Workflow::where('name', $t['name'])->exists()) {
                continue;
            }
            try {
                $this->limits->within('workflows', fn () => Workflow::create(['name' => $t['name'], 'trigger' => $t['trigger'], 'steps' => $t['steps'], 'status' => 'active']));
                $on[] = $t['name'];
            } catch (LimitReached) {
                break;
            }
        }

        return $on ? [implode(' and ', $on), '/automations'] : throw new Skip('Your routines are already set up.');
    }

    private function research(array $args): array
    {
        $question = (string) ($args['text'] ?? '') ?: 'What do buyers look for?';
        $project = ResearchProject::create(['title' => Str::limit($question, 200), 'category' => mb_substr($this->tenant->profile['category'] ?? 'Products', 0, 200), 'country' => ($args['country'] ?? '') ?: ($this->tenant->profile['countries'][0] ?? 'India'), 'question' => $question, 'status' => 'running']);
        $this->investigate($project, [trim("{$project->category} {$project->country} {$question}")]);

        return [Str::limit($project->findings['summary'], 120), "/research/{$project->id}"];
    }

    private function task(array $args): array
    {
        $task = Task::create(['title' => mb_substr(($args['text'] ?? '') ?: 'Follow up', 0, 250), 'type' => 'agent', 'due_on' => now()->addDays(min(90, max(0, (int) ($args['count'] ?? 7))))->toDateString()]);

        return ['Task for '.$task->due_on->format('j M'), '/tasks'];
    }

    private function results(): array
    {
        $summary = app(Metrics::class)->weekly()->summary;
        foreach (array_slice($summary['next_actions'], 0, 4) as $action) {
            Task::firstOrCreate(['title' => mb_substr($action, 0, 250), 'status' => 'open'], ['type' => 'agent']);
        }

        return [$this->many(count($summary['next_actions']), 'next action'), '/analytics'];
    }

    private function plan(): array
    {
        if (! Features::on('plan', $this->tenant)) {
            throw new Skip('The weekly plan is not part of your plan right now.');
        }
        $plan = app(Planner::class)->make($this->run->kind === 'setup');

        return [$this->many(count($plan->tasks), 'task').' planned', '/week'];
    }

    /** A second pair of eyes for what the others wrote in this run. Rules only, so it costs nothing. */
    private function check(): array
    {
        $items = ContentItem::where('agent_run_id', $this->run->id)->whereIn('status', ['draft', 'review', 'scheduled'])->get(['id', 'title', 'questions', 'warnings', 'type']);
        $prices = Approval::where('action_type', 'change_price')->where('status', 'pending')->where('created_at', '>=', $this->run->started_at ?? $this->run->created_at)->count();
        if ($items->isEmpty() && ! $prices) {
            throw new Skip('There is nothing new to check.');
        }
        $ask = $items->filter(fn ($i) => $i->openQuestions())->count();
        $warn = $items->filter(fn ($i) => $i->warnings && ! $i->openQuestions())->count();
        $good = $items->count() - $ask - $warn;
        $parts = array_filter([$good ? "{$good} fine" : null, $ask ? "{$ask} with facts you must confirm" : null, $warn ? "{$warn} with a warning" : null, $prices ? $this->many($prices, 'price').' inside your limits' : null]);

        return [$this->many($items->count() + $prices, 'thing').' checked: '.implode(', ', $parts), '/approvals'];
    }

    /* ---------- why sales fell ---------- */

    private function whyCount(): array
    {
        $w = Why::show($this->tenant, 30);
        if (! $w || $w['change'] >= 0) {
            throw new UserError($w ? 'Sales did not fall in the last 30 days.' : 'There are not enough orders to compare two times yet.');
        }
        $this->remember(['why' => $w]);

        return [$this->many(count($w['reasons']), 'possible reason').' in your figures', '/problems/why'];
    }

    private function whyShops(): array
    {
        $shops = Features::on('watch', $this->tenant) ? Competitor::orderByRaw('CASE WHEN checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('checked_at')->limit(3)->get() : collect();
        if ($shops->isEmpty()) {
            throw new Skip('You watch no other shop yet. Add some in Research Lab, Competitors.');
        }
        $read = 0;
        foreach ($shops as $shop) {
            $this->guard->assertRunning();
            $read += rescue(function () use ($shop) {
                app(Competitors::class)->look($shop);

                return 1;
            }, 0, false);
        }
        $changes = CompetitorChange::with('competitor:id,name')->where('created_at', '>=', now()->subDays(30))->latest('id')->limit(5)->get();
        $this->remember(['shops' => $changes->map(fn ($c) => "{$c->competitor?->name}: {$c->title}")->all()]);

        return [$this->many($read, 'shop').' read, '.$this->many($changes->count(), 'change').' in 30 days', '/research/shops'];
    }

    private function whyPage(): array
    {
        $lost = array_find($this->run->state['why']['reasons'], fn ($r) => $r['trust'] !== 'high' && preg_match('#^/products/(\d+)$#', (string) $r['link']));
        $product = $lost ? Product::find((int) basename($lost['link'])) : null;
        if (! $product?->url || ! Features::on('review', $this->tenant)) {
            throw new Skip($lost ? 'This product has no public page that I can read.' : 'Every product that lost has a clear reason already.');
        }
        $pages = app(ProductPages::class);
        $pages->look($product);
        $found = array_column($pages->one($product)['findings'], 'name');
        $this->remember(['page' => $found ? ["Page of “{$product->title}”: ".implode(', ', array_slice($found, 0, 4))] : []]);

        return [$found ? $this->many(count($found), 'thing').' that may stop buyers' : 'The page looks fine', "/products/{$product->id}"];
    }

    private function whyCheck(): array
    {
        $state = $this->run->state;
        $w = $state['why'];
        $n = fn (float $v) => "{$w['currency']} ".number_format($v);
        $line = fn ($r) => "{$r['title']}".($r['amount'] ? " ({$n($r['amount'])} less)" : '').". {$r['text']}";
        $of = fn (string $trust) => array_values(array_map($line, array_filter($w['reasons'], fn ($r) => $r['trust'] === $trust)));
        $weak = count($of('low'));
        $facts = [
            'result' => "Sales fell by {$n(abs($w['change']))} in 30 days, from {$n($w['before'])} to {$n($w['total'])}.",
            'measured' => $of('high'), 'possible' => [...$of('medium'), ...($state['page'] ?? []), ...($state['shops'] ?? [])], 'not_known' => array_column($w['unknown'], 'what'),
        ];
        $this->remember(['facts' => $facts]);

        return [count($facts['measured']).' measured, '.count($facts['possible']).' only possible'.($weak ? ", {$weak} left out because nothing supports it" : ''), '/problems/why'];
    }

    private function whyAnswer(): array
    {
        $facts = $this->run->state['facts'];
        $plain = Prompts::whyPlain($facts);
        try {
            $text = trim($this->ai->run($this->prompts->why($facts))->data['text']);
        } catch (LimitReached) {
            $text = ''; // The figures are there. Only the nicer words are missing.
        }
        $text = $text === '' || Numbers::unknown($text, $facts) ? $plain : mb_substr($text, 0, 2000);
        $this->remember(['result' => ['text' => $text] + $facts]);

        return ['The answer is ready', null];
    }

    /** Finds pages, reads them and lets the AI answer. Also used by Research Lab. */
    /** The same question again, with a note of what is different from last time. */
    public function again(ResearchProject $project): void
    {
        $this->investigate($project, [trim("{$project->category} {$project->country} {$project->question}")]);
    }

    /** A new question with the usual category and country of the shop. A try that broke down is used again. */
    public function ask(string $question, ?string $category = null, ?string $country = null, ?array $urls = null): ResearchProject
    {
        $profile = $this->context->tenant()->profile ?? [];
        $project = ResearchProject::where('question', $question)->whereNull('researched_at')->where('created_at', '>', now()->subHour())->latest('id')->first() ?? ResearchProject::create([
            'title' => Str::limit($question, 200), 'question' => $question, 'category' => $category ?: ($profile['category'] ?? 'Products'), 'country' => $country ?: ($profile['countries'][0] ?? 'India'), 'source_urls' => $urls, 'status' => 'running',
        ]);
        $this->investigate($project, [trim("{$project->category} {$project->country} {$project->question}")]);

        return $project;
    }

    public function investigate(ResearchProject $project, array $queries): void
    {
        $chosen = $project->source_urls ?? [];
        $sources = $chosen || Agent::rules($this->context->tenant())['sources']['web'] ? app(WebSearch::class)->pages($queries, $chosen) : [];
        $before = $project->findings;
        try {
            $findings = $this->ai->run($this->prompts->research((string) $project->question, $project->category, $project->country, $sources, $before))->data;
        } catch (UserError $e) {
            $project->update(['status' => 'failed', 'error' => $e->getMessage()]);
            throw $e;
        }
        // Only notes about pages that were really read are kept.
        $findings['competitors'] = array_values(array_filter($findings['competitors'], fn ($c) => isset($sources[$c['source_index']])));
        $urls = fn (array $list) => array_column($list, 'title', 'url');
        $changes = $before ? [
            'since' => $project->researched_at?->toIso8601String(), 'items' => $findings['changes'] ?? [],
            'new_pages' => array_values(array_diff_key($urls($sources), $urls($project->sources ?? []))), 'gone_pages' => array_values(array_diff_key($urls($project->sources ?? []), $urls($sources))),
        ] : null;
        unset($findings['changes']);
        $project->update(['status' => 'complete', 'error' => null, 'findings' => $findings, 'changes' => $changes, 'researched_at' => now(), 'sources' => array_map(fn ($s) => ['url' => $s['url'], 'title' => $s['title'], 'read_at' => now()->toIso8601String()], $sources)]);
        Keywords::collect($project);
    }

    /** The cap protects the owner's credits and the platform's cost. Work already done is kept. */
    private function mayGoOn(int $done): bool
    {
        $this->guard->assertRunning();
        $spent = $this->agent->spent($this->run);
        $cost = (float) config('growvia.agent.max_cost');
        if ($spent['credits'] < $this->run->max_credits && ($cost <= 0 || $spent['cost'] < $cost) && $this->limits->left('ai_credits') > 0) {
            return true;
        }
        if ($done > 0) {
            return false;
        }
        throw new Skip($this->limits->left('ai_credits') > 0 ? 'I reached the limit for one run. Start me again for more.' : 'Your AI credits are used up.');
    }

    private function known(): array
    {
        return $this->run->state['understood'] ?? throw new Skip('I could not learn about your business first. Fix the first step, then press Try again.');
    }

    private function lastUnderstood(): array
    {
        return AgentRun::where('kind', 'setup')->latest('id')->value('state')['understood'] ?? [];
    }

    private function remember(array $facts): void
    {
        $this->run->update(['state' => $facts + ($this->run->state ?? [])]);
    }

    private function sample(int $max): array
    {
        return Product::where('status', 'active')->orderByDesc('score')->limit($max)->get(['title', 'description', 'price', 'currency', 'specs'])
            ->map(fn ($p) => ['title' => $p->title, 'description' => Str::limit((string) $p->description, 200), 'price' => $p->price, 'currency' => $p->currency, 'details' => array_slice($p->specs ?? [], 0, 6)])->all();
    }

    /** The first weekday without planned content, at 10:00 in the shop's time zone. */
    private function nextFreeDay(): CarbonImmutable
    {
        $day = CarbonImmutable::now($this->tenant->timezone)->addDay()->setTime(10, 0);
        $last = ContentItem::whereIn('type', ['social_caption', 'pin', 'email'])->whereIn('status', ['review', 'approved', 'scheduled'])->max('scheduled_at');
        if ($last && ($after = CarbonImmutable::parse($last, 'UTC')->setTimezone($this->tenant->timezone)->addDay()->setTime(10, 0))->gt($day)) {
            $day = $after;
        }

        return $this->weekday($day);
    }

    private function weekday(CarbonImmutable $day): CarbonImmutable
    {
        return $day->isWeekend() ? $this->weekday($day->addDay()) : $day;
    }

    private function many(int $n, string $what): string
    {
        return "{$n} {$what}".($n === 1 ? '' : 's');
    }
}
