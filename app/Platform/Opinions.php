<?php

namespace App\Platform;

use App\Models\Feedback;
use App\Models\Tenant;
use App\Models\User;

/** What customers think of the app: asked after two weeks, then at most every three months. */
class Opinions
{
    public const PAY = ['yes', 'unsure', 'no'];

    private const FIRST_DAYS = 14;

    private const AGAIN_DAYS = 90;

    /** Client workspaces deal with their agency, not with the platform. */
    public static function due(Tenant $tenant, User $user): bool
    {
        return config('growvia.feedback_ask') && $tenant->parent_id === null && $tenant->onboarded_at?->lte(now()->subDays(self::FIRST_DAYS))
            && ($user->feedback_at === null || $user->feedback_at->lte(now()->subDays(self::AGAIN_DAYS)));
    }

    /** Counts over everybody's newest answer, so one busy person does not count twice. */
    public static function overview(int $days): array
    {
        $newest = Feedback::acrossTenants()->where('created_at', '>=', now()->subDays($days))->groupBy('tenant_id', 'user_id')->selectRaw('MAX(id)');
        $rows = Feedback::acrossTenants()->whereIn('id', $newest)->toBase()->get(['score', 'hours_saved', 'would_pay']);
        $hours = $rows->pluck('hours_saved')->filter(fn ($h) => $h !== null);

        return [
            'answers' => $rows->count(), 'average' => $rows->isEmpty() ? null : round($rows->avg('score'), 1),
            'scores' => array_map(fn ($n) => $rows->where('score', $n)->count(), [5, 4, 3, 2, 1]),
            'hours' => $hours->isEmpty() ? null : (float) $hours->median(), 'hours_known' => $hours->count(),
            'pay' => array_combine(self::PAY, array_map(fn ($p) => $rows->where('would_pay', $p)->count(), self::PAY)),
            'page' => Feedback::acrossTenants()->with('tenant:id,name', 'user:id,name,email')->where('created_at', '>=', now()->subDays($days))->latest('id')->paginate(20),
        ];
    }
}
