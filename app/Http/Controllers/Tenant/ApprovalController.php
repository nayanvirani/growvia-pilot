<?php

namespace App\Http\Controllers\Tenant;

use App\Approvals\Approvals;
use App\Catalog\Facts;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Studio\Comments;
use App\Studio\Ratings;
use Illuminate\Http\Request;

class ApprovalController extends Controller
{
    private const GROUPS = ['listings' => ['publish_product'], 'posts' => ['publish_channel', 'approve_content'], 'messages' => ['send_outreach']];

    public function __construct(private Approvals $approvals) {}

    public function index(Request $request)
    {
        $show = $request->validate(['show' => 'nullable|in:all,listings,posts,messages,history'])['show'] ?? 'all';
        $open = Approval::where('status', 'pending')->selectRaw('action_type, COUNT(*) as n')->groupBy('action_type')->toBase()->pluck('n', 'action_type');
        $sum = fn (array $types) => array_sum(array_map(fn ($t) => (int) ($open[$t] ?? 0), $types));
        $query = Approval::with(['contentItem' => fn ($q) => $q->select('id', 'type', 'warnings', 'questions', 'agent_run_id', 'status')->withCount('comments'), 'requester:id,name', 'reviewer:id,name'])
            ->when($show === 'history', fn ($q) => $q->where('status', '!=', 'pending'), fn ($q) => $q->where('status', 'pending')->when(isset(self::GROUPS[$show]), fn ($w) => $w->whereIn('action_type', self::GROUPS[$show])));

        return ['counts' => ['all' => (int) $open->sum()] + array_map($sum, self::GROUPS), 'page' => $query->latest('id')->simplePaginate(20)];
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

    public function undo(Approval $approval)
    {
        return $this->approvals->undo($approval);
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
