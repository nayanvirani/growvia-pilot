<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminLog;
use App\Models\LegalText;
use App\Models\User;
use App\Platform\Legal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Publishing the terms of service and the privacy policy. */
class LegalController extends Controller
{
    /** The outline marks every open place with this. */
    private const OPEN = '[Write here';

    public function index()
    {
        $current = Legal::current();
        $agreed = DB::table('legal_acceptances')->whereIn('legal_text_id', $current)->groupBy('legal_text_id')->selectRaw('legal_text_id, COUNT(*) as n')->pluck('n', 'legal_text_id');
        $versions = LegalText::with('admin:id,name')->orderByDesc('id')->get(['id', 'kind', 'ask_again', 'admin_id', 'published_at'])->groupBy('kind');

        return ['people' => User::count()] + collect(Legal::KINDS)->mapWithKeys(fn ($kind) => [$kind => isset($current[$kind]) ? [
            'id' => $current[$kind], 'body' => LegalText::whereKey($current[$kind])->value('body'), 'agreed' => (int) ($agreed[$current[$kind]] ?? 0), 'versions' => $versions[$kind],
        ] : null])->all();
    }

    public function version(LegalText $text)
    {
        return $text;
    }

    public function publish(Request $request, string $kind)
    {
        $data = $request->validate(['body' => 'required|string|min:200|max:100000', 'ask_again' => 'required|boolean']);
        $body = trim(str_replace("\r\n", "\n", $data['body']));
        if (str_contains($body, self::OPEN)) {
            throw ValidationException::withMessages(['body' => 'Some places are still open. Look for “'.self::OPEN.'” and fill them in first.']);
        }
        $latest = LegalText::where('kind', $kind)->latest('id')->first();
        if ($latest?->body === $body) {
            throw ValidationException::withMessages(['body' => 'Nothing was changed.']);
        }
        // The first text always has to be agreed to.
        LegalText::create(['kind' => $kind, 'body' => $body, 'ask_again' => ! $latest || $data['ask_again'], 'admin_id' => $request->user('admin')->id, 'published_at' => now()]);
        AdminLog::record('legal.published', $kind === 'terms' ? 'Terms of service' : 'Privacy policy', ['ask_again' => ! $latest || $data['ask_again']]);

        return $this->index();
    }
}
