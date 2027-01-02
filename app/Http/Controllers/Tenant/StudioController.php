<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Agent;
use App\Ai\Alike;
use App\Ai\Prompts;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Campaigns\Campaigns;
use App\Catalog\Facts;
use App\Catalog\MarketTexts;
use App\Channels\Channels;
use App\Contacts\GroupMails;
use App\Contacts\Returning;
use App\Growth\BrandCheck;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\BrandProfile;
use App\Models\Campaign;
use App\Models\ChannelAccount;
use App\Models\ContentComment;
use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Models\Picture;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\TextRating;
use App\Pictures\Library;
use App\Pictures\Pictures;
use App\Platform\Features;
use App\Platform\Providers;
use App\Studio\Comments;
use App\Studio\Films;
use App\Studio\Ratings;
use App\Studio\Versions;
use App\Studio\Videos;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Marketing Studio and Campaigns. */
class StudioController extends Controller
{
    private const CARD = ['id', 'type', 'channel', 'title', 'status', 'scheduled_at', 'published_at', 'campaign_id', 'product_id'];

    public function __construct(private Approvals $approvals, private Writer $writer, private Pictures $pictures) {}

    public function index()
    {
        return ContentItem::where('type', '!=', 'outreach')->where(fn ($q) => $q->whereNotIn('status', ['published', 'rejected'])->orWhere('updated_at', '>=', now()->subDays(30)))->latest('id')->limit(200)->get(self::CARD);
    }

    public function calendar(Request $request, TenantContext $context)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];
        $from = CarbonImmutable::createFromFormat('!Y-m', $month, $context->tenant()->timezone);

        return ContentItem::whereBetween('scheduled_at', [$from->utc(), $from->addMonth()->utc()])->orderBy('scheduled_at')->get(self::CARD);
    }

    /** Things worth making, taken from the shop's own products and research. No AI credit is used for this. */
    public function ideas(TenantContext $context)
    {
        $products = Product::where('status', 'active')->whereNotIn('id', ContentItem::whereNotIn('type', ['listing', 'translated_listing', 'market_listing'])->whereNotNull('product_id')->where('created_at', '>=', now()->subDays(30))->select('product_id'))->orderByDesc('score')->limit(6)->get(['id', 'title']);
        $research = array_column(ResearchProject::where('status', 'complete')->latest('id')->value('findings')['ideas'] ?? [], 'idea');
        $what = $context->tenant()->profile['category'] ?? 'your products';
        $ideas = [];
        foreach (['social_caption' => 'Introduce %s', 'pin' => 'Show %s in use', 'email' => 'Why people like %s', 'ad_copy' => 'Short ads for %s', 'creative_brief' => 'Photo ideas for %s'] as $type => $text) {
            if ($p = $products->shift()) {
                $ideas[] = ['type' => $type, 'brief' => sprintf($text, $p->title), 'product_id' => $p->id];
            }
        }
        foreach (array_slice($research, 0, 3) as $idea) {
            $ideas[] = ['type' => 'social_caption', 'brief' => $idea, 'product_id' => null];
        }
        $ideas[] = ['type' => 'blog_outline', 'brief' => "How to choose {$what}", 'product_id' => null];

        return $ideas;
    }

    public function store(Request $request)
    {
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(Prompts::CONTENT_TYPES))], 'brief' => 'required|string|max:1000', 'product_id' => 'nullable|integer', 'campaign_id' => 'nullable|integer', 'parent_id' => 'nullable|integer', 'language' => ['nullable', Rule::in(Prompts::LANGUAGES)]]);
        $find = fn (string $model, string $key) => ! empty($data[$key]) ? $model::findOrFail($data[$key]) : null;
        $product = $find(Product::class, 'product_id');
        $source = $find(ContentItem::class, 'parent_id');
        if ($source && (! in_array($source->status, ['approved', 'scheduled', 'published'], true) || in_array($source->type, ['listing', 'translated_listing', 'market_listing', 'outreach'], true))) {
            throw new UserError('Approve this text first. Then it can be reworked for other channels.');
        }
        $this->assertLong([$data['type']]);
        $item = $this->writer->idea($data['type'], $data['brief'], $product, $find(Campaign::class, 'campaign_id'), $source, $data['language'] ?? $source->meta['language'] ?? null);

        return response()->json($item->only(['id']), 201);
    }

    /** One idea as several texts. The agent writes them in the background. */
    public function several(Request $request, Agent $agent)
    {
        $data = $request->validate(['types' => 'required|array|min:1|max:9', 'types.*' => ['distinct', Rule::in(array_keys(Prompts::CONTENT_TYPES))], 'brief' => 'required|string|max:1000', 'product_id' => 'nullable|integer', 'campaign_id' => 'nullable|integer', 'language' => ['nullable', Rule::in(Prompts::LANGUAGES)]], ['types.required' => 'Choose at least one text.']);
        $this->assertLong($data['types']);
        $product = empty($data['product_id']) ? null : Product::findOrFail($data['product_id']);
        $campaign = empty($data['campaign_id']) ? null : Campaign::findOrFail($data['campaign_id']);

        return response()->json($agent->texts($data['types'], $data['brief'], $product?->id, $data['language'] ?? null, $campaign?->id)->only(['id']), 201);
    }

    private function assertLong(array $types): void
    {
        if (array_intersect($types, array_keys(Prompts::CREDITS)) && ! Features::on('long', app(TenantContext::class)->tenant())) {
            throw new UserError('Long texts and video scripts are not part of your plan right now.');
        }
    }

    public function words()
    {
        return BrandProfile::firstOrCreate()->words ?? [];
    }

    public function saveWords(Request $request)
    {
        $data = $request->validate(['words' => 'present|array|max:100', 'words.*.word' => 'required|string|max:80|distinct:ignore_case', 'words.*.in' => ['present', 'array:'.implode(',', Prompts::LANGUAGES)], 'words.*.in.*' => 'nullable|string|max:80'], ['words.*.word.required' => 'Enter your own word, or remove this line.', 'words.*.word.distinct' => 'This word is in the list twice.']);
        $words = array_map(fn ($w) => ['word' => trim($w['word']), 'in' => array_filter(array_map(fn ($x) => trim((string) $x), $w['in']))], $data['words']);
        BrandProfile::firstOrCreate()->update(['words' => $words]);

        return $words;
    }

    public function show(ContentItem $item)
    {
        $wanted = isset($item->meta['auto']) || ! Channels::goesOut($item) ? null : Channels::usual($item->type);
        $group = $item->meta['group'] ?? null;

        return $item->load('product:id,title,url,images', 'campaign:id,name')->toArray() + [
            'open_approval' => Approval::where('content_item_id', $item->id)->whereIn('status', ['pending', 'waiting', 'approved', 'failed'])->latest('id')->first(['id', 'status', 'needs', 'error', 'note']),
            'translations' => ContentItem::where('parent_id', $item->id)->latest('id')->get(['id', 'title', 'status', 'meta'])->filter(fn ($t) => isset($t->meta['language']))->map(fn ($t) => $t->only(['id', 'title', 'status']) + ['language' => $t->meta['language']])->values(),
            'rating' => $item->prompt_version ? Ratings::mine($item, request()->user())?->only(['good', 'reasons', 'note']) : null,
            'comments' => Comments::of($item), 'versions' => Versions::of($item),
            'market' => $item->type === 'market_listing' && ($p = Product::find($item->product_id)) ? MarketTexts::check($item->channel, $p, $text = MarketTexts::ofItem($item)) + ['rules' => MarketTexts::rules($item->channel), 'words' => MarketTexts::buyerWords($p, $text)] : null,
            'auto' => $item->meta['auto'] ?? null, 'group' => $group && isset(Returning::GROUPS[$group]) ? ['name' => Returning::GROUPS[$group][0], 'people' => $item->status === 'published' ? null : app(GroupMails::class)->count($group)] : null,
            'video' => $item->type === 'video_script' && Features::on('video', app(TenantContext::class)->tenant()) ? ['ready' => Providers::ready('youtube'), 'max_mb' => (int) config('growvia.youtube.max_mb'), 'part' => Videos::PART] : null,
            'film' => $item->type === 'video_script' && Films::ready(app(TenantContext::class)->tenant()) ? app(Films::class)->of($item) : null,
            'provider' => $wanted, 'pictures' => $this->pictures->of($item), 'can_make_pictures' => Pictures::ready(), 'picture_credits' => (int) config('growvia.ai.picture_credits'), 'ai_picture' => Pictures::isAi($item->meta['image_url'] ?? null),
            'places' => $wanted ? ChannelAccount::where('status', 'connected')->whereIn('provider', Channels::allowed($item->type))->get()->flatMap(fn ($a) => array_map(fn ($t) => ['account_id' => $a->id, 'provider' => $a->provider, 'target' => $t['id'], 'name' => $t['name'], 'default' => ($a->selected['publish'] ?? null) === $t['id']], $a->options['publish'] ?? []))->values() : [],
        ];
    }

    public function update(Request $request, ContentItem $item, Channels $channels)
    {
        $data = $request->validate([
            'title' => 'required|string|max:250', 'body' => 'nullable|string|max:20000', 'scheduled_at' => 'nullable|date', 'link' => 'nullable|url:http,https|max:500', 'image_url' => 'nullable|url:http,https|max:1000', 'campaign_id' => 'nullable|integer',
            'meta_title' => 'nullable|string|max:250', 'meta_description' => 'nullable|string|max:500', 'hashtags' => 'nullable|array|max:20', 'hashtags.*' => 'string|max:80',
            'faqs' => 'sometimes|array|max:10', 'faqs.*.question' => 'required|string|max:300', 'faqs.*.answer' => 'required|string|max:1500', 'faqs_off' => 'sometimes|boolean',
            'scenes' => 'sometimes|array|max:12', 'scenes.*.seconds' => 'required|integer|between:1,60', 'scenes.*.picture' => 'nullable|string|max:500', 'scenes.*.words' => 'nullable|string|max:600',
            'destination' => 'nullable|array:manual,account_id,target', 'destination.manual' => 'boolean', 'destination.account_id' => 'integer', 'destination.target' => 'string|max:190',
            'video' => 'sometimes|nullable|array:privacy,kids,synthetic', 'video.privacy' => 'required_with:video|in:public,unlisted,private', 'video.kids' => 'nullable|boolean', 'video.synthetic' => 'boolean',
            'bullets' => 'sometimes|array|max:10', 'bullets.*' => 'string|max:500', 'search_words' => 'sometimes|nullable|string|max:500',
            'answers' => 'nullable|array', 'answers.*' => 'in:yes,no',
        ]);
        if ($item->status === 'published') {
            throw new UserError('This is already online. Make a copy to change it.');
        }
        if (! empty($data['campaign_id'])) {
            Campaign::findOrFail($data['campaign_id']);
        }
        $before = Versions::wording($item);
        $this->approvals->withdraw($item);
        $meta = array_filter(array_intersect_key($data, array_flip(['link', 'image_url', 'meta_title', 'meta_description', 'hashtags']))) + array_diff_key($item->meta ?? [], array_filter(array_intersect_key($data, array_flip(['link', 'image_url'])), 'is_null'));
        $lists = array_intersect_key($data, ['faqs' => 1, 'faqs_off' => 1, 'scenes' => 1, 'bullets' => 1, 'search_words' => 1]);
        $meta = array_filter($lists) + array_diff_key($meta, $lists);
        if (isset($meta['video'], $data['video'])) {
            $meta['video'] = ['privacy' => $data['video']['privacy'], 'kids' => $data['video']['kids'] ?? null, 'synthetic' => ! empty($meta['video']['ai']) || ($data['video']['synthetic'] ?? false)] + $meta['video'];
        }
        $place = $data['destination'] ?? null;
        $item->fill(['title' => $data['title'], 'body' => $data['body'] ?? '', 'scheduled_at' => $data['scheduled_at'] ?? null, 'campaign_id' => $data['campaign_id'] ?? null, 'meta' => $meta, 'status' => 'draft', 'due_notified_at' => null]);
        if ($item->questions) {
            // Someone read and saved the text: facts answered "no" are expected to be corrected in it.
            $item->questions = array_map(fn ($q, $i) => ['answer' => $data['answers'][$i] ?? $q['answer']] + $q, $item->questions, array_keys($item->questions));
        }
        $item->destination = match (true) {
            ! $place => null, $place['manual'] ?? false => ['manual' => true], default => $channels->destination($item, $place),
        };
        $item->warnings = [...Prompts::warnings("{$item->title} {$item->body} ".json_encode($meta, JSON_UNESCAPED_UNICODE), BrandProfile::first()), ...array_filter([Alike::warning($item)])];
        $item->save();
        Versions::keep($item, $before, 'edit');
        $this->pictures->mark($item);
        Facts::learn($item);

        return $this->show($item);
    }

    /** Writes the same idea again. The old text stays available as an earlier version. */
    public function rewrite(Request $request, ContentItem $item)
    {
        $wish = $request->validate(['wish' => 'nullable|string|max:500'])['wish'] ?? '';
        if (in_array($item->status, ['published', 'scheduled'], true) || in_array($item->type, ['translated_listing', 'outreach'], true)) {
            throw new UserError('This text cannot be written again.');
        }
        $this->assertLong([$item->type]);
        $new = $item->type === 'market_listing' && $item->product ? $this->writer->market($item->product, $item->channel, $item->meta['language'] ?? null) : ($item->type === 'listing' && $item->product ? $this->writer->listing($item->product) : $this->writer->content($item->type, $item->channel, trim(($item->meta['brief'] ?? $item->title)." {$wish}"), $item->product, $item->campaign, null, $item->meta['language'] ?? null));
        $before = Versions::wording($item);
        $this->approvals->withdraw($item);
        $item->update(['title' => $new->title, 'body' => $new->body, 'warnings' => $new->warnings, 'questions' => $new->questions, 'prompt_version' => $new->prompt_version, 'status' => 'draft', 'meta' => $new->meta + ($item->meta ?? [])]);
        $new->delete();
        Versions::keep($item, $before, 'rewrite');
        $this->pictures->mark($item);

        return $this->show($item);
    }

    /** A new draft in another language. The original is not touched. */
    public function translate(Request $request, ContentItem $item)
    {
        $language = $request->validate(['language' => ['required', Rule::in(Prompts::LANGUAGES)]])['language'];
        if (! in_array($item->status, ['approved', 'scheduled', 'published'], true) || in_array($item->type, ['outreach', 'market_listing'], true)) {
            throw new UserError($item->type === 'market_listing' ? 'Choose the language when you write this text.' : 'Approve this text first. Then its facts are checked and it can be translated.');
        }
        if (ContentItem::where('parent_id', $item->id)->where('status', '!=', 'rejected')->get(['id', 'meta'])->contains(fn ($t) => ($t->meta['language'] ?? null) === $language)) {
            throw new UserError("There is already a text in {$language}. Delete it first to translate again.");
        }

        return response()->json($this->writer->translate($item, $language)->only(['id']), 201);
    }

    /** An earlier wording again. It needs approval like any other change. */
    public function restore(ContentItem $item, int $version)
    {
        if ($item->status === 'published') {
            throw new UserError('This is already online. Make a copy to change it.');
        }
        $old = ContentVersion::where('content_item_id', $item->id)->findOrFail($version);
        $this->approvals->withdraw($item);
        Versions::restore($item, $old);
        $item->update(['warnings' => [...Prompts::warnings("{$item->title} {$item->body} ".json_encode($item->meta, JSON_UNESCAPED_UNICODE), BrandProfile::first()), ...array_filter([Alike::warning($item)])]]);
        $this->pictures->mark($item);

        return $this->show($item);
    }

    public function comment(Request $request, ContentItem $item, Comments $comments)
    {
        $comments->add($item, $request->user(), $request->validate(['text' => 'required|string|max:2000'])['text']);

        return $this->show($item);
    }

    /** People remove their own remarks; owners and admins remove any. */
    public function deleteComment(Request $request, TenantContext $context, ContentItem $item, int $comment)
    {
        $found = ContentComment::where('content_item_id', $item->id)->findOrFail($comment);
        abort_unless($found->user_id === $request->user()->id || $context->can('approvals.review'), 403, 'You can only delete your own comments.');
        $found->delete();

        return $this->show($item);
    }

    /** Another date or time, without a new approval. */
    public function move(Request $request, ContentItem $item)
    {
        $this->approvals->move($item, CarbonImmutable::parse($request->validate(['scheduled_at' => 'required|date'])['scheduled_at']));

        return $this->show($item->refresh());
    }

    public function send(Request $request, ContentItem $item)
    {
        if (in_array($item->status, ['published', 'scheduled'], true)) {
            throw new UserError('This was already approved.');
        }
        $this->approvals->request($item, $request->user()->id);

        return $this->show($item->refresh());
    }

    /** A new AI picture, or every channel size from a photo. The text needs approval again afterwards. */
    public function picture(Request $request, ContentItem $item)
    {
        $data = $request->validate(['idea' => 'required_without_all:photo,file|nullable|string|max:500', 'photo' => 'nullable|url:http,https|max:1000', 'file' => 'nullable|integer']);
        if (in_array($item->status, ['published', 'scheduled'], true) || in_array($item->type, ['listing', 'translated_listing', 'market_listing', 'outreach'], true)) {
            throw new UserError('Pictures can be added to drafts of posts, Pins, e-mails and ads.');
        }
        if (! empty($data['file'])) {
            $picture = Picture::findOrFail($data['file']);
            app(Library::class)->assertUsable($picture);
            $this->pictures->use($item, $picture);
        } else {
            empty($data['photo']) ? $this->pictures->generate($item->loadMissing('product'), $data['idea']) : $this->pictures->fromPhoto($item, $data['photo']);
        }
        $this->approvals->withdraw($item);
        $item->update(['status' => 'draft']);

        return $this->show($item);
    }

    /** One part of the finished film. The last one puts it into the text, which then needs approval again. */
    public function video(Request $request, ContentItem $item, Videos $videos)
    {
        $data = $request->validate(['start' => 'required|integer|min:0', 'total' => 'required|integer|min:1', 'name' => 'required|string|max:250']);
        Providers::assertReady('youtube');
        if (! $videos->part($item, $request->getContent(), (int) $data['start'], (int) $data['total'], $data['name'])) {
            return ['done' => false];
        }
        $this->approvals->withdraw($item);
        $item->update(['status' => 'draft']);

        return ['done' => true];
    }

    /** A worker makes the film. The page looks again until it is there. */
    public function film(Request $request, ContentItem $item, Films $films)
    {
        $wish = $request->validate(['idea' => 'required|string|max:1000', 'shape' => 'required|in:tall,wide', 'seconds' => ['required', 'integer', Rule::in(Films::SECONDS)], 'photo' => 'required|boolean']);
        if (! Films::ready(app(TenantContext::class)->tenant())) {
            throw new UserError('AI films are not set up yet. Film the scenes yourself and add the file.');
        }
        $films->request($item, $wish);

        return response()->json($this->show($item), 202);
    }

    /** To look at it before it goes out. */
    public function watch(ContentItem $item)
    {
        $path = Videos::path($item->tenant_id, $item->meta['video'] ?? []) ?? abort(404);

        return response()->file($path, ['Content-Type' => $item->meta['video']['mime'] ?? 'video/mp4', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function removeVideo(ContentItem $item, Videos $videos)
    {
        $videos->assertFree($item);
        $this->approvals->withdraw($item);
        $videos->forget($item);
        $item->update(['status' => 'draft', 'destination' => null, 'questions' => Videos::withoutFilm($item), 'meta' => array_diff_key($item->meta ?? [], ['video' => 1])]);

        return $this->show($item);
    }

    /** For texts the owner posted by hand. */
    public function posted(ContentItem $item)
    {
        if ($item->status === 'published' || ! in_array($item->status, ['approved', 'scheduled'], true)) {
            throw new UserError('Only approved texts can be marked as posted.');
        }
        $this->approvals->withdraw($item);
        $item->update(['status' => 'published', 'published_at' => now()]);
        app(Videos::class)->forget($item);

        return $this->show($item);
    }

    public function destroy(ContentItem $item)
    {
        $this->approvals->withdraw($item);
        $this->pictures->forget($item);
        app(Videos::class)->forget($item);
        $item->delete();

        return response()->noContent();
    }

    public function rate(Request $request, ContentItem $item)
    {
        $data = $request->validate(['good' => 'required|boolean', 'reasons' => 'nullable|array', 'reasons.*' => ['distinct', Rule::in(array_keys(Ratings::REASONS))], 'note' => 'nullable|string|max:300']);
        if (! $item->prompt_version) {
            throw new UserError('The AI did not write this text.');
        }
        Ratings::rate($item, $request->user(), $data['good'], $data['reasons'] ?? [], $data['note'] ?? null);

        return $this->show($item);
    }

    public function forgetRemark(TextRating $rating)
    {
        Ratings::forget($rating);

        return $this->brand();
    }

    public function brand()
    {
        return BrandProfile::firstOrCreate()->toArray() + ['remarks' => Ratings::remarks()];
    }

    public function saveBrand(Request $request)
    {
        $data = $request->validate(['tone' => 'nullable|string|max:1000', 'audience' => 'nullable|string|max:1000', 'visual_guidelines' => 'nullable|string|max:2000', 'logo_url' => 'nullable|url:http,https|max:500', 'colors' => 'nullable|array|max:5', 'colors.*' => ['string', 'regex:/^#[0-9a-fA-F]{6}$/'], 'approved_claims' => 'nullable|array|max:50', 'approved_claims.*' => 'string|max:250', 'banned_phrases' => 'nullable|array|max:50', 'banned_phrases.*' => 'string|max:120']);

        return tap(BrandProfile::firstOrCreate())->update($data);
    }

    public function campaigns()
    {
        $results = Channels::results();

        return Campaign::withCount(['contentItems', 'contentItems as published_count' => fn ($q) => $q->where('status', 'published')])->latest('id')->get()
            ->map(fn ($c) => $c->only(['id', 'name', 'channel', 'objective', 'status', 'content_items_count', 'published_count', 'target_metric', 'target_value']) + ['starts_on' => $c->starts_on?->toDateString(), 'ends_on' => $c->ends_on?->toDateString(), 'progress' => Campaigns::progress($c, Campaigns::results($c, $results))]);
    }

    public function campaign(Campaign $campaign)
    {
        $u = $campaign->utm ?? [];
        $link = $campaign->landing_url ? $campaign->landing_url.(str_contains($campaign->landing_url, '?') ? '&' : '?').http_build_query(array_filter(['utm_source' => $u['source'] ?? null, 'utm_medium' => $u['medium'] ?? null, 'utm_campaign' => $u['campaign'] ?? null])) : null;
        $results = Campaigns::results($campaign);

        return $campaign->toArray() + ['tracking_link' => $link, 'content' => ContentItem::where('campaign_id', $campaign->id)->latest('id')->get(self::CARD), 'results' => $results, 'progress' => Campaigns::progress($campaign, $results)];
    }

    public function saveCampaign(Request $request, Campaigns $campaigns, TenantContext $context, ?Campaign $campaign = null)
    {
        $new = ! $campaign?->exists;
        $data = $request->validate([
            'name' => 'required|string|max:120', 'channel' => 'required|string|max:60', 'objective' => 'required|string|max:1000', 'status' => 'sometimes|in:planning,active,paused,finished', 'budget_limit' => 'nullable|numeric|min:0|max:999999999',
            'landing_url' => 'nullable|url:http,https|max:500', 'utm' => 'nullable|array:source,medium,campaign', 'utm.*' => 'nullable|string|max:100',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => ['nullable', 'date_format:Y-m-d', ...($request->input('starts_on') ? ['after_or_equal:starts_on'] : [])],
            'target_metric' => ['nullable', 'required_with:target_value', Rule::in(array_keys(Campaigns::TARGETS))], 'target_value' => 'nullable|required_with:target_metric|numeric|gt:0|max:999999999',
        ], ['ends_on.after_or_equal' => 'The last day must be after the first day.']);
        $status = $data['status'] ?? $campaign?->status;
        $end = array_key_exists('ends_on', $data) ? $data['ends_on'] : $campaign?->ends_on?->toDateString();
        if ($status === 'active' && $end && $end < now($context->tenant()->timezone)->toDateString()) {
            throw ValidationException::withMessages(['ends_on' => 'This day is over. Choose a later one, or remove it, to keep the campaign active.']);
        }
        if ($new) {
            $data += ['status' => 'planning'];
            $data['utm'] ??= ['source' => Str::slug($data['channel']), 'medium' => $data['channel'] === 'E-mail' ? 'email' : 'social', 'campaign' => Str::slug($data['name'])];
        }
        $campaign = $new ? Campaign::create($data) : tap($campaign)->update($data);
        if (! $new && $campaign->wasChanged('status')) {
            $campaigns->moved($campaign);
        }

        return $this->campaign($campaign);
    }

    public function copyCampaign(Request $request, Campaigns $campaigns, Campaign $campaign)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'texts' => 'required|boolean']);

        return response()->json($campaigns->copy($campaign, $data['name'], $data['texts'])->only(['id']), 201);
    }

    public function deleteCampaign(Campaign $campaign)
    {
        $campaign->delete();

        return response()->noContent();
    }

    public function brandCheck()
    {
        return BrandCheck::show();
    }
}
