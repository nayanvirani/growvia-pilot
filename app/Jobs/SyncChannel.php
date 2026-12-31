<?php

namespace App\Jobs;

use App\Channels\Channels;
use App\Models\ChannelAccount;

class SyncChannel extends TenantJob
{
    protected function process(): void
    {
        if ($record = ChannelAccount::where('status', 'connected')->find($this->recordId)) {
            app(Channels::class)->sync($record);
        }
    }
}
