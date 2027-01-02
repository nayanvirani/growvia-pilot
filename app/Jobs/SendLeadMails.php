<?php

namespace App\Jobs;

use App\Leads\Mailbox;

/** Approved messages to companies that are due now. The record is the workspace itself. */
class SendLeadMails extends TenantJob
{
    protected function process(): void
    {
        app(Mailbox::class)->sendDue();
    }
}
