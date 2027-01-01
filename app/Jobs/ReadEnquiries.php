<?php

namespace App\Jobs;

use App\Leads\IndiaMart;
use App\Models\ChannelAccount;

class ReadEnquiries extends TenantJob
{
    protected function process(): void
    {
        if ($account = ChannelAccount::where('provider', IndiaMart::PROVIDER)->where('status', 'connected')->find($this->recordId)) {
            app(IndiaMart::class)->read($account);
        }
    }
}
