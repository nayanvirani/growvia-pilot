<?php

namespace App\Leads;

use App\Guard\Rules;
use App\Mail\Imap;
use App\Mail\Letter;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\LeadMail;
use App\Models\Suppression;
use App\Models\Task;
use App\Platform\Providers;
use App\Platform\Trouble;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\SafeHttp;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The own mailbox of a workspace. Messages to companies go out from it, one by one and only after a person approved
 * them, and answers to them are found. Other e-mails are never opened or kept, and no e-mail is given to an AI.
 */
class Mailbox
{
    public const PROVIDER = 'mailbox';

    public const EVERY_MINUTES = 15;

    public const MOST_A_DAY = 50;

    /** Minutes between two messages, so that a mailbox is not taken for a mass mailer. */
    private const APART = 2;

    /** Days in which an answer is looked for. */
    private const LISTEN = 120;

    private const AT_ONCE = 300;

    private const PAGE = '/connect/mailbox';

    /** @var (Closure(array): TransportInterface)|null Replaceable in tests. */
    public static ?Closure $sender = null;

    /** @var (Closure(array): Imap)|null Replaceable in tests. */
    public static ?Closure $reader = null;

    public function __construct(private TenantContext $context, private Leads $leads, private Rules $rules) {}

    public static function account(): ?ChannelAccount
    {
        return Providers::ready(self::PROVIDER) ? ChannelAccount::where('provider', self::PROVIDER)->where('status', 'connected')->first() : null;
    }

    /** @param array{address: string, user: string, password: string, smtp: string, port: int, imap: string, name: string, signature: string, a_day: int} $d */
    public function connect(array $d): ChannelAccount
    {
        $d['address'] = mb_strtolower($d['address']);
        $keys = array_intersect_key($d, array_flip(['user', 'password', 'smtp', 'port', 'imap']));
        $there = $this->look($keys)->inbox(); // Both sides are tried before anything is saved.
        try {
            $smtp = $this->smtp($keys);
            $smtp instanceof EsmtpTransport && $smtp->start();
            $smtp instanceof EsmtpTransport && $smtp->stop();
        } catch (TransportExceptionInterface $e) {
            throw new UserError(self::refused($e) ? 'Receiving works, but the server for sending does not accept this user name or password.' : "Receiving works, but the server for sending ({$keys['smtp']}) did not answer on port {$keys['port']}. Try the other port.");
        }
        $account = DB::transaction(function () use ($d, $keys, $there) {
            ChannelAccount::where('provider', self::PROVIDER)->where('external_id', '!=', $d['address'])->delete();

            return ChannelAccount::updateOrCreate(['provider' => self::PROVIDER, 'external_id' => $d['address']], ['name' => $d['address'], 'credentials' => $keys, 'status' => 'connected', 'last_error' => null, 'synced_at' => now(),
                'selected' => ['name' => $d['name'], 'signature' => $d['signature'], 'a_day' => $d['a_day'], 'smtp' => $d['smtp'], 'imap' => $d['imap'], 'port' => $d['port'], 'validity' => $there['validity'], 'uid' => $there['next']]] + Trouble::FINE);
        });
        Audit::log('channel.connected', $d['address'], ['provider' => self::PROVIDER]);

        return $account;
    }

    /** The name, the signature and the limit can change without the password. */
    public function change(array $d): ChannelAccount
    {
        $account = ChannelAccount::where('provider', self::PROVIDER)->firstOrFail();
        $account->update(['selected' => $d + $account->selected]);

        return $account;
    }

    /** The address a company gave for messages, when it is one for e-mail. */
    public static function addressOf(Lead $lead): ?string
    {
        return Letter::address(str_ireplace('mailto:', ' ', (string) $lead->contact_channel));
    }

    /** What a reviewer agrees to. Null when somebody has to send the message by hand. @return array{from: string, name: string, to: string, text: string}|null */
    public function plan(Lead $lead, string $body): ?array
    {
        $account = self::account();
        $to = self::addressOf($lead);

        return $account && $to ? ['from' => $account->external_id, 'name' => $account->selected['name'], 'to' => $to, 'text' => rtrim($body)."\n\n-- \n".$account->selected['signature']] : null;
    }

    /** Puts an approved message in line. False when the mailbox or the address is no longer the one that was approved. */
    public function lineUp(Lead $lead, ?ContentItem $item, string $subject, array $plan): bool
    {
        $account = self::account();
        if ($account?->external_id !== $plan['from'] || self::addressOf($lead) !== $plan['to']) {
            return false;
        }
        Cache::lock("mailbox:{$account->tenant_id}", 20)->block(15, function () use ($account, $lead, $item, $subject, $plan) {
            if (LeadMail::where('address', $plan['to'])->whereIn('status', ['waiting', 'sending', ...LeadMail::OUT])->where('send_at', '>', now()->subDay())->exists()) {
                throw new UserError('A message to this address went out less than a day ago, or is on its way. Wait a little before you write again.');
            }
            LeadMail::create([
                'lead_id' => $lead->id, 'content_item_id' => $item?->id, 'message_id' => Str::lower(Str::random(40)).'@'.Str::after($plan['from'], '@'), 'address' => $plan['to'], 'sender' => $plan['from'],
                'name' => $plan['name'], 'subject' => mb_substr(trim(preg_replace('/\s+/u', ' ', $subject)), 0, 250), 'body' => $plan['text'], 'send_at' => $this->slot((int) ($account->selected['a_day'] ?? 20)),
            ]);
        });

        return true;
    }

    /** The first free moment: after the one before, outside the quiet hours and inside the limit of a day. */
    private function slot(int $most): CarbonImmutable
    {
        $zone = $this->context->tenant()->timezone;
        $counts = fn () => LeadMail::whereIn('status', ['waiting', 'sending', ...LeadMail::OUT]);
        $last = $counts()->max('send_at');
        $at = CarbonImmutable::now($zone);
        if ($last) {
            $at = $at->max(CarbonImmutable::parse($last, 'UTC')->addMinutes(self::APART)->setTimezone($zone));
        }
        for ($i = 0; $i < 400; $i++) {
            $at = $this->rules->afterQuietHours($at);
            if ($counts()->where('send_at', '>=', $at->startOfDay()->utc())->where('send_at', '<', $at->startOfDay()->addDay()->utc())->count() < $most) {
                break;
            }
            $at = $at->startOfDay()->addDay()->setTime(9, 0);
        }

        return $at->utc();
    }

    /** Sends what is due. Each message is claimed first, so it can never go out twice. */
    public function sendDue(): void
    {
        // A worker that was stopped half way: nobody knows whether it went out, so it is not sent again.
        LeadMail::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(15))->get()->each(fn ($m) => $this->unsure($m));
        $known = ChannelAccount::where('provider', self::PROVIDER)->first();
        $account = self::account();
        foreach (LeadMail::with('lead')->where('status', 'waiting')->where('send_at', '<=', now())->oldest('send_at')->limit(5)->get() as $mail) {
            if ($this->rules->stopped() || ($known && ! $account && Providers::ready(self::PROVIDER))) {
                return; // It goes on when everything runs again, or when the mailbox is connected again.
            }
            if (($wait = $this->rules->afterQuietHours(CarbonImmutable::now($this->context->tenant()->timezone)))->isFuture()) {
                $mail->update(['send_at' => $wait->utc()]);
            } elseif ($why = $this->over($mail)) {
                $this->drop($mail, $why);
            } elseif ($account?->external_id !== $mail->sender) {
                $this->byHand($mail, 'The mailbox is no longer connected.');
            } elseif (! $this->send($account, $mail)) {
                return;
            }
        }
    }

    /** Why a message makes no sense any more. */
    private function over(LeadMail $mail): ?string
    {
        $lead = $mail->lead;

        return match (true) {
            $lead->status === 'suppressed' || Suppression::where('dedupe_key', $lead->dedupe_key)->exists() => 'This company is on your do-not-contact list.',
            in_array($lead->status, ['replied', 'opportunity', 'won', 'lost'], true) && $lead->stage_at?->gt($mail->created_at) => 'Something changed with this company after you approved the message.',
            default => null,
        };
    }

    /** @return bool Whether the next one may be tried */
    private function send(ChannelAccount $account, LeadMail $mail): bool
    {
        if (! LeadMail::whereKey($mail->id)->where('status', 'waiting')->update(['status' => 'sending', 'tries' => $mail->tries + 1, 'updated_at' => now()])) {
            return true;
        }
        $mail->refresh();
        try {
            $smtp = $this->smtp($account->credentials);
            $smtp instanceof EsmtpTransport && $smtp->start(); // A problem here means that nothing was sent.
        } catch (TransportExceptionInterface|UserError $e) {
            $mail->update(['status' => 'waiting', 'send_at' => now()->addMinutes(15 * $mail->tries)]);
            if ($e instanceof TransportExceptionInterface && self::refused($e)) {
                $this->broken($account, 'Your mailbox does not accept the password any more.');
            } elseif ($mail->tries >= 4) {
                $this->byHand($mail, 'The server for sending did not answer.');
            } else {
                Trouble::began($account);
                $account->update(['last_error' => 'The server for sending did not answer.']);
            }

            return false;
        }
        try {
            $smtp->send($this->email($mail));
        } catch (UnexpectedResponseException $e) {
            $no = $e->getCode() >= 500;
            $no ? $this->byHand($mail, 'Your mail server refused it: '.Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 200)) : $mail->update(['status' => 'waiting', 'send_at' => now()->addHour()]);
            if (! $no && $mail->tries >= 4) {
                $this->byHand($mail, 'Your mail server did not take it after several tries.');
            }

            return $no;
        } catch (TransportExceptionInterface) {
            $this->unsure($mail);

            return false;
        }
        $mail->update(['status' => 'sent', 'sent_at' => now()]);
        $this->written($mail->lead);

        return true;
    }

    private function email(LeadMail $mail): Email
    {
        $email = (new Email)->from(new Address($mail->sender, $mail->name))->to($mail->address)->subject($mail->subject)->text($mail->body);
        $email->getHeaders()->addIdHeader('Message-ID', $mail->message_id);
        $email->getHeaders()->addTextHeader('List-Unsubscribe', "<mailto:{$mail->sender}?subject=unsubscribe>");
        if ($before = LeadMail::where('lead_id', $mail->lead_id)->where('id', '<', $mail->id)->whereIn('status', LeadMail::OUT)->latest('id')->value('message_id')) {
            $email->getHeaders()->addIdHeader('In-Reply-To', $before)->addIdHeader('References', $before);
        }

        return $email;
    }

    /** The same as when a person ticks the task for it. */
    private function written(Lead $lead): void
    {
        $first = in_array($lead->status, ['new', 'qualified'], true);
        $this->leads->note($lead, $first ? 'message' : 'follow_up');
        $first ? $this->leads->move($lead, 'contacted') : $lead->tasks()->where('status', 'open')->where('type', 'follow_up')->update(['status' => 'done']);
    }

    private function unsure(LeadMail $mail): void
    {
        $mail->update(['status' => 'unsure']);
        Audit::alert("It is not clear whether your message to {$mail->lead->company} went out. Look into the sent e-mails of your mailbox. It was not sent a second time.", 'error', "/leads/{$mail->lead_id}");
    }

    private function byHand(LeadMail $mail, string $why): void
    {
        $mail->update(['status' => 'failed']);
        Task::create(['type' => 'outreach', 'lead_id' => $mail->lead_id, 'title' => mb_substr("Send your message to {$mail->lead->company}", 0, 250), 'link' => "/leads/{$mail->lead_id}", 'due_on' => now()->addDays(2), 'details' => "Contact: {$mail->address}\n\n{$mail->subject}\n\n{$mail->body}"]);
        Audit::alert("Your message to {$mail->lead->company} did not go out. {$why} It is a task for you now.", 'error', "/leads/{$mail->lead_id}");
    }

    private function drop(LeadMail $mail, string $why): void
    {
        $mail->update(['status' => 'cancelled']);
        Audit::alert("The message to {$mail->lead->company} was not sent. {$why}", 'info', "/leads/{$mail->lead_id}");
    }

    /** A person changed their mind while it waited. */
    public function cancel(Lead $lead): void
    {
        $mail = LeadMail::where('lead_id', $lead->id)->where('status', 'waiting')->latest('id')->first();
        if (! $mail || ! LeadMail::whereKey($mail->id)->where('status', 'waiting')->update(['status' => 'cancelled', 'updated_at' => now()])) {
            throw new UserError('It is too late. The message has gone out already.');
        }
        ContentItem::whereKey($mail->content_item_id)->update(['status' => 'draft']);
        Audit::log('lead.mail_cancelled', $lead->company);
    }

    /* ---------- answers ---------- */

    /** Looks at the heads of new e-mails only. One is opened when it answers a message from here or says that it came back. */
    public function read(ChannelAccount $account): void
    {
        $account->update(['synced_at' => now()]); // First, so a failure waits its turn too.
        if (LeadMail::whereIn('status', LeadMail::OUT)->where('updated_at', '>', now()->subDays(self::LISTEN))->doesntExist()) {
            return; // Nobody was written to, so there is nothing to look for.
        }
        try {
            $box = $this->look($account->credentials);
            $there = $box->inbox();
            $chosen = $account->selected;
            if ($there['validity'] !== ($chosen['validity'] ?? null)) {
                $account->update(['selected' => ['validity' => $there['validity'], 'uid' => $there['next']] + $chosen]); // The server counts anew.

                return;
            }
            foreach (array_chunk(array_slice($box->since((int) $chosen['uid']), 0, self::AT_ONCE), 50) as $uids) {
                $heads = $box->heads($uids);
                foreach ($uids as $uid) {
                    // The place is kept first: one strange e-mail must not stop the ones behind it for ever.
                    $account->update(['selected' => ['uid' => $uid + 1] + $account->selected]);
                    isset($heads[$uid]) && rescue(fn () => $this->heard(Letter::heads($heads[$uid]), fn () => $box->whole($uid)));
                }
            }
        } catch (UserError $e) {
            if ($e instanceof ConnectorException && $e->type === 'revoked') {
                $this->broken($account, $e->getMessage());
            } else {
                $account->update(['last_error' => $e->getMessage()]);
                Trouble::began($account);
            }

            return;
        }
        $account->update(['last_error' => null]);
        Trouble::over($account, 'Your mailbox', self::PAGE);
    }

    /** @param array<string, string> $head @param Closure(): string $open */
    private function heard(array $head, Closure $open): void
    {
        $from = Letter::address($head['from'] ?? null);
        $mine = fn () => LeadMail::with('lead')->whereIn('status', [...LeadMail::OUT, 'came_back'])->where('send_at', '>', now()->subDays(self::LISTEN));
        if (preg_match('/^(mailer-daemon|postmaster)@/', (string) $from) || str_starts_with(strtolower($head['content-type'] ?? ''), 'multipart/report')) {
            $raw = $open();
            $mail = preg_match('/^Action:\s*failed/mi', $raw) || preg_match('/^Status:\s*5\.\d/mi', $raw) ? $mine()->where('send_at', '>', now()->subDays(14))->get()->first(fn ($m) => str_contains($raw, $m->message_id)) : null;
            $mail && $this->cameBack($mail);

            return;
        }
        $ids = Letter::ids($head['in-reply-to'] ?? '', $head['references'] ?? '');
        $mail = ($ids ? $mine()->whereIn('message_id', $ids)->latest('id')->first() : null) ?? ($from ? $mine()->where('address', $from)->latest('id')->first() : null);
        if (! $mail || $from === $mail->sender) {
            return;
        }
        $text = Letter::fresh(Letter::text($open()));
        $robot = ! in_array(strtolower(trim($head['auto-submitted'] ?? 'no')), ['no', ''], true) || isset($head['x-autoreply']) || preg_match('/auto_reply/i', $head['precedence'] ?? '');
        $this->leads->note($mail->lead, $robot ? 'auto_reply' : 'reply', Str::limit($text ?: 'No text', 980, '…'));
        if ($robot) {
            return;
        }
        $mail->update(['status' => 'answered']);
        $lead = $mail->lead;
        if ($lead->status === 'suppressed') {
            return;
        }
        if (self::saysNo($text)) {
            $this->leads->suppress($lead, 'Asked by e-mail not to be written to');
            Audit::alert("{$lead->company} does not want more messages. It is on your do-not-contact list now.", 'info', "/leads/{$lead->id}");

            return;
        }
        if (in_array($lead->status, ['new', 'qualified', 'contacted'], true)) {
            $this->leads->move($lead, 'replied');
        }
        Audit::alert("{$lead->company} answered your message.", 'info', "/leads/{$lead->id}");
    }

    private function cameBack(LeadMail $mail): void
    {
        if ($mail->status === 'came_back') {
            return;
        }
        $mail->update(['status' => 'came_back']);
        $this->leads->note($mail->lead, 'came_back', $mail->address);
        $this->leads->followUp($mail->lead, null);
        Audit::alert("Your message to {$mail->lead->company} came back. The address {$mail->address} does not work. Look for another one.", 'error', "/leads/{$mail->lead_id}");
    }

    /** A clear wish only: our messages say that a short "no" is enough. */
    public static function saysNo(string $text): bool
    {
        $first = trim(strtok($text, "\n") ?: '');

        return preg_match('/^\W*(no|no,? thanks?( you)?|nein|nein,? danke|non|non,? merci|stop|unsubscribe|not interested|kein interesse)\W*$/iu', $first)
            || preg_match('/\b(unsubscribe (me|us)|(do not|don.?t|please stop|stop) (contact|e-?mail|writ|messag)\w*|(remove|take) (me|us|this address) (from|off)|keine weiteren (e-?mails|nachrichten))/iu', mb_substr($text, 0, 400));
    }

    private function broken(ChannelAccount $account, string $why): void
    {
        $account->update(['status' => 'needs_reconnect', 'last_error' => $why]);
        Trouble::tell($account, 'Your mailbox must be connected again. Messages wait until then.', self::PAGE);
    }

    /* ---------- servers ---------- */

    private function smtp(array $c): TransportInterface
    {
        if (self::$sender) {
            return (self::$sender)($c);
        }
        $smtp = new EsmtpTransport($c['smtp'], (int) $c['port'], (int) $c['port'] === 465);
        $smtp->setUsername($c['user'])->setPassword($c['password']);
        $stream = $smtp->getStream();
        if ($stream instanceof SocketStream) {
            // The checked address is used, but the certificate must still be the one of the named server.
            $stream->setTimeout(15)->setHost(SafeHttp::address($c['smtp']))->setStreamOptions(['ssl' => ['peer_name' => $c['smtp']]]);
        }

        return $smtp->setRequireTls((int) $c['port'] !== 465);
    }

    private function look(array $c): Imap
    {
        $box = self::$reader ? (self::$reader)($c) : Imap::open($c['imap'], SafeHttp::address($c['imap']));
        $box->login($c['user'], $c['password']);

        return $box;
    }

    private static function refused(TransportExceptionInterface $e): bool
    {
        return in_array($e->getCode(), [530, 534, 535], true) || preg_match('/authenticat|credentials|password/i', $e->getMessage());
    }
}
