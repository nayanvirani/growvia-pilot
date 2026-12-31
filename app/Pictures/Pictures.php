<?php

namespace App\Pictures;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Billing\PlanLimits;
use App\Models\ContentItem;
use App\Models\Picture;
use App\Models\ServiceProvider;
use App\Platform\ProviderPool;
use App\Support\Audit;
use App\Support\SafeHttp;
use App\Support\UserError;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Makes pictures for a text: new ones with AI, or every channel size from the owner's own photo. */
class Pictures
{
    public const QUESTION = 'The AI picture shows nothing that is untrue about your product';

    public function __construct(private AiRouter $ai, private Prompts $prompts, private PlanLimits $limits) {}

    public static function ready(): bool
    {
        return (new ProviderPool('image'))->configured();
    }

    public function generate(ContentItem $item, string $idea): Picture
    {
        if (! self::ready()) {
            throw new UserError('AI pictures are not set up yet. You can use a photo of your product instead.');
        }
        $prompt = $this->prompts->picture($item, $idea);
        $shape = match (Resizer::FOR_TYPE[$item->type] ?? '') {
            '1000x1500' => 'tall', '1200x630' => 'wide', default => 'square'
        };
        $usage = $this->limits->spend((int) config('growvia.ai.picture_credits'), ['user_id' => Audit::userId(), 'agent_run_id' => $this->ai->agentRunId, 'task' => 'picture']);
        try {
            [$bytes, $provider] = $this->ai->picture(fn (ServiceProvider $p) => app(PictureClient::class)->make($p, $prompt, $shape));
            $picture = $this->store($item, Resizer::all($bytes, crop: true), ['source' => 'ai', 'prompt' => $idea, 'provider' => $provider->name]);
        } catch (\Throwable $e) {
            $this->limits->refund($usage);
            throw $e;
        }
        $usage->update(['status' => 'succeeded', 'provider' => $provider->name, 'model' => $provider->config['model'], 'cost' => $provider->config['price'] ?? 0]);
        $this->use($item, $picture);

        return $picture;
    }

    /** Every size from a real photo. No AI and no credits. */
    public function fromPhoto(ContentItem $item, string $url): Picture
    {
        [, $response] = SafeHttp::get($url, 'image/*', 15_000_000);
        if (! $response->successful() || ! Resizer::readable($response->body())) {
            throw new UserError('This address is not a photo we can use. It must be a JPG, PNG or WebP picture of at least 200 by 200 pixels.');
        }
        $picture = $this->store($item, Resizer::all($response->body(), crop: false), ['source' => 'photo']);
        $this->use($item, $picture);

        return $picture;
    }

    /** Puts the picture into the text, in the size its channel likes. */
    public function use(ContentItem $item, Picture $picture): void
    {
        $item->update(['meta' => ['image_url' => $picture->address(Resizer::FOR_TYPE[$item->type] ?? '1080x1080')] + ($item->meta ?? [])]);
        $this->mark($item);
    }

    /** An AI picture always asks the owner to confirm that it is honest. A real photo does not. */
    public function mark(ContentItem $item): void
    {
        $url = $item->meta['image_url'] ?? null;
        $before = collect($item->questions ?? []);
        $others = $before->reject(fn ($q) => ($q['kind'] ?? null) === 'picture');
        if (self::isAi($url)) {
            $known = $before->first(fn ($q) => ($q['kind'] ?? null) === 'picture' && ($q['url'] ?? null) === $url);
            $others->push($known ?? ['text' => self::QUESTION, 'answer' => null, 'kind' => 'picture', 'url' => $url]);
        }
        $item->update(['questions' => $others->values()->all() ?: null]);
    }

    public static function isAi(?string $url): bool
    {
        return $url && preg_match('#/media/([A-Za-z0-9]{40})/#', $url, $m) && Picture::where('token', $m[1])->where('source', 'ai')->exists();
    }

    /** @return list<array> For the editor */
    public function of(ContentItem $item): array
    {
        return Picture::where('content_item_id', $item->id)->latest('id')->limit(12)->get()->map(fn ($p) => $p->only(['id', 'source', 'prompt', 'created_at']) + ['sizes' => $p->addresses()])->all();
    }

    /** Pictures that already went out stay, because e-mails and posts still show them. */
    public function forget(ContentItem $item): void
    {
        if ($item->status === 'published') {
            return;
        }
        foreach (Picture::where('content_item_id', $item->id)->get() as $picture) {
            Storage::deleteDirectory("media/{$picture->tenant_id}/{$picture->token}");
            $picture->delete();
        }
    }

    private function store(ContentItem $item, array $files, array $data): Picture
    {
        if (! $files) {
            throw new UserError('This picture could not be read.');
        }
        $picture = new Picture($data + ['content_item_id' => $item->id, 'tenant_id' => $item->tenant_id, 'token' => Str::random(40), 'sizes' => array_keys($files)]);
        foreach ($files as $size => $bytes) {
            Storage::put($picture->path($size), $bytes) ?: throw new UserError('The picture could not be saved. Try again later.');
        }
        $picture->save();

        return $picture;
    }
}
