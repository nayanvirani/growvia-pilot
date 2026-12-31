<?php

namespace App\Jobs;

use App\Ai\AiException;
use App\Notifications\WeeklyReport;
use App\Reports\Metrics;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;

/** Hundreds of reports are due at the same minute and each asks an AI provider, so they wait behind all other work. */
class SendWeeklyReport extends TenantJob
{
    public int $tries = 4;

    public function __construct(int $tenantId)
    {
        parent::__construct($tenantId, $tenantId);
        $this->onQueue('slow');
    }

    protected function process(): void
    {
        $tenant = app(TenantContext::class)->tenant();
        try {
            $report = app(Metrics::class)->weekly();
        } catch (AiException $e) {
            if ($e->retryAt && $this->attempts() < $this->tries) {
                $this->release(max(60, (int) now()->diffInSeconds($e->retryAt)));
            }

            return;
        } catch (UserError) {
            return; // No credits left this month. The customer already sees that in the app.
        }
        Notification::send($tenant->managers()->get(), (new WeeklyReport($tenant->name, $report->summary))->brandedFor($tenant));
    }
}
