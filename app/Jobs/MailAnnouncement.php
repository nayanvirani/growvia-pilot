<?php

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\User;
use App\Notifications\News;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/** One e-mail for each owner and admin, also when they run several workspaces. Never repeated, so nobody gets it twice. */
class MailAnnouncement implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        // Claimed first: a second copy of this job finds nothing to do.
        if (! Announcement::whereKey($this->id)->whereNull('emailed')->whereNull('withdrawn_at')->update(['emailed' => 0])) {
            return;
        }
        $news = Announcement::findOrFail($this->id);
        self::people($news->plan_ids)->chunkById(500, function ($people) use ($news) {
            Notification::send($people, new News($news));
            $news->increment('emailed', $people->count());
        });
    }

    public static function people(?array $planIds)
    {
        $tenants = Announcement::audience($planIds)->select('id');

        return User::whereNotNull('email_verified_at')->whereHas('tenants', fn ($q) => $q->whereIn('tenants.id', $tenants)->whereIn('tenant_user.role', ['owner', 'admin']));
    }
}
