<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\MailAnnouncement;
use App\Models\AdminLog;
use App\Models\Announcement;
use App\Models\Plan;
use Illuminate\Http\Request;

/** News from super admins to workspaces. */
class AnnouncementController extends Controller
{
    public function index()
    {
        return [
            'page' => Announcement::withCount('readers')->latest('id')->paginate(20),
            'plans' => Plan::orderBy('sort')->get(['id', 'name']),
            'today' => now()->toDateString(),
        ];
    }

    /** How many it would reach, so nobody writes to everyone by mistake. */
    public function reach(Request $request)
    {
        $plans = $this->plans($request);

        return ['workspaces' => Announcement::audience($plans)->count(), 'people' => MailAnnouncement::people($plans)->count()];
    }

    public function save(Request $request, ?Announcement $announcement = null)
    {
        $new = ! $announcement?->exists;
        $data = $request->validate([
            'title' => 'required|string|max:120', 'body' => 'required|string|max:3000', 'tone' => 'required|in:info,wait', 'ends_on' => 'required|date|after_or_equal:today|before:+1 year',
            'link' => ['nullable', 'string', 'max:500', 'regex:#^(/(?![/\\\\])|https://)\S*$#'], ...($new ? ['email' => 'required|boolean'] : []),
        ], ['link.regex' => 'Use a page of the app, like /products, or an address that starts with https://.']);
        if ($new) {
            // Who gets it cannot change later: some have already read it.
            $announcement = Announcement::create($data + ['plan_ids' => $this->plans($request), 'admin_id' => $request->user('admin')->id]);
            if ($data['email']) {
                MailAnnouncement::dispatch($announcement->id);
            }
        } else {
            abort_if($announcement->withdrawn_at, 409, 'This message was taken down. Write a new one.');
            $announcement->update($data);
        }
        AdminLog::record($new ? 'announcement.sent' : 'announcement.changed', $announcement->title);

        return response()->json($announcement, $new ? 201 : 200);
    }

    public function withdraw(Announcement $announcement)
    {
        if (Announcement::whereKey($announcement->id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()])) {
            AdminLog::record('announcement.taken_down', $announcement->title);
        }

        return response()->noContent();
    }

    /** @return ?list<int> null for everyone */
    private function plans(Request $request): ?array
    {
        $ids = $request->validate(['plan_ids' => 'nullable|array|max:50', 'plan_ids.*' => 'integer|exists:plans,id'])['plan_ids'] ?? [];

        return $ids ? array_values(array_unique(array_map('intval', $ids))) : null;
    }
}
