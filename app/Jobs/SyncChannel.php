<?php

namespace App\Jobs;

use App\Channels\Channels;
use App\Models\ChannelAccount;
use App\Platform\Providers;

class SyncChannel extends TenantJob
{
    protected function process(): void
    {
        if ($record = ChannelAccount::where('status', 'connected')->whereNotIn('provider', Providers::OWN_KEY)->find($this->recordId)) {
            app(Channels::class)->sync($record);
        }
    }
}
