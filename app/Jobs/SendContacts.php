<?php

namespace App\Jobs;

use App\Channels\Channels;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Stores\ConnectorException;
use App\Support\Audit;

/** Adds people who agreed to one audience in Mailchimp or Klaviyo. People already in it, also those who unsubscribed there, are not changed. */
class SendContacts extends TenantJob
{
    /** @var array{int, int} Added and refused in the parts before this one */
    public array $before = [0, 0];

    public function __construct(int $accountId, int $tenantId, public string $audience, public string $name, public array $group = [])
    {
        parent::__construct($accountId, $tenantId);
    }

    protected function process(): void
    {
        $account = ChannelAccount::whereIn('provider', Channels::EMAIL)->where('status', 'connected')->find($this->recordId);
        if (! $account) {
            return;
        }
        [$added, $refused] = $this->before;
        $started = now();
        try {
            $all = Contact::toSend($this->audience, $this->group)->chunkById(500, function ($people) use ($account, $started, &$added, &$refused) {
                $result = app(Channels::class)->mailer($account->provider)->addMembers($account, $this->audience, $people->all());
                $added += $result['added'];
                $refused += $result['refused'];
                Contact::whereIn('id', $people->modelKeys())->update(['sent_to' => $this->audience, 'sent_at' => now()]);

                return ! $this->timeUp($started);
            });
        } catch (ConnectorException $e) {
            Audit::alert("Not every customer was sent: {$e->getMessage()}", 'error', '/customers');

            return;
        }
        if (! $all) {
            $next = new self($this->recordId, $this->tenantId, $this->audience, $this->name, $this->group);
            $next->before = [$added, $refused];
            dispatch($next);

            return;
        }
        Audit::log('contacts.sent', $this->name, ['added' => $added, 'not_added' => $refused]);
        Audit::alert("{$added} customers were added to {$this->name}.".($refused ? " {$refused} were not, because they are already in it or were refused there." : ''), 'info', '/customers');
    }

    protected function interrupted(): void
    {
        Audit::alert("Not every customer was sent to {$this->name}, because the work was cut off. Send them again: people who are already in the list are left out.", 'error', '/customers');
    }
}
