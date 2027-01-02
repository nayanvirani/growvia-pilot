<?php

namespace App\Console\Commands;

use App\Channels\Social;
use App\Models\AgentRun;
use App\Models\AiUsage;
use App\Models\Alert;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Enquiry;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Task;
use App\Studio\Videos;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Deletes data that is older than a super admin decided to keep it. Runs every night. 0 months means keep. */
class Clean extends Command
{
    protected $signature = 'growvia:clean';

    protected $description = 'Delete old data by the rules under Settings, Data and privacy';

    public function handle(): int
    {
        DB::table('webhook_events')->where('created_at', '<', now()->subDays(14))->delete();
        DB::table('sync_runs')->where('created_at', '<', now()->subDays(60))->delete();
        DB::table('provider_events')->where('created_at', '<', now()->subDays(90))->delete();
        DB::table('app_errors')->where('last_at', '<', now()->subDays(90))->delete();
        DB::table('provider_checks')->where('created_at', '<', now()->subDays(180))->delete();
        DB::table('provider_usage')->where('day', '<', now()->subMonths(13)->toDateString())->delete();

        DB::table('baskets')->where('left_at', '<', now()->subDays(30))->delete();
        DB::table('group_mail_people')->where('created_at', '<', now()->subMonths(13))->delete();

        // The result is saved with the test, so its visitors are no longer needed.
        $over = DB::table('split_tests')->where('ended_at', '<', now()->subDays(30))->select('id');
        DB::table('split_visitors')->whereIn('split_test_id', $over)->delete();

        DB::table('social_messages')->where('received_at', '<', now()->subDays(Social::KEEP))->delete();

        Videos::clean();

        $done = [];
        foreach (['leads', 'contacts', 'orders', 'activity', 'ai'] as $kind) {
            $months = (int) config("growvia.retention.{$kind}");
            if ($months > 0) {
                $done[$kind] = $this->{$kind}(now()->subMonthsNoOverflow($months));
            }
        }
        $this->info($done ? collect($done)->map(fn ($n, $k) => "{$k}: {$n}")->implode(', ') : 'Nothing is set to be deleted.');

        return self::SUCCESS;
    }

    /** Only companies nobody works with. The do-not-contact list always stays. */
    private function leads($before): int
    {
        // An enquiry that became a company goes together with that company.
        $asked = $this->each(Enquiry::acrossTenants()->whereNull('lead_id')->where('updated_at', '<', $before), fn ($ids) => Enquiry::acrossTenants()->whereIn('id', $ids)->delete());

        return $asked + $this->each(Lead::acrossTenants()->whereIn('status', ['new', 'lost'])->where('updated_at', '<', $before), function (array $ids) {
            $items = ContentItem::acrossTenants()->whereIn('lead_id', $ids)->pluck('id');
            Approval::acrossTenants()->whereIn('content_item_id', $items)->delete();
            ContentItem::acrossTenants()->whereIn('id', $items)->delete();
            Task::acrossTenants()->whereIn('link', array_map(fn ($id) => "/leads/{$id}", $ids))->delete();
            Enquiry::acrossTenants()->whereIn('lead_id', $ids)->delete();
            Lead::acrossTenants()->whereIn('id', $ids)->delete();
        });
    }

    /** Of people who said no, only the address stays, so a later import cannot sign them up again. */
    private function contacts($before): int
    {
        Contact::acrossTenants()->where('status', 'unsubscribed')->where('updated_at', '<', $before)->where(fn ($q) => $q->whereNotNull('name')->orWhereNotNull('country'))->toBase()->update(['name' => null, 'country' => null]);

        return $this->each(Contact::acrossTenants()->where('status', '!=', 'unsubscribed')->where('updated_at', '<', $before), fn ($ids) => Contact::acrossTenants()->whereIn('id', $ids)->delete());
    }

    private function orders($before): int
    {
        return $this->each(Order::acrossTenants()->where('placed_at', '<', $before), fn ($ids) => Order::acrossTenants()->whereIn('id', $ids)->delete());
    }

    private function activity($before): int
    {
        return $this->each(AuditLog::acrossTenants()->where('created_at', '<', $before), fn ($ids) => AuditLog::acrossTenants()->whereIn('id', $ids)->delete())
            + $this->each(Alert::acrossTenants()->where('created_at', '<', $before), fn ($ids) => Alert::acrossTenants()->whereIn('id', $ids)->delete());
    }

    private function ai($before): int
    {
        // Credits are counted by calendar month, so this month's records always stay.
        $before = $before->min(now()->startOfMonth());

        return $this->each(AiUsage::acrossTenants()->where('created_at', '<', $before), fn ($ids) => AiUsage::acrossTenants()->whereIn('id', $ids)->delete())
            + $this->each(AgentRun::acrossTenants()->whereNotNull('finished_at')->where('finished_at', '<', $before), fn ($ids) => AgentRun::acrossTenants()->whereIn('id', $ids)->delete());
    }

    /** In small parts, so big tables are never locked for long. */
    private function each(Builder $query, callable $delete): int
    {
        $n = 0;
        while ($ids = (clone $query)->limit(500)->pluck('id')->all()) {
            $delete($ids);
            $n += count($ids);
        }

        return $n;
    }
}
