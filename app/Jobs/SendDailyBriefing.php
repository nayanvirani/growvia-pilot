<?php

namespace App\Jobs;

use App\Ai\AiException;
use App\Billing\LimitReached;
use App\Notifications\DailyBriefing;
use App\Reports\Briefing;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;

class SendDailyBriefing extends TenantJob
{
    public function __construct(int $tenantId)
    {
        parent::__construct($tenantId, $tenantId);
        $this->onQueue('slow');
    }

    protected function process(): void
    {
        $tenant = app(TenantContext::class)->tenant();
        $briefing = app(Briefing::class);
        try {
            $brief = $briefing->write($tenant, $tenant->daily_brief === 'ai');
        } catch (AiException|LimitReached) {
            $brief = $briefing->write($tenant, false); // In the afternoon nobody needs it any more, so it does not wait.
        }
        SendPush::about('morning', $brief['headline'], '/');
        if ($tenant->daily_brief_mail) {
            Notification::send($tenant->managers()->get(), (new DailyBriefing($tenant->name, $brief))->brandedFor($tenant));
        }
    }
}
