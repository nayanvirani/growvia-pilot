<?php

namespace App\Http\Controllers\Tenant;

use App\Growth\Knowledge;
use App\Growth\Meetings;
use App\Http\Controllers\Controller;
use App\Models\Meeting;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MeetingController extends Controller
{
    public function __construct(private Meetings $meetings, private TenantContext $context) {}

    public function index()
    {
        return ['meetings' => Meeting::latest('held_on')->latest('id')->limit(50)->get(), 'team' => $this->context->tenant()->users()->orderBy('name')->get(['users.id', 'users.name'])->map->only(['id', 'name']), 'today' => now($this->context->tenant()->timezone)->toDateString()];
    }

    public function read(Request $request)
    {
        $d = $request->validate([
            'name' => 'required|string|max:150', 'held_on' => 'required|date_format:Y-m-d|after:2000-01-01|before:+1 year', 'text' => 'required_without:file|nullable|string|max:60000', 'file' => 'nullable|file|max:5120|extensions:txt,md,docx', 'agreed' => 'accepted',
        ], ['agreed.accepted' => 'Confirm that everybody in the meeting agreed.', 'text.required_without' => 'Paste your notes or choose a file.']);

        return response()->json($this->meetings->read($request->hasFile('file') ? Knowledge::text($request->file('file')) : $d['text'], $d['name'], $d['held_on'], $request->user()->id), 201);
    }

    public function answer(Request $request, Meeting $meeting, int $line)
    {
        $d = $request->validate(['answer' => 'required|in:yes,no,task', 'text' => 'nullable|string|max:250', 'due' => 'nullable|date_format:Y-m-d', 'user_id' => ['nullable', 'integer', Rule::exists('tenant_user', 'user_id')->where('tenant_id', $this->context->id())]]);

        return $this->meetings->answer($meeting, $line, $d['answer'], $d, $request->user());
    }

    public function forget(Meeting $meeting)
    {
        $meeting->delete();
        Audit::log('meeting.deleted', $meeting->name);

        return response()->noContent();
    }
}
