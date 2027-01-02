<?php

namespace App\Http\Controllers\Tenant;

use App\Approvals\Approvals;
use App\Approvals\Proof;
use App\Catalog\Facts;
use App\Guard\Rules;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\SocialMessage;
use App\Studio\Comments;
use App\Studio\Ratings;
use Illuminate\Http\Request;

class ApprovalController extends Controller
{
    private const GROUPS = ['listings' => ['publish_product'], 'posts' => ['publish_channel', 'approve_content', 'pause_posts'], 'messages' => ['send_outreach', 'answer_social'], 'crm' => ['update_crm'], 'prices' => ['change_price'], 'ads' => ['change_ad', 'start_ad']];

    public function __construct(private Approvals $approvals) {}

    public function index(Request $request, Rules $rules)
    {
        $show = $request->validate(['show' => 'nullable|in:all,listings,posts,messages,prices,ads,crm,later,history'])['show'] ?? 'all';
        $later = fn ($q) => $q->where('status', 'pending')->where('later_until', '>', now());
        $open = Approval::open()->selectRaw('action_type, COUNT(*) as n')->groupBy('action_type')->toBase()->pluck('n', 'action_type');
        $sum = fn (array $types) => array_sum(array_map(fn ($t) => (int) ($open[$t] ?? 0), $types));
        $query = Approval::with(['contentItem' => fn ($q) => $q->select('id', 'type', 'warnings', 'questions', 'agent_run_id', 'status', 'prompt_version')->withCount('comments'), 'requester:id,name', 'reviewer:id,name'])
            ->when($show === 'history', fn ($q) => $q->where('status', '!=', 'pending'), fn ($q) => $show === 'later' ? $later($q) : $q->open()->orderByDesc('risk')->when(isset(self::GROUPS[$show]), fn ($w) => $w->whereIn('action_type', self::GROUPS[$show])));

        $page = $query->latest('id')->simplePaginate(20);
        // What the person wrote stays in one place, where it is deleted again after some time.
        $asked = SocialMessage::whereIn('id', $page->getCollection()->where('action_type', 'answer_social')->pluck('payload.message_id'))->get(['id', 'text'])->pluck('text', 'id');

        return [
            'counts' => ['all' => (int) $open->sum(), 'later' => $later(Approval::query())->count(), 'high' => Approval::open()->where('risk', '>', 2)->count()] + array_map($sum, self::GROUPS),
            'page' => $page->through(fn ($a) => $a->setAttribute('asked_text', $asked[$a->payload['message_id'] ?? 0] ?? null))->through(fn ($a) => $show === 'history' ? $a : $a->setAttribute('limit', $rules->note($a))->setAttribute('until', ($days = (int) config('growvia.approval_days')) ? $a->created_at->addDays($days) : null)),
        ];
    }

    public function decide(Request $request, Comments $comments, Approval $approval)
    {
        $data = $request->validate(['approve' => 'required|boolean', 'note' => 'nullable|string|max:1000', 'confirmed' => 'boolean']);
        if ($data['approve'] && ($data['confirmed'] ?? false) && $item = $approval->contentItem) {
            $item->update(['questions' => array_map(fn ($q) => ['answer' => $q['answer'] ?? 'yes'] + $q, $item->questions ?? [])]);
            Facts::learn($item);
        }

        $decided = $this->approvals->decide($approval, $data['approve'], $data['note'] ?? null);
        if (! $data['approve'] && ! empty($data['note']) && $item = $approval->contentItem) {
            $comments->add($item, $request->user(), $data['note']); // The writer sees the reason next to the text.
            if ($item->prompt_version) {
                Ratings::rate($item, $request->user(), false, [], $data['note']); // The AI does better next time.
            }
        }

        return $decided;
    }

    public function later(Approval $approval)
    {
        $this->approvals->later($approval);

        return $approval->refresh();
    }

    /** The reviewer is not sure: shows what the figures say, and asks the team what they do not. */
    public function proof(Request $request, Proof $proof, Approval $approval)
    {
        return $proof->collect($approval, $request->validate(['question' => 'nullable|string|max:500'])['question'] ?? null);
    }

    public function undo(Approval $approval)
    {
        return $this->approvals->undo($approval);
    }

    public function together(Request $request, string $bundle)
    {
        abort_unless(Approval::where('bundle', $bundle)->exists(), 404);

        return $this->approvals->together($bundle, $request->validate(['approve' => 'required|boolean'])['approve']);
    }

    public function all(Request $request)
    {
        return $this->approvals->decideAll($request->validate(['approve' => 'required|boolean'])['approve']);
    }

    public function retry(Approval $approval)
    {
        $this->approvals->retry($approval);

        return $approval->refresh();
    }
}
