<?php

namespace App\Pictures;

use App\Models\ContentItem;
use App\Models\Picture;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Keeps every picture together with who made it and where it may be used. */
class Library
{
    private const MOST = 500;

    /** Days before the end of a permission from which the list warns. */
    private const SOON = 30;

    public function __construct(private TenantContext $context) {}

    public function list(string $show, ?string $search): array
    {
        $today = $this->today();
        $ending = fn ($q) => $q->whereNotNull('rights_until')->where('rights_until', '<=', now()->addDays(self::SOON)->toDateString());
        $page = Picture::when($show === 'own', fn ($q) => $q->where('source', 'photo'))->when($show === 'ai', fn ($q) => $q->where('source', 'ai'))->when($show === 'ending', $ending)
            ->when($search, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('name', "%{$v}%")->orWhereLike('prompt', "%{$v}%")->orWhereLike('maker', "%{$v}%")))->latest('id')->paginate(24);

        return ['ending' => $ending(Picture::query())->count(), 'page' => $page->through(fn ($p) => $p->only(['id', 'source', 'name', 'prompt', 'maker', 'rights', 'rights_note', 'created_at', 'content_item_id'])
            + ['rights_until' => $p->rights_until?->toDateString(), 'over' => self::over($p, $today), 'sizes' => $p->addresses()])];
    }

    public function add(string $bytes, bool $crop, array $data): Picture
    {
        if (Picture::where('source', 'photo')->count() >= self::MOST) {
            throw new UserError('You have '.self::MOST.' pictures. Delete some you no longer need.');
        }
        if (! Resizer::readable($bytes) || ! $files = Resizer::all($bytes, $crop)) {
            throw new UserError('This is not a picture we can use. It must be a JPG, PNG or WebP of at least 200 by 200 pixels.');
        }
        $picture = new Picture($data + ['source' => 'photo', 'tenant_id' => $this->context->id(), 'token' => Str::random(40), 'sizes' => array_keys($files)]);
        foreach ($files as $size => $content) {
            Storage::put($picture->path($size), $content) ?: throw new UserError('The picture could not be saved. Try again later.');
        }
        $picture->save();
        Audit::log('file.added', $picture->name);

        return $picture;
    }

    /** Only while its permission runs. */
    public function assertUsable(Picture $picture): void
    {
        if (self::over($picture, $this->today())) {
            throw new UserError('The permission for this picture has ended. Choose another one, or change the date if you may still use it.');
        }
    }

    /** A picture that a post or an e-mail shows must stay. */
    public function delete(Picture $picture): void
    {
        $uses = ContentItem::where('meta->image_url', 'like', "%{$picture->token}%")->where('status', '!=', 'rejected')->first(['id', 'title']);
        if ($uses) {
            throw new UserError("“{$uses->title}” uses this picture. Choose another picture there first.");
        }
        Storage::deleteDirectory("media/{$picture->tenant_id}/{$picture->token}");
        $picture->delete();
        Audit::log('file.deleted', $picture->name);
    }

    private static function over(Picture $p, string $today): bool
    {
        return $p->rights_until !== null && $p->rights_until->toDateString() < $today;
    }

    private function today(): string
    {
        return now($this->context->tenant()->timezone)->toDateString();
    }
}
