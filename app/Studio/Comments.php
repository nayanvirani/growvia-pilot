<?php

namespace App\Studio;

use App\Models\ContentComment;
use App\Models\ContentItem;
use App\Models\User;
use App\Notifications\TextCommented;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;

/** Remarks of the team on one text. They stay inside the workspace and are never published. */
class Comments
{
    public function __construct(private TenantContext $context) {}

    public function add(ContentItem $item, User $from, string $text): void
    {
        $others = ContentComment::where('content_item_id', $item->id)->whereNotNull('user_id')->distinct()->pluck('user_id');
        ContentComment::create(['content_item_id' => $item->id, 'user_id' => $from->id, 'text' => $text]);

        // Whoever wrote the text or joined the talk, as long as they are still in the team. For the agent's texts: owners and admins.
        $tenant = $this->context->tenant();
        $people = $tenant->users()->whereIn('users.id', $others->push($item->created_by)->filter()->unique())->where('users.id', '!=', $from->id)->get();
        if ($people->isEmpty()) {
            $people = $tenant->managers()->where('users.id', '!=', $from->id)->get();
        }
        rescue(fn () => Notification::send($people, (new TextCommented($tenant->name, $from->name, $item->title, $text, $item->id))->brandedFor($tenant)));
    }

    public static function of(ContentItem $item): array
    {
        return ContentComment::with('user:id,name')->where('content_item_id', $item->id)->latest('id')->limit(100)->get()
            ->map(fn ($c) => $c->only(['id', 'text', 'user_id', 'created_at']) + ['by' => $c->user?->name])->reverse()->values()->all();
    }
}
