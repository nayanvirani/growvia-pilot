<?php

namespace App\Jobs;

use App\Ai\AiException;
use App\Billing\LimitReached;
use App\Notifications\WeeklyReport;
use App\Reports\Metrics;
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
            // A report that comes days late is of no use, so it is then written without AI.
            if ($e->retryAt?->lt(now()->addHours(12)) && $this->attempts() < $this->tries) {
                $this->release(max(60, (int) now()->diffInSeconds($e->retryAt)));

                return;
            }
            $report = app(Metrics::class)->weekly(simple: true);
        } catch (LimitReached) {
            $report = app(Metrics::class)->weekly(simple: true); // The figures cost no credits.
        }
        Notification::send($tenant->managers()->get(), (new WeeklyReport($tenant->name, $report->summary))->brandedFor($tenant));
    }
}
