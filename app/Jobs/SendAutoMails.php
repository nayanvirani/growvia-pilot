<?php

namespace App\Jobs;

use App\Contacts\AutoMails;

/** Once an hour: automatic e-mails for the customers whose time has come. */
class SendAutoMails extends TenantJob
{
    public function __construct(int $tenantId)
    {
        parent::__construct($tenantId, $tenantId);
    }

    protected function process(): void
    {
        app(AutoMails::class)->run();
    }
}
