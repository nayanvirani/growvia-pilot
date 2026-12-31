<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminLog;
use App\Models\SupportRequest;
use App\Models\Tenant;
use App\Platform\Support;
use Illuminate\Http\Request;

/** What workspaces ask for. */
class RequestController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->validate(['status' => 'nullable|in:open,done'])['status'] ?? 'open';
        $page = SupportRequest::acrossTenants()->with('plan:id,name', 'user:id,name,email')->where('status', $status)->when($status === 'open', fn ($q) => $q->oldest('id'), fn ($q) => $q->latest('answered_at')->latest('id'))->paginate(20);
        $names = Tenant::whereIn('id', $page->pluck('tenant_id'))->pluck('name', 'id');

        return $page->through(fn ($r) => $r->toArray() + ['workspace' => $names[$r->tenant_id]]);
    }

    public function answer(Request $request, int $id, Support $support)
    {
        $answer = $request->validate(['answer' => 'required|string|max:3000'])['answer'];
        $tenant = Tenant::findOrFail(SupportRequest::acrossTenants()->findOrFail($id)->tenant_id);
        abort_unless($support->answer($tenant, $id, $request->user('admin'), $answer), 409, 'This request was already answered.');
        AdminLog::record('support.answered', $tenant->name, ['workspace_id' => $tenant->id, 'request' => $id]);

        return response()->noContent();
    }
}
