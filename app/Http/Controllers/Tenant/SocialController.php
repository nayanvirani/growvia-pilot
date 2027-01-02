<?php

namespace App\Http\Controllers\Tenant;

use App\Channels\Social;
use App\Growth\PostTimes;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\SocialMessage;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Comments and messages of people, and how published posts did. */
class SocialController extends Controller
{
    public function __construct(private Social $social) {}

    public function index(Request $request)
    {
        $show = $request->validate(['show' => 'nullable|in:open,asked,answered,hidden'])['show'] ?? 'open';
        $account = ChannelAccount::where('provider', 'meta')->orderByDesc('synced_at')->first(['status', 'synced_at', 'scopes']);

        return [
            'ready' => (bool) config('growvia.meta.inbox'), 'connected' => $account?->status === 'connected', 'allowed' => array_any($account->scopes ?? [], fn ($s) => $s === 'pages_read_user_content'), 'read_at' => $account?->synced_at,
            'counts' => SocialMessage::groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status'),
            'page' => SocialMessage::with('account:id,options')->where('status', $show)->latest('received_at')->latest('id')->paginate(20)->through($this->row(...)),
        ];
    }

    private function row(SocialMessage $m): array
    {
        return $m->only(['id', 'network', 'kind', 'text', 'post', 'url', 'status', 'answer', 'content_item_id', 'received_at', 'answered_at']) + ['until' => Social::until($m), 'place' => array_find($m->account->options['publish'] ?? [], fn ($p) => $p['id'] === $m->target)['name'] ?? null];
    }

    public function answer(SocialMessage $message)
    {
        return $this->row($this->social->draft($message));
    }

    public function send(Request $request, SocialMessage $message)
    {
        return $this->row($this->social->send($message, trim($request->validate(['text' => 'required|string|max:1000'])['text']), $request->user()->id));
    }

    public function update(Request $request, SocialMessage $message)
    {
        $status = $request->validate(['status' => ['required', Rule::in(['open', 'answered', 'hidden'])]])['status'];
        if ($message->status === 'asked') {
            throw new UserError('An answer is waiting for approval. Decide that one first.');
        }
        $message->update(['status' => $status, 'answered_at' => $status === 'answered' ? now() : null]);

        return $this->row($message);
    }

    public function posts(TenantContext $context)
    {
        $list = fn () => ContentItem::where('status', 'published')->whereNotNull('results');
        $month = $list()->where('published_at', '>=', now()->subDays(30))->get(['results'])->pluck('results');

        return [
            'times' => PostTimes::best($context->tenant()),
            'total' => ['posts' => $month->count(), 'likes' => $month->sum('likes'), 'comments' => $month->sum('comments'), 'reach' => $month->whereNotNull('reach')->isEmpty() ? null : $month->sum('reach')],
            'page' => $list()->latest('published_at')->latest('id')->paginate(25, ['id', 'title', 'published_at', 'external_url', 'destination', 'results'])->through(fn ($i) => $i->only(['id', 'title', 'published_at', 'external_url', 'results']) + ['place' => $i->destination['target_name'] ?? null]),
        ];
    }
}
