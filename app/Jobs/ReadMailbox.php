<?php

namespace App\Jobs;

use App\Leads\Mailbox;
use App\Models\ChannelAccount;

class ReadMailbox extends TenantJob
{
    protected function process(): void
    {
        if ($account = ChannelAccount::where('provider', Mailbox::PROVIDER)->where('status', 'connected')->find($this->recordId)) {
            app(Mailbox::class)->read($account);
        }
    }
}
