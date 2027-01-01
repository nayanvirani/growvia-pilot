<?php

namespace App\Contacts;

use App\Channels\Channel;
use App\Channels\SendsToGroups;
use App\Guard\Rules;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\GroupMail;
use App\Models\GroupMailPerson;
use App\Models\Order;
use App\Stores\ConnectorException;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Sends an approved e-mail to a group of customers who agreed, and looks later whether it helped. */
class GroupMails
{
    /** From this size on, one in ten gets no e-mail, so the others can be compared with them. */
    private const COMPARE_FROM = 50;

    public function __construct(private TenantContext $context, private Returning $returning, private Rules $rules) {}

    /** @param array{content_item_id?: ?int, group: string, title: string, target: string} $post */
    public function send(Channel&SendsToGroups $channel, ChannelAccount $account, array $post, ?array $buyers = null): ?string
    {
        $automatic = $buyers !== null;
        $people = $this->allowed($buyers ?? $this->returning->members($post['group']), $post, $automatic);
        if (! $people) {
            throw new UserError('Nobody in this group can get an e-mail right now. They did not agree, or they got enough e-mails this week.');
        }
        // The same person always falls on the same side for one kind of automatic e-mail.
        $salt = $automatic ? $post['group'] : 'mail'.($post['content_item_id'] ?? $post['title']);
        $compare = $automatic || count($people) >= self::COMPARE_FROM;
        $held = fn (Contact $c) => $compare && hexdec(substr(md5($salt.$c->buyer), 0, 6)) % 10 === 0;
        [$without, $with] = [array_filter($people, $held), array_values(array_filter($people, fn ($c) => ! $held($c)))];
        // Written down first. If the answer gets lost, nobody gets the same e-mail twice.
        $mail = $this->note($post, $automatic, $with, $without);
        if (! $with) {
            return null;
        }
        try {
            foreach (array_chunk($with, 500) as $part) {
                $channel->addMembers($account, $post['target'], $part);
            }
            $segment = $channel->group($account, $post['target'], mb_substr($post['title'], 0, 60).' '.now()->format('Y-m-d H:i'), $with);
        } catch (\Throwable $e) {
            $mail->delete(); // Nothing went out yet.
            throw $e;
        }
        try {
            $url = $channel->publish($account, ['segment' => $segment] + $post);
        } catch (ConnectorException $e) {
            if ($e->type !== 'retryable') {
                $mail->delete();
            }
            throw $e;
        }
        $mail->update(['url' => $url]);

        return $url;
    }

    /** How many of a group would get it now. */
    public function count(string $group): int
    {
        return count($this->allowed($this->returning->members($group), [], false));
    }

    /** @return list<Contact> Agreed, and not over the limit of e-mails a week */
    private function allowed(array $buyers, array $post, bool $automatic): array
    {
        $people = [];
        $most = $this->rules->emailsAWeek();
        foreach (array_chunk($buyers, 1000) as $part) {
            $busy = GroupMailPerson::whereIn('buyer', $part)->where('held', false)->where('created_at', '>', now()->subDays(7))->groupBy('buyer')->havingRaw('COUNT(*) >= ?', [$most])->pluck('buyer');
            $had = GroupMailPerson::whereIn('buyer', $part)->whereIn('group_mail_id', $automatic
                ? GroupMail::where('automatic', true)->where('kind', $post['group'])->where('created_at', '>', now()->subDays($post['group'] === 'basket' ? 30 : 180))->select('id')
                : GroupMail::where('content_item_id', $post['content_item_id'] ?? 0)->select('id'))->pluck('buyer');
            array_push($people, ...Contact::whereIn('buyer', array_diff($part, $busy->all(), $had->all()))->where('status', 'subscribed')->get()->all());
        }

        return $people;
    }

    private function note(array $post, bool $automatic, array $with, array $without): GroupMail
    {
        return DB::transaction(function () use ($post, $automatic, $with, $without) {
            $mail = GroupMail::create(['content_item_id' => $post['content_item_id'] ?? null, 'kind' => $post['group'], 'automatic' => $automatic, 'title' => mb_substr($post['title'], 0, 250)]);
            $row = fn (Contact $c, bool $held) => ['tenant_id' => $this->context->id(), 'group_mail_id' => $mail->id, 'buyer' => $c->buyer, 'held' => $held, 'created_at' => now()];
            foreach (array_chunk([...array_map(fn ($c) => $row($c, false), $with), ...array_map(fn ($c) => $row($c, true), $without)], 500) as $part) {
                GroupMailPerson::insert($part);
            }

            return $mail;
        });
    }

    /**
     * Automatic e-mails are added up by kind, others stand alone. The share is only shown with enough people
     * on both sides, because with fewer it is mostly chance.
     */
    public function results(): array
    {
        $rows = [];
        $mails = GroupMail::latest('id')->limit(300)->get(['id', 'kind', 'automatic', 'title', 'url', 'created_at']);
        foreach ($mails->groupBy(fn ($m) => $m->automatic ? "auto:{$m->kind}" : "one:{$m->id}")->take(20) as $group) {
            $bought = Order::whereColumn('orders.buyer', 'group_mail_people.buyer')->whereColumn('orders.tenant_id', 'group_mail_people.tenant_id')->whereNotIn('orders.status', Order::LOST)->whereColumn('orders.placed_at', '>', 'group_mail_people.created_at')
                ->where('orders.placed_at', '<=', now()); // Counted from the e-mail until today, the same for both sides.
            $sides = GroupMailPerson::whereIn('group_mail_id', $group->pluck('id'))->selectRaw('held, COUNT(*) as n')->groupBy('held')->toBase()->pluck('n', 'held');
            $again = GroupMailPerson::whereIn('group_mail_id', $group->pluck('id'))->whereExists($bought->toBase())->selectRaw('held, COUNT(*) as n')->groupBy('held')->toBase()->pluck('n', 'held');
            [$got, $none] = [(int) ($sides[0] ?? 0), (int) ($sides[1] ?? 0)];
            $share = fn (int $held, int $n) => round(100 * ($again[$held] ?? 0) / max(1, $n), 1);
            $enough = $got >= 30 && $none >= 30;
            $newest = $group->first();
            $rows[] = ['id' => $newest->id, 'kind' => $newest->kind, 'automatic' => $newest->automatic, 'title' => $newest->title, 'url' => $newest->url, 'sent_at' => $newest->created_at, 'got' => $got, 'none' => $none, 'orders' => (int) ($again[0] ?? 0), 'got_share' => $enough ? $share(0, $got) : null, 'none_share' => $enough ? $share(1, $none) : null];
        }

        return $rows;
    }
}
