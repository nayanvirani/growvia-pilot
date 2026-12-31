<?php

namespace App\Platform;

use App\Models\LegalText;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The terms of service and the privacy policy, and who agreed to which version. */
class Legal
{
    public const KINDS = ['terms', 'privacy'];

    /** @return array<string, int> kind => the version that applies now. Texts that were never published are left out. */
    public static function current(): array
    {
        return LegalText::groupBy('kind')->selectRaw('kind, MAX(id) as id')->toBase()->pluck('id', 'kind')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<string, int> What this person still has to agree to: kind => version */
    public static function missing(User $user): array
    {
        $asked = LegalText::where('ask_again', true)->groupBy('kind')->selectRaw('kind, MAX(id) as id')->toBase()->pluck('id', 'kind');
        if ($asked->isEmpty()) {
            return [];
        }
        $agreed = DB::table('legal_acceptances as a')->join('legal_texts as t', 't.id', '=', 'a.legal_text_id')->where('a.user_id', $user->id)->groupBy('t.kind')->selectRaw('t.kind, MAX(t.id) as id')->pluck('id', 'kind');

        return array_intersect_key(self::current(), $asked->filter(fn ($id, $kind) => ($agreed[$kind] ?? 0) < $id)->all());
    }

    /**
     * @param  array<string, int>  $versions  What has to be agreed to
     * @param  list<int>  $seen  The versions that were on the screen
     */
    public static function check(array $versions, array $seen): void
    {
        if (array_diff($versions, $seen)) {
            throw ValidationException::withMessages(['agree' => $seen ? 'The text was changed a moment ago. Load the page again and read it once more.' : 'You need to agree to this to continue.']);
        }
    }

    /** @param array<string, int> $versions */
    public static function agree(User $user, array $versions): void
    {
        DB::table('legal_acceptances')->insertOrIgnore(array_map(fn ($id) => ['user_id' => $user->id, 'legal_text_id' => $id, 'accepted_at' => now()], array_values($versions)));
    }
}
