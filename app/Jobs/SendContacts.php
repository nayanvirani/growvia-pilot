<?php

namespace App\Jobs;

use App\Channels\MailchimpChannel;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Stores\ConnectorException;
use App\Support\Audit;

/** Adds people who agreed to one Mailchimp audience. People already in it, also those who unsubscribed there, are not changed. */
class SendContacts extends TenantJob
{
    public function __construct(int $accountId, int $tenantId, public string $audience, public string $name)
    {
        parent::__construct($accountId, $tenantId);
    }

    protected function process(): void
    {
        $account = ChannelAccount::where('provider', 'mailchimp')->where('status', 'connected')->find($this->recordId);
        if (! $account) {
            return;
        }
        [$added, $refused] = [0, 0];
        try {
            Contact::where('status', 'subscribed')->where(fn ($q) => $q->whereNull('sent_to')->orWhere('sent_to', '!=', $this->audience))->chunkById(500, function ($people) use ($account, &$added, &$refused) {
                $result = app(MailchimpChannel::class)->addMembers($account, $this->audience, $people->all());
                $added += $result['added'];
                $refused += $result['refused'];
                Contact::whereIn('id', $people->modelKeys())->update(['sent_to' => $this->audience, 'sent_at' => now()]);
            });
        } catch (ConnectorException $e) {
            Audit::alert("Not every customer was sent to Mailchimp: {$e->getMessage()}", 'error', '/customers');

            return;
        }
        Audit::log('contacts.sent', $this->name, ['added' => $added, 'not_added' => $refused]);
        Audit::alert("{$added} customers were added to {$this->name}.".($refused ? " {$refused} were not, because they are already in it or Mailchimp refused them." : ''), 'info', '/customers');
    }
}
