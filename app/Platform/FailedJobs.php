<?php

namespace App\Platform;

use App\Jobs;
use App\Models\Tenant;
use App\Notifications\Message;
use App\Notifications\ResetPassword;
use App\Support\UserError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Background jobs that gave up. Only those that cannot do something twice may be run again from here. */
class FailedJobs
{
    /** An e-mail older than this would confuse more than it helps. */
    private const MAIL_DAYS = 3;

    /** class => [what it does, may it run again, what happens otherwise] */
    private const JOBS = [
        Jobs\ProcessWebhook::class => ['Take over a change from a shop', true, null],
        Jobs\SyncChannel::class => ['Read results of a marketing account', true, null],
        Jobs\SendContacts::class => ['Send customers to Mailchimp', true, null],
        Jobs\SyncStore::class => ['Update a shop', false, 'The next hourly update tries again by itself.'],
        Jobs\RunAgent::class => ['Work of the AI agent', false, 'An agent that stopped is started again by itself after 10 minutes.'],
        Jobs\RunWorkflow::class => ['Run an automation', false, 'The workspace can try it again under Automations, Runs.'],
        Jobs\ExecuteApproval::class => ['Do an approved change', false, 'It may already have reached the shop or channel. Ask the workspace to look there first.'],
        Jobs\RepeatResearch::class => ['Repeat a research question', false, 'The workspace can ask it again on the research page.'],
        Jobs\SendWeeklyReport::class => ['Write a weekly report', false, 'The next report comes on Monday.'],
        Jobs\MailAnnouncement::class => ['Send an announcement by e-mail', false, 'Some people may already have it. Nobody should get it twice.'],
        Jobs\CheckAiQuality::class => ['Check the quality of an AI provider', false, 'Start the check again on the page of the provider.'],
    ];

    public function page()
    {
        $page = DB::table('failed_jobs')->orderByDesc('id')->simplePaginate(30);
        $jobs = array_map(fn ($row) => $this->read($row), $page->items());
        $names = Tenant::whereIn('id', array_filter(array_column($jobs, 'tenant_id')))->pluck('name', 'id');

        return $page->setCollection(collect($jobs)->map(fn ($j) => $j + ['workspace' => $names[$j['tenant_id']] ?? null]));
    }

    private function read(object $row): array
    {
        $payload = json_decode($row->payload, true) ?: [];
        $class = (string) ($payload['displayName'] ?? '');
        $at = Carbon::parse($row->failed_at);
        if (is_subclass_of($class, Message::class)) {
            $what = 'Send an e-mail: '.mb_strtolower(Str::headline(class_basename($class)));
            [$again, $why] = match (true) {
                $class === ResetPassword::class => [false, 'The link in it no longer works. The person can ask for a new one.'],
                $at->lt(now()->subDays(self::MAIL_DAYS)) => [false, 'It is too old to be useful now.'],
                default => [true, null],
            };
        } else {
            [$what, $again, $why] = self::JOBS[$class] ?? [Str::headline(class_basename($class)) ?: 'Unknown job', false, 'This kind of job cannot be run again from here.'];
        }
        // Read as text: opening the job itself would load records that may be gone.
        preg_match('/s:8:"tenantId";i:(\d+);/', (string) ($payload['data']['command'] ?? ''), $m);

        return ['id' => $row->id, 'uuid' => $row->uuid, 'what' => $what, 'again' => $again, 'why' => $why, 'tenant_id' => isset($m[1]) ? (int) $m[1] : null, 'failed_at' => $at->toIso8601String(), 'error' => ErrorLog::clean(strtok((string) $row->exception, "\n") ?: '')];
    }

    /** One job, or every job that may run again. Returns how many were put back in line. */
    public function again(?int $id): int
    {
        $n = 0;
        foreach (DB::table('failed_jobs')->when($id, fn ($q) => $q->where('id', $id))->orderBy('id')->limit(500)->get() as $row) {
            $job = $this->read($row);
            if (! $job['again']) {
                if ($id) {
                    throw new UserError($job['why']);
                }

                continue;
            }
            try {
                Artisan::call('queue:retry', ['id' => [$row->uuid]]);
                $n++;
            } catch (Throwable $e) {
                if ($id) {
                    throw new UserError('What this job was about has been deleted. Remove it from the list.');
                }
            }
        }

        return $n;
    }

    public function remove(?int $id): int
    {
        return DB::table('failed_jobs')->when($id, fn ($q) => $q->where('id', $id))->delete();
    }
}
